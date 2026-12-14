<?php
/**
 * ContractCreationHandler - turns a paid checkout order into a subscription contract.
 *
 * A paid order creates a separate subscription for each purchased plan. The
 * order line keeps its accepted terms. Interrupted writes resume under the
 * original plan's creation key, even when the catalog has since changed.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use LogicException;
use RuntimeException;
use Throwable;
use WC_Order;
use WC_Order_Item_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\AddressFields;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\BilledItems;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\RenewalPolicy;
use Automattic\WooCommerce\SubscriptionsLite\Orders\OrderUtil;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\ScheduledActions;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Create one contract for each purchased plan on a paid order.
 *
 * The engine facades are called directly; the grouping, mapping, idempotency, and error paths
 * are covered by integration tests against real WooCommerce.
 */
final class ContractCreationHandler {

	/**
	 * Order meta flag recording that a subscription was intended but not created,
	 * holding the reason. Read by the order-received page to warn the shopper.
	 */
	public const CREATION_DEFERRED_META = '_wcsl_subscription_creation_deferred';

	/**
	 * Deferral reason: a line carries saved plan terms that are unreadable or cannot
	 * be billed.
	 */
	public const REASON_PLAN_UNAVAILABLE = 'plan_unavailable';

	/**
	 * Deferral reason: contract creation was refused before any contract was written,
	 * for a reason that would repeat on every retry (an invalid field or billing).
	 */
	public const REASON_CREATION_FAILED = 'creation_failed';

	/**
	 * Deferral reason: the order was paid with a payment method that cannot charge the
	 * subscription's renewals automatically, as when a gateway builds the order itself and
	 * checkout's gateway filter never runs. Lite has no manual renewals to fall back on.
	 */
	public const REASON_PAYMENT_METHOD_CANNOT_RENEW = 'payment_method_cannot_renew';

	/**
	 * Why a payment method cannot renew (note and log wording only): the order has none.
	 */
	private const CAUSE_MISSING = 'missing';

	/**
	 * Why a payment method cannot renew: it is not among this request's registered gateways.
	 */
	private const CAUSE_NOT_FOUND = 'not_found';

	/**
	 * Why a payment method cannot renew: a registered gateway without automatic renewals.
	 */
	private const CAUSE_UNSUPPORTED = 'unsupported';

	/**
	 * Operation label of the new contract's lock while checkout builds it.
	 */
	public const OPERATION = 'checkout';

	/**
	 * Order meta counting failed runs of the resume action; cleared on activation.
	 */
	private const RESUME_ATTEMPTS_META = '_wcsl_resume_attempts';

	/**
	 * Failed resume runs after which the resume action is no longer rescheduled.
	 */
	private const MAX_RESUME_ATTEMPTS = 3;

	/**
	 * Logger source tag.
	 */
	private const LOG_SOURCE = 'woocommerce-subscriptions-lite';

	/**
	 * Why a contract cannot be created from terms that cannot be billed.
	 */
	private const NO_BILLING_TERMS_MESSAGE = 'The order has no valid saved billing terms, so no contract can be created from it.';

	/**
	 * Delay of a resume that must run once a contract lock taken now has expired.
	 */
	private const RESUME_AFTER_LOCK_EXPIRY_SECONDS = ContractLock::TTL_SECONDS + ScheduledActions::LOCK_RETRY_DELAY_SECONDS;

	/**
	 * Create the contract on every order status change (`is_paid()` filters it down to paid
	 * ones; `woocommerce_payment_complete` never fires for offline gateways), and resume a
	 * creation cut short on the resume action, whose argument is the order id.
	 */
	public static function register(): void {
		$instance = new self();
		$paid_statuses = wc_get_is_paid_statuses();
		foreach ( $paid_statuses as $paid_status ) {
			// Woo sends transactional mail during the from-to transition, after this hook.
			add_action( 'woocommerce_order_status_' . $paid_status, [ $instance, 'create_contracts_for_order' ], 1, 1 );
		}
		add_action( 'woocommerce_order_status_changed', static function ( $order_id, $from, $to ) use ( $instance, $paid_statuses ) {
			// A gateway may register another paid status after Lite has loaded.
			if ( ! in_array( $to, $paid_statuses, true ) && in_array( $to, wc_get_is_paid_statuses(), true ) ) {
				$instance->create_contracts_for_order( $order_id );
			}
		}, 10, 3 );
		add_action( 'woocommerce_subscriptions_lite_resume_checkout', [ $instance, 'resume_checkout' ] );
	}

	/**
	 * Action Scheduler entry point: run the order's creation again, which resumes a Lite draft
	 * left by a creation cut short, creates a missing contract for a paid order, and does
	 * nothing for an active contract or an unpaid order. A failed run counts against
	 * {@see self::MAX_RESUME_ATTEMPTS}; at the cap the resume is dropped and the order noted.
	 *
	 * @param mixed $order_id Order id.
	 */
	public function resume_checkout( $order_id ): void {
		if ( ! is_numeric( $order_id ) ) {
			return;
		}
		$order_id = (int) $order_id;
		$order    = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$succeeded = $this->create_for_order( $order );
		if ( ! $succeeded ) {
			$this->record_failed_resume( $order );
		}
	}

	/**
	 * Count a failed resume run on the order; at {@see self::MAX_RESUME_ATTEMPTS} drop the
	 * scheduled resume and note the order once. A failure to record it is logged.
	 *
	 * @param WC_Order $order The order.
	 */
	private function record_failed_resume( WC_Order $order ): void {
		$order_id = $order->get_id();
		try {
			// The count is read from the database: a parallel resume run may have counted since.
			$order->read_meta_data( true );
			$attempts = (int) $order->get_meta( self::RESUME_ATTEMPTS_META ) + 1;
			$order->update_meta_data( self::RESUME_ATTEMPTS_META, (string) $attempts );
			$order->save();
			if ( $attempts < self::MAX_RESUME_ATTEMPTS ) {
				return;
			}

			self::unschedule_resume( $order_id );
			if ( self::MAX_RESUME_ATTEMPTS === $attempts ) {
				$this->log_error( sprintf( 'gave up resuming the subscription of order %d after %d failed attempts.', $order_id, $attempts ) );
				$order->add_order_note( __( 'The subscription for this order still could not be created after several automatic attempts, so they have stopped. Please check this order.', 'woocommerce-subscriptions-lite' ) );
			}
		} catch ( Throwable $e ) {
			$this->log_error( sprintf( 'failed to record a failed resume on order %d: %s', $order_id, $e->getMessage() ) );
		}
	}

	/**
	 * Hook entry point: create the contract for a paid order, or record a deferral when the
	 * order cannot be represented as a single contract. Never throws out of the hook.
	 *
	 * @param int $order_id The id of the order whose status changed.
	 */
	public function create_contracts_for_order( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$this->create_for_order( $order );
		}
	}

	/**
	 * Create the order's contract, or resume a Lite draft of it; a no-op unless the order is paid.
	 * A failed read or a transient write failure schedules a resume; nothing is thrown.
	 *
	 * @param WC_Order $order The order.
	 * @return bool False when a creation or resume failed (a lock refusal is not a failure).
	 */
	private function create_for_order( WC_Order $order ): bool {
		if ( ! $order->is_paid() || RenewalOrderBuilder::CREATED_VIA === $order->get_created_via() ) {
			return true;
		}

		$order_id = $order->get_id();

		// The read of the order's contracts may fail on a database error: transient, so the
		// creation is resumed later within the attempt cap, and no deferral is recorded.
		try {
			if ( '' !== (string) $order->get_meta( self::CREATION_DEFERRED_META ) ) {
				return true;
			}
			$plans = [];
			$invalid = false;
			foreach ( OrderUtil::get_items_with_plan( $order ) as $line ) {
				$plan = PlanSnapshot::from_order_item( $line );
				if ( ! $plan || ! $plan->can_be_billed() ) {
					$invalid = true;
					continue;
				}
				$plans[ $plan->get_selling_plan_id() ] = $plan;
			}
			if ( ! $plans && ! $invalid ) {
				return true;
			}
			$existing = Contracts::find_by_origin_order( $order_id );
			if ( ! $this->resume_drafts( $order, $existing ) ) {
				return false;
			}
			foreach ( $existing as $contract ) {
				if ( Package::EXTENSION_SLUG === $contract->get_extension_slug() ) {
					unset( $plans[ $contract->get_selling_plan_id() ] );
				}
			}
			if ( $invalid && ! $existing ) {
				$this->record_deferral( $order, self::REASON_PLAN_UNAVAILABLE );
				return true;
			}
			// A merchant may settle an admin order manually without a saved method.
			if ( $plans && 'admin' !== $order->get_created_via() && ! $this->can_renew_with_payment_method( $order ) ) {
				$this->record_deferral( $order, self::REASON_PAYMENT_METHOD_CANNOT_RENEW );
				return true;
			}
			foreach ( $plans as $plan ) {
				try {
					$this->create_contract( $order, $plan );
				} catch ( Throwable $error ) {
					$this->log_error( sprintf( 'failed to create a contract for order %d: %s', $order_id, $error->getMessage() ) );
					if ( ! $this->note_stuck_draft( $order, $plan->get_selling_plan_id() ) ) {
						if ( $error instanceof LogicException ) {
							$this->record_deferral( $order, self::REASON_CREATION_FAILED );
						} elseif ( ScheduledActions::is_pending( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order_id ] ) ) {
							$order->add_order_note( __( 'The subscription for this order could not be created. It will be retried automatically. If it keeps failing, this order needs manual review.', 'woocommerce-subscriptions-lite' ) );
						} else {
							$this->log_error( sprintf( 'no resume is pending for order %d, so its failed creation is not retried.', $order_id ) );
							self::note_unretried_creation( $order );
						}
					}
					return false;
				}
			}
			foreach ( Contracts::find_by_origin_order( $order_id ) as $contract ) {
				if ( Package::EXTENSION_SLUG === $contract->get_extension_slug() && ContractStatus::DRAFT === $contract->get_status() ) {
					self::schedule_resume( $order_id, self::RESUME_AFTER_LOCK_EXPIRY_SECONDS );
					return true;
				}
			}
			self::finish_resume( $order );
			return true;
		} catch ( Throwable $read_error ) {
			$this->log_error( sprintf( 'failed to read the subscription data of order %d: %s', $order_id, $read_error->getMessage() ) );
			$scheduled = self::schedule_resume( $order_id, self::RESUME_AFTER_LOCK_EXPIRY_SECONDS );
			if ( ! $scheduled ) {
				try {
					self::note_unretried_creation( $order );
				} catch ( Throwable $note_error ) {
					$this->log_error( sprintf( 'failed to note the unretried creation on order %d: %s', $order_id, $note_error->getMessage() ) );
				}
			}
			return false;
		}
	}

	/**
	 * Resume each Lite draft of the order: a creation cut short. A draft whose lock is live (its
	 * creation may still be running) is resumed later; a failed resume, a draft without usable
	 * terms included, is resumed again past the lock's expiry, within the attempt cap.
	 *
	 * @param WC_Order                 $order     The paid order.
	 * @param array<int, ContractView> $contracts The order's contracts.
	 * @return bool False when a resume failed.
	 */
	private function resume_drafts( WC_Order $order, array $contracts ): bool {
		$resumed = true;
		foreach ( $contracts as $contract ) {
			if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug() || ContractStatus::DRAFT !== $contract->get_status() ) {
				continue;
			}
			try {
				$locked = ! $this->resume_draft( $order, $contract->get_id() );
			} catch ( ContractLockedException $e ) {
				// Refused mid-flow: not a failed run; it is resumed once the holder is done.
				HeldLocks::log_refused_write( $e );
				self::schedule_resume( $order->get_id(), ScheduledActions::LOCK_RETRY_DELAY_SECONDS );
				continue;
			} catch ( Throwable $e ) {
				$resumed = false;
				$this->log_error( sprintf( 'failed to resume draft contract %d of order %d: %s', $contract->get_id(), $order->get_id(), $e->getMessage() ) );
				self::schedule_resume( $order->get_id(), self::RESUME_AFTER_LOCK_EXPIRY_SECONDS );
				continue;
			}

			if ( $locked ) {
				wc_get_logger()->info(
					sprintf( 'ContractCreationHandler: draft contract %d of order %d is locked by another operation; its creation is resumed later.', $contract->get_id(), $order->get_id() ),
					[ 'source' => self::LOG_SOURCE ]
				);
				self::schedule_resume( $order->get_id(), ScheduledActions::LOCK_RETRY_DELAY_SECONDS );
			}
		}

		return $resumed;
	}

	/**
	 * Resume a draft under its lock: re-read it, and when it is still a draft finish it, as
	 * {@see self::create_contract()} would have, with its own terms or, when none were linked
	 * yet, those of its order line. Notes the order.
	 *
	 * @param WC_Order $order       The paid order.
	 * @param int      $contract_id The draft.
	 * @return bool False when its lock is not acquired (held by another operation, or the draft
	 *              was deleted): resume it later. True once the draft is resumed or is no draft.
	 */
	private function resume_draft( WC_Order $order, int $contract_id ): bool {
		$lock     = HeldLocks::get( $contract_id );
		$acquired = null === $lock;
		if ( $acquired ) {
			$lock = HeldLocks::acquire( $contract_id, self::OPERATION );
			if ( null === $lock ) {
				return false;
			}
		}

		try {
			$draft = Contracts::get( $contract_id );
			if ( null === $draft || ContractStatus::DRAFT !== $draft->get_status() ) {
				return true;
			}

			$plan_snapshot = ContractTerms::get_snapshot_for( $draft );
			if ( null === $plan_snapshot ) {
				// Each plan on a mixed order has its own draft and billing terms.
				foreach ( OrderUtil::get_items_with_plan( $order ) as $line ) {
					$candidate = PlanSnapshot::from_order_item( $line );
					if ( $candidate && $candidate->get_selling_plan_id() === $draft->get_selling_plan_id() ) {
						$plan_snapshot = $candidate;
						break;
					}
				}
			}

			$activated = self::finish_draft( $order, $draft, $plan_snapshot, self::get_start( $order ), $lock );
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
		if ( null === $activated ) {
			return true;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %d: subscription (contract) id. */
				__( 'Subscription #%d was activated after its creation was interrupted.', 'woocommerce-subscriptions-lite' ),
				$contract_id
			)
		);

		return true;
	}

	/**
	 * Schedule the order's resume action unless one is pending to run by then.
	 *
	 * @param int $order_id      Order id.
	 * @param int $delay_seconds Seconds from now.
	 * @return bool False, logged, when no resume is pending and none could be scheduled.
	 */
	private static function schedule_resume( int $order_id, int $delay_seconds ): bool {
		$scheduled = ScheduledActions::schedule_once( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order_id ], $delay_seconds );
		if ( ! $scheduled ) {
			wc_get_logger()->error(
				sprintf( 'ContractCreationHandler: could not schedule the resume of order %d.', $order_id ),
				[ 'source' => self::LOG_SOURCE ]
			);
		}

		return $scheduled;
	}

	/**
	 * Note on the order that its subscription was not created and no automatic retry is pending.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function note_unretried_creation( WC_Order $order ): void {
		$order->add_order_note( __( 'The subscription for this order could not be created, and no automatic retry could be scheduled. This order needs attention.', 'woocommerce-subscriptions-lite' ) );
	}

	/**
	 * Drop the order's pending resume actions once its contract is active.
	 *
	 * @param int $order_id Order id.
	 */
	private static function unschedule_resume( int $order_id ): void {
		ScheduledActions::unschedule( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order_id ] );
	}

	/**
	 * Once the order's contract is active: drop its resume actions and its failed-attempt count.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function finish_resume( WC_Order $order ): void {
		self::unschedule_resume( $order->get_id() );
		if ( '' !== (string) $order->get_meta( self::RESUME_ATTEMPTS_META ) ) {
			$order->delete_meta_data( self::RESUME_ATTEMPTS_META );
			$order->save();
		}
	}

	/**
	 * Log an error line under the Lite source.
	 *
	 * @param string $message Message, without the class prefix.
	 */
	private function log_error( string $message ): void {
		wc_get_logger()->error( 'ContractCreationHandler: ' . $message, [ 'source' => self::LOG_SOURCE ] );
	}

	/**
	 * When creation failed after the draft was written (cycle write or activation),
	 * leave a merchant-visible order note naming the draft.
	 *
	 * @param WC_Order $order The order.
	 * @return bool Whether the order has a contract (a draft was noted, or another exists).
	 */
	private function note_stuck_draft( WC_Order $order, int $plan_id ): bool {
		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		foreach ( $contracts as $contract ) {
			if ( $plan_id !== $contract->get_selling_plan_id() || Package::EXTENSION_SLUG !== $contract->get_extension_slug() || ContractStatus::DRAFT !== $contract->get_status() ) {
				continue;
			}
			$order->add_order_note(
				sprintf(
					/* translators: %d: subscription (contract) id. */
					__( 'Subscription #%d was created as a draft but could not be activated. This order needs manual review.', 'woocommerce-subscriptions-lite' ),
					$contract->get_id()
				)
			);
			return true;
		}

		return false;
	}

	/**
	 * Create the contract for a paid order: a draft locked from birth under the order's
	 * creation key, then its terms, cycle 1 and activation (last, so a failure leaves a draft that
	 * is never due) with that lock, released on every path. A resume action scheduled before the draft
	 * past the lock's expiry, and dropped on success, resumes a draft the request leaves behind.
	 *
	 * @param WC_Order     $order         The paid order.
	 * @param PlanSnapshot $plan_snapshot The terms saved on the order's plan lines.
	 * @return ContractView|null The active contract as written under the checkout lock (its lock
	 *                           state still shows it); null when the order's contract was already
	 *                           created (its creation key is taken) or deleted before activation.
	 * @throws DomainException When the terms cannot be billed; a failed engine write propagates
	 *                         as thrown too.
	 */
	public function create_contract( WC_Order $order, PlanSnapshot $plan_snapshot ): ?ContractView {
		if ( ! $plan_snapshot->can_be_billed() ) {
			throw new DomainException( esc_html( self::NO_BILLING_TERMS_MESSAGE ) );
		}

		$selling_plan_id = $plan_snapshot->get_selling_plan_id();
		$start           = self::get_start( $order );
		$schedule        = CouponTerms::for_order( $order, $selling_plan_id );
		$totals          = $schedule['steps'][1];

		self::schedule_resume( $order->get_id(), self::RESUME_AFTER_LOCK_EXPIRY_SECONDS );
		$created = Contracts::create(
			[
				'extension_slug'       => Package::EXTENSION_SLUG,
				'creation_key'         => self::get_creation_key( $order ) . ':plan:' . $selling_plan_id,
				'status'               => ContractStatus::DRAFT,
				'customer_id'          => $order->get_customer_id() > 0 ? $order->get_customer_id() : null,
				'currency'             => $order->get_currency(),
				'selling_plan_id'      => $selling_plan_id,
				'origin_order_id'      => $order->get_id(),
				'payment_method'       => '' !== $order->get_payment_method() ? $order->get_payment_method() : null,
				'payment_method_title' => '' !== $order->get_payment_method_title() ? $order->get_payment_method_title() : null,
				'payment_token_id'     => $this->get_payment_token_id( $order ),
				'start_gmt'            => $start,
				'billing_total'        => $totals['billing_total'],
				'discount_total'       => $totals['discount_total'],
				'shipping_total'       => $totals['shipping_total'],
				'tax_total'            => $totals['tax_total'],
				'items'                => $totals['items'],
				'addresses'            => [
					'billing'  => $this->map_address( $order, 'billing' ),
					'shipping' => $this->map_address( $order, 'shipping' ),
				],
			],
			[ 'operation' => self::OPERATION ]
		);

		if ( null === $created ) {
			return null;
		}

		$lock = $created['lock'];
		HeldLocks::register( $lock );
		try {
			$activated = self::finish_draft( $order, $created['contract'], $plan_snapshot, $start, $lock );
		} finally {
			HeldLocks::release( $lock );
		}


		return $activated;
	}

	/**
	 * Whether the order's payment method can charge the subscription's renewals, with the
	 * renewal path's own check: a free subscription needs no gateway (a free renewal is
	 * completed without one), and a gateway that is no longer registered cannot charge.
	 *
	 * @param WC_Order $order The paid order.
	 */
	private function can_renew_with_payment_method( WC_Order $order ): bool {
		if ( ! PaymentRequirement::order_has_future_charge( $order ) ) {
			return true;
		}

		return RenewalGateways::can_charge_renewals( $order->get_payment_method() );
	}

	/**
	 * The billing terms the contract is created with.
	 *
	 * @param PlanSnapshot|null $plan_snapshot The saved terms, if any.
	 * @throws DomainException When there are no saved terms, or they cannot be billed.
	 */
	private static function get_billing_terms( ?PlanSnapshot $plan_snapshot ): BillingTerms {
		$terms = null === $plan_snapshot ? null : $plan_snapshot->get_billing_terms();
		if ( null === $terms ) {
			throw new DomainException( esc_html( self::NO_BILLING_TERMS_MESSAGE ) );
		}

		return $terms;
	}

	/**
	 * The contract start: the order's payment, else now.
	 *
	 * @param WC_Order $order The paid order.
	 */
	private static function get_start( WC_Order $order ): DateTimeImmutable {
		$paid = $order->get_date_paid();

		return null !== $paid
			? new DateTimeImmutable( '@' . $paid->getTimestamp() )
			: new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The creation key of an order's contract: one contract per paid order.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function get_creation_key( WC_Order $order ): string {
		return 'order:' . $order->get_id();
	}

	/**
	 * Finish a draft under its lock: link its terms (unless it has them), then cycle 1 (unless it
	 * has it) with what it billed, the billing day and activation, then the `created` history entry
	 * (once per contract). Every step can be repeated, so a run cut short is finished by the next.
	 *
	 * @param WC_Order          $order         The paid order.
	 * @param ContractView      $contract      The draft, with its items.
	 * @param PlanSnapshot|null $plan_snapshot The terms: the draft's own, or those of its order line.
	 * @param DateTimeImmutable $start         Contract start.
	 * @param ContractLock      $lock          The draft's lock.
	 * @return ContractView|null The active contract, as written under the lock; null when it is gone.
	 * @throws DomainException When there are no terms, or they cannot be billed.
	 */
	private static function finish_draft( WC_Order $order, ContractView $contract, ?PlanSnapshot $plan_snapshot, DateTimeImmutable $start, ContractLock $lock ): ?ContractView {
		$contract_id = $contract->get_id();
		$terms       = self::get_billing_terms( $plan_snapshot );
		$next        = $terms->get_first_renewal_from( $start );

		if ( null === $contract->get_plan_snapshot() ) {
			$contract = ContractTerms::store( $lock, $plan_snapshot );
			if ( null === $contract ) {
				return null;
			}
		}

		$schedule = CouponTerms::for_order( $order, $plan_snapshot->get_selling_plan_id() );
		ContractQuote::save_shipping( $lock, $schedule['steps'][1]['shipping_lines'] );
		if ( ! empty( $schedule['coupons'] ) ) {
			Contracts::update_meta( $contract_id, Package::EXTENSION_SLUG, CouponTerms::META, $schedule, null, $lock );
		}
		$items_snapshot_id = BilledItems::store_or_reuse( $lock, $contract, $contract->get_items() ?? [] );

		// The contract lock covers this read and the first cycle write.
		if ( ! Contracts::get_cycles( $contract_id ) ) {
			Contracts::add_cycle(
				$contract_id,
				[
					'extension_slug'    => Package::EXTENSION_SLUG,
					'status'            => CycleStatus::BILLED,
					'count'             => 1,
					'order_id'          => $order->get_id(),
					'starts_at_gmt'     => $start,
					'ends_at_gmt'       => $next,
					'expected_total'    => $contract->get_billing_total(),
					'currency'          => $order->get_currency(),
					'plan_snapshot_id'  => $contract->get_plan_snapshot()->get_id(),
					'items_snapshot_id' => $items_snapshot_id,
				],
				$lock
			);
		}

		BillingDay::store( $lock, $terms->get_billing_day_from( $start ) );

		// Never publish a collectible next payment for a term already paid in full.
		$single_payment = 1 === $terms->get_max_cycles();
		$activated = Contracts::update(
			$contract_id,
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'status'           => ContractStatus::ACTIVE,
				'next_payment_gmt' => $single_payment ? null : $next,
				'end_gmt'          => $single_payment ? $next : null,
			],
			$lock
		);
		if ( null !== $activated ) {
			if ( $single_payment ) {
				RenewalPolicy::schedule_expiry( $activated, $lock, $activated->get_end_gmt() );
			}
			$saved_agreement = $order->get_meta( Agreement::ORDER_META );
			$record = is_array( $saved_agreement ) ? $saved_agreement : [];
			if ( $record ) {
				$record['summary'] = $record['summary'][ $plan_snapshot->get_selling_plan_id() ] ?? [];
				$record['order_id'] = $order->get_id();
			}
			CouponTerms::after_payment( $activated, $lock );
			$activated = Contracts::get( $contract_id ) ?? $activated;
			History::add( $activated, History::TYPE_CREATED, [ 'creation_key' => 'created', 'payload' => $record ? [ 'agreement' => $record ] : [ 'source' => $order->get_created_via() ] ] );
		}

		return $activated;
	}

	/**
	 * One of the order's addresses, limited to the contract address fields.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $type  `billing` or `shipping`.
	 * @return array<string, mixed>
	 */
	private function map_address( WC_Order $order, string $type ): array {
		return array_intersect_key( (array) $order->get_address( $type ), array_flip( AddressFields::FIELDS ) );
	}

	/**
	 * The payment token the order was charged with (the last one recorded), or null.
	 *
	 * @param WC_Order $order The order.
	 */
	private function get_payment_token_id( WC_Order $order ): ?int {
		$tokens = $order->get_payment_tokens();
		$token  = [] !== $tokens ? (int) end( $tokens ) : 0;

		return $token > 0 ? $token : null;
	}

	/**
	 * Record that a subscription was intended but not created: an order note, a
	 * log line, and the meta flag the order-received page reads.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $reason One of the REASON_* constants.
	 */
	private function record_deferral( WC_Order $order, string $reason ): void {
		$order->add_order_note( self::get_deferral_note( $order, $reason ) );
		$detail = self::REASON_PAYMENT_METHOD_CANNOT_RENEW === $reason ? ': ' . self::get_payment_method_log_detail( $order ) : '';
		wc_get_logger()->warning(
			sprintf( 'ContractCreationHandler: deferred contract creation for order %d (%s%s).', $order->get_id(), $reason, $detail ),
			[ 'source' => self::LOG_SOURCE ]
		);
		$order->update_meta_data( self::CREATION_DEFERRED_META, $reason );
		$order->save();
	}

	/**
	 * Why the order's payment method cannot charge renewals: one of the CAUSE_* constants.
	 * A method missing from this request's gateway list is reported as not found, which is
	 * all the check observes (its plugin may be inactive, or register only in some requests).
	 *
	 * @param WC_Order $order The order.
	 */
	private static function get_payment_method_problem( WC_Order $order ): string {
		if ( '' === $order->get_payment_method() ) {
			return self::CAUSE_MISSING;
		}

		return false === wc_get_payment_gateway_by_order( $order ) ? self::CAUSE_NOT_FOUND : self::CAUSE_UNSUPPORTED;
	}

	/**
	 * The log line's detail for a payment method that cannot renew.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function get_payment_method_log_detail( WC_Order $order ): string {
		$method_id = $order->get_payment_method();
		$details   = [
			self::CAUSE_MISSING     => 'the order has no payment method',
			self::CAUSE_NOT_FOUND   => sprintf( 'payment method "%s" was not found among the site\'s payment gateways', $method_id ),
			self::CAUSE_UNSUPPORTED => sprintf( 'payment method "%s" cannot charge renewals automatically', $method_id ),
		];

		return $details[ self::get_payment_method_problem( $order ) ];
	}

	/**
	 * The merchant's order note for a deferral: for a payment method that cannot renew it
	 * names the method, why, and the way forward; for every other reason the reason code.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $reason One of the REASON_* constants.
	 */
	private static function get_deferral_note( WC_Order $order, string $reason ): string {
		if ( self::REASON_PAYMENT_METHOD_CANNOT_RENEW === $reason ) {
			$method_id = $order->get_payment_method();
			$title     = $order->get_payment_method_title();
			$method    = '' === $title || $title === $method_id ? $method_id : sprintf( '%1$s (%2$s)', $title, $method_id );
			$causes    = [
				self::CAUSE_MISSING     => __( 'No subscription was created for this order: it has no payment method, so subscription renewals cannot be charged automatically.', 'woocommerce-subscriptions-lite' ),
				/* translators: %s: payment method, as its title and id ("PayPal (ppcp-gateway)"), or its id alone. */
				self::CAUSE_NOT_FOUND   => sprintf( __( 'No subscription was created for this order: its payment method, %s, was not found among this site\'s payment methods, so subscription renewals cannot be charged automatically.', 'woocommerce-subscriptions-lite' ), $method ),
				/* translators: %s: payment method, as its title and id ("Cash on delivery (cod)"), or its id alone. */
				self::CAUSE_UNSUPPORTED => sprintf( __( 'No subscription was created for this order: its payment method, %s, cannot charge subscription renewals automatically.', 'woocommerce-subscriptions-lite' ), $method ),
			];
			$next      = __( 'The order was paid as a one-time purchase. Refund it, or ask the customer to subscribe again with a payment method that supports subscriptions.', 'woocommerce-subscriptions-lite' );

			/* translators: 1: why no subscription was created, 2: what the merchant can do. */
			return sprintf( __( '%1$s %2$s', 'woocommerce-subscriptions-lite' ), $causes[ self::get_payment_method_problem( $order ) ], $next );
		}

		return sprintf(
			/* translators: %s: machine-readable reason code (e.g. "divergent_plans"). */
			__( 'No subscription was created automatically for this order (reason: %s). This order needs manual review.', 'woocommerce-subscriptions-lite' ),
			$reason
		);
	}
}
