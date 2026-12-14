<?php
/**
 * RenewalProcessor - renews a Lite contract: one cycle, one order, one charge.
 *
 * Runs under the contract lock (the dispatcher's, or Renew now's own) held through the charge;
 * the next lock holder resumes a cycle an interrupted run left pending. A gateway declaring the
 * engine's feature and `subscriptions` is charged through the engine; any other gets a manual
 * renewal order, with the contract on hold until it is paid.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Payments;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\BilledItems;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Hold;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\RenewalPolicy;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use DateTimeImmutable;
use DateTimeZone;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Renewal processor.
 */
final class RenewalProcessor {

	/**
	 * Operation label of a Renew now run's contract lock.
	 */
	public const OPERATION = 'renewal';

	/**
	 * Failure reason recorded on a cycle whose renewal order could not be built.
	 */
	public const REASON_ORDER_BUILD_FAILED = 'order-build-failed';

	/** A retry collects the outstanding order, even if future renewals have been repriced. */
	public static function payment_for_review( ContractView $contract ): array {
		$head = Cycles::get_latest( $contract->get_id() );
		if ( ! $head || CycleStatus::PROCESSING === $head->get_status() ) {
			throw new \DomainException( __( 'There is no renewal available to charge.', 'woocommerce-subscriptions-lite' ) );
		}

		$retry = in_array( $head->get_status(), [ CycleStatus::PENDING, CycleStatus::FAILED ], true );
		$order = $retry && $head->get_order_id() ? wc_get_order( $head->get_order_id() ) : false;
		if ( $order instanceof WC_Order && ! Settlement::is_dead( $order ) ) {
			if ( ! $order->has_status( [ OrderStatus::PENDING, OrderStatus::FAILED, OrderStatus::CHECKOUT_DRAFT ] ) ) {
				throw new \DomainException( __( 'The renewal order is no longer awaiting payment.', 'woocommerce-subscriptions-lite' ) );
			}
			return [ 'cycle_id' => $head->get_id() ] + self::order_payment( $order );
		}

		return [
			'cycle_id' => $head->get_id(),
			'order_id' => null,
			'currency' => $retry ? $head->get_currency() : $contract->get_currency(),
			'total'    => wc_format_decimal( $contract->get_billing_total(), wc_get_price_decimals() ),
			'gateway'  => (string) $contract->get_payment_method(),
			'tokens'   => $contract->get_payment_token_id() ? [ (int) $contract->get_payment_token_id() ] : [],
		];
	}

	private static function order_payment( WC_Order $order ): array {
		return [
			'order_id' => $order->get_id(),
			'currency' => $order->get_currency(),
			'total'    => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
			'gateway'  => $order->get_payment_method(),
			'tokens'   => array_map( 'intval', $order->get_payment_tokens() ),
		];
	}

	/**
	 * Renew `$contract` for the period due at `$anchor` under `$lock` (the dispatcher's or
	 * Renew now's), registered as held in this request; every engine write passes it.
	 *
	 * @param ContractView      $contract The contract (read under the lock, with its items and addresses).
	 * @param DateTimeImmutable $anchor   The due moment the period is anchored on.
	 * @param DateTimeImmutable $now      The current moment.
	 * @param bool              $manual   Whether a person asked for the renewal (retries a failed cycle).
	 * @param ContractLock      $lock     The held lock on the contract.
	 * @param bool              $new_period Whether this is the first period after resuming.
	 * @param array|null        $reviewed_payment Payment approved by the manager, if applicable.
	 * @return WC_Order|null The renewal order; null when nothing was renewed (in flight,
	 *                       awaiting payment, no valid billing terms, or the order could not be built).
	 */
	public function renew( ContractView $contract, DateTimeImmutable $anchor, DateTimeImmutable $now, bool $manual, ContractLock $lock, bool $new_period = false, ?array $reviewed_payment = null ): ?WC_Order {
		$contract_id = $contract->get_id();
		$terms       = ContractTerms::get_billing_terms_for( $contract );
		$head        = Cycles::get_latest( $contract_id );
		if ( null === $terms || null === $head ) {
			$this->log( 'warning', sprintf( 'contract %d cannot be renewed: it has no valid saved billing terms, or no billing chain; its next payment date is cleared.', $contract_id ), $contract_id );
			Contracts::update(
				$contract_id,
				[
					'extension_slug'   => Package::EXTENSION_SLUG,
					'next_payment_gmt' => null,
				],
				$lock
			);
			return null;
		}

		$previous_anchor = $anchor;
		$anchor = RenewalPolicy::before_renew( $contract, $anchor, $now, $manual, $lock, $head, $terms->get_max_cycles() );
		if ( null === $anchor ) {
			return null;
		}

		if ( $anchor !== $previous_anchor ) {
			$terms = ContractTerms::get_billing_terms_for( $contract );
		}
		$cycle = $this->take_cycle( $contract, $head, $anchor, $now, $manual, $terms, $lock, $new_period );
		if ( null === $cycle ) {
			return null;
		}

		$order = $this->ensure_cycle_order( $contract, $cycle, $lock );
		if ( null === $order ) {
			return null;
		}

		if ( $order->has_status( OrderStatus::CHECKOUT_DRAFT ) ) {
			$order->set_status( OrderStatus::PENDING );
			$order->save();
		}

		if ( null !== $reviewed_payment ) {
			// Order hooks can run after the locked check. Verify the actual handoff too.
			$reviewed_payment['order_id'] = $reviewed_payment['order_id'] ?? $order->get_id();
			unset( $reviewed_payment['cycle_id'] );
			if ( self::order_payment( $order ) !== $reviewed_payment ) {
				throw new \DomainException( __( 'The renewal payment changed. Review it again.', 'woocommerce-subscriptions-lite' ) );
			}
		}
		$this->collect_payment( $contract, $cycle, $order, $now, $lock );

		return $order;
	}

	/**
	 * Renew a Lite contract now, on request (admin "Renew now"), under its lock: an active
	 * contract bills its next period; an on-hold contract with an unpaid renewal retries that
	 * renewal. The contract and its head are read after acquiring.
	 *
	 * @param int $contract_id Contract id.
	 * @param array|null $reviewed_payment Payment approved by the manager, if applicable.
	 * @return WC_Order|WP_Error|null The renewal order; a lock conflict when another operation holds
	 *                                the lock; null when the contract is not renewable now.
	 */
	public function renew_now( int $contract_id, ?array $reviewed_payment = null ) {
		$lock     = HeldLocks::get( $contract_id );
		$acquired = null === $lock;
		if ( $acquired ) {
			$lock = HeldLocks::acquire( $contract_id, self::OPERATION );
			if ( null === $lock ) {
				return HeldLocks::get_conflict( $contract_id );
			}
		}

		try {
			// can_renew_now() also checks the contract is Lite's.
			$contract = Contracts::get( $contract_id );
			if ( null === $contract || ! self::can_renew_now( $contract ) ) {
				return null;
			}
			if ( null !== $reviewed_payment && self::payment_for_review( $contract ) !== $reviewed_payment ) {
				throw new \DomainException( __( 'The renewal payment changed. Review it again.', 'woocommerce-subscriptions-lite' ) );
			}

			$utc    = new DateTimeZone( 'UTC' );
			$now    = new DateTimeImmutable( 'now', $utc );
			$head   = Cycles::get_latest( $contract_id );
			$anchor = $contract->get_next_payment_gmt() ?? ( null === $head ? null : $head->get_ends_at_gmt() );

			return $this->renew( $contract, null === $anchor ? $now : new DateTimeImmutable( $anchor, $utc ), $now, true, $lock, false, $reviewed_payment );
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * Whether Renew now applies to a contract: a Lite contract that is active (bills its next
	 * period now), or on hold with an unpaid renewal (retries that renewal).
	 *
	 * @param ContractView $contract The contract.
	 */
	public static function can_renew_now( ContractView $contract ): bool {
		if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug() ) {
			return false;
		}

		$status = $contract->get_status();

		return ( ContractStatus::ACTIVE === $status && empty( \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle::state( $contract->get_id() )['expire_at'] ) )
			|| ( 'past-due' === $status && Cycles::needs_payment( Cycles::get_latest( $contract->get_id() ) ) );
	}

	/** A cancelled or removed due order may be replaced without collecting payment. */
	public static function can_reissue( ContractView $contract ): bool {
		if ( 'past-due' !== $contract->get_status() ) {
			return false;
		}
		$cycle = Cycles::get_latest( $contract->get_id() );
		if ( ! $cycle || ! $cycle->get_order_id() || ! in_array( $cycle->get_status(), [ CycleStatus::FAILED, CycleStatus::PENDING ], true ) ) {
			return false;
		}
		$order = wc_get_order( $cycle->get_order_id() );
		return ! $order || Settlement::is_dead( $order );
	}

	public function reissue( ContractView $contract, ContractLock $lock ): ?WC_Order {
		if ( ! self::can_reissue( $contract ) ) {
			return null;
		}
		$cycle = Cycles::get_latest( $contract->get_id() );
		if ( CycleStatus::FAILED === $cycle->get_status() && ! Contracts::transition_cycle(
			$cycle->get_id(),
			[ 'extension_slug' => Package::EXTENSION_SLUG, 'from_status' => CycleStatus::FAILED, 'to_status' => CycleStatus::PENDING ],
			$lock
		) ) {
			return null;
		}
		$order = $this->ensure_cycle_order( $contract, $cycle, $lock );
		if ( $order ) {
			$order->update_status( OrderStatus::PENDING );
		}
		return $order;
	}

	/**
	 * Take the cycle this run renews: resume a pending or (manual) failed head, else append the
	 * next one. Null when the head waits on a charge confirmation, or already settled and only
	 * its contract write was lost: that write is re-applied here (re-arm or hold), so a
	 * settlement cut short never bills the same period twice.
	 *
	 * @param ContractView      $contract The contract.
	 * @param CycleView         $head     The newest cycle.
	 * @param DateTimeImmutable $anchor   The due moment.
	 * @param DateTimeImmutable $now      The current moment.
	 * @param bool              $manual   Whether a person asked.
	 * @param BillingTerms      $terms    The contract's billing terms.
	 * @param ContractLock      $lock     The held lock.
	 */
	private function take_cycle( ContractView $contract, CycleView $head, DateTimeImmutable $anchor, DateTimeImmutable $now, bool $manual, BillingTerms $terms, ContractLock $lock, bool $new_period ): ?CycleView {
		switch ( $head->get_status() ) {
			case CycleStatus::PENDING:
				// The lock excludes a concurrent run, so a pending head is one an interrupted run left.
				return $head;
			case CycleStatus::FAILED:
				if ( ! $manual ) {
					$this->reapply_hold( $contract, $head, $lock );
					return null;
				}
				$retried = Contracts::transition_cycle(
					$head->get_id(),
					[
						'extension_slug' => Package::EXTENSION_SLUG,
						'from_status'    => CycleStatus::FAILED,
						'to_status'      => CycleStatus::PENDING,
					],
					$lock
				);
				return $retried ? $head : null;
			case CycleStatus::PROCESSING:
				$this->log( 'info', sprintf( 'contract %d is due while its renewal awaits a charge confirmation; nothing is charged.', $contract->get_id() ), $contract->get_id() );
				return null;
			default:
				break;
		}

		[ $starts_at, $period_end ] = $terms->get_period_to_bill( $anchor, $now );
		$ends_at                    = $period_end->get_moment();

		if ( ! $new_period && CycleStatus::BILLED === $head->get_status() && new DateTimeImmutable( $head->get_ends_at_gmt(), new DateTimeZone( 'UTC' ) ) >= $ends_at ) {
			$this->reapply_schedule( $contract, $head, $now, $terms, $lock );
			return null;
		}

		// A due date off the billing-day schedule re-anchors it on its own day.
		BillingDay::store_reanchored_day( $lock, $period_end );

		// Null when the position is taken, which the lock leaves to a writer outside Lite.
		return Contracts::add_cycle(
			$contract->get_id(),
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'status'           => CycleStatus::PENDING,
				'count'            => (int) $head->get_count() + 1,
				'starts_at_gmt'    => $starts_at,
				'ends_at_gmt'      => $ends_at,
				'expected_total'   => $contract->get_billing_total(),
				'currency'         => $contract->get_currency() ?? get_woocommerce_currency(),
				'plan_snapshot_id' => $contract->get_plan_snapshot()->get_id(),
			],
			$lock
		);
	}

	/**
	 * Re-apply the contract write of a paid settlement: the next due moment after the billed
	 * head, rolled past now.
	 *
	 * @param ContractView      $contract The contract.
	 * @param CycleView         $head     The billed head.
	 * @param DateTimeImmutable $now      The current moment.
	 * @param BillingTerms      $terms    The contract's billing terms.
	 * @param ContractLock      $lock     The held lock.
	 */
	private function reapply_schedule( ContractView $contract, CycleView $head, DateTimeImmutable $now, BillingTerms $terms, ContractLock $lock ): void {
		$this->log( 'warning', sprintf( 'contract %d is due for a period its newest cycle already billed; its next due moment is re-applied.', $contract->get_id() ), $contract->get_id() );
		$next = $terms->get_next_due_after( new DateTimeImmutable( $head->get_ends_at_gmt(), new DateTimeZone( 'UTC' ) ), $now );
		BillingDay::store_reanchored_day( $lock, $next );
		Contracts::update(
			$contract->get_id(),
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'next_payment_gmt' => $next->get_moment(),
			],
			$lock
		);
	}

	/**
	 * Re-apply the contract write of a failed settlement: hold the contract until the
	 * customer pays the failed order.
	 *
	 * @param ContractView $contract The contract.
	 * @param CycleView    $head     The failed newest cycle.
	 * @param ContractLock $lock     The held lock.
	 */
	private function reapply_hold( ContractView $contract, CycleView $head, ContractLock $lock ): void {
		$this->log( 'warning', sprintf( 'contract %d is due while its newest renewal failed; it is put on hold until the renewal is paid.', $contract->get_id() ), $contract->get_id() );
		Hold::system_hold( $lock, $contract, $head, Hold::REASON_RENEWAL_FAILED );
	}

	/**
	 * The order of a taken cycle: its linked order when it has one that can still be paid,
	 * else a new draft from the contract's current items and total, linked in one
	 * compare-and-set with what it bills (a cancelled, trashed or deleted order is replaced).
	 *
	 * @param ContractView $contract The contract.
	 * @param CycleView    $cycle    The taken cycle.
	 * @param ContractLock $lock     The held lock.
	 */
	private function ensure_cycle_order( ContractView $contract, CycleView $cycle, ContractLock $lock ): ?WC_Order {
		$order_id = $cycle->get_order_id();
		$replaced = null === $order_id ? false : wc_get_order( $order_id );
		if ( $replaced instanceof WC_Order && ! Settlement::is_dead( $replaced ) ) {
			return $replaced;
		}

		$builder           = new RenewalOrderBuilder();
		$billed_items      = $builder->get_billed_items( $contract, $cycle );
		$items_snapshot_id = BilledItems::store_or_reuse( $lock, $contract, $billed_items );
		$order             = $builder->build( $contract, $cycle, $billed_items );
		if ( null === $order ) {
			// The renewal is owed but cannot be billed: fail the cycle and hold the contract, as
			// for a dead order. Renew now retries it once the cause (a deleted product, a
			// database error) is fixed.
			$this->log( 'error', sprintf( 'contract %d: the renewal order could not be built; the renewal failed and the contract is on hold until it is renewed by hand.', $contract->get_id() ), $contract->get_id() );
			$failed = Contracts::transition_cycle(
				$cycle->get_id(),
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'from_status'    => CycleStatus::PENDING,
					'to_status'      => CycleStatus::FAILED,
					'reason'         => self::REASON_ORDER_BUILD_FAILED,
				],
				$lock
			);
			if ( $failed ) {
				Hold::system_hold( $lock, $contract, $cycle, Hold::REASON_RENEWAL_FAILED );
			}
			return null;
		}

		if ( $replaced instanceof WC_Order ) {
			// Should the dead order still be paid (a late gateway confirmation), settlement finds
			// the renewal it was replaced on. Marked before the link, so a cycle never moves to a
			// new order without it; the mark has no effect while the cycle has the dead order.
			Settlement::mark_replaced( $replaced, $contract->get_id(), $cycle->get_id() );
		}

		$linked = Contracts::transition_cycle(
			$cycle->get_id(),
			[
				'extension_slug'    => Package::EXTENSION_SLUG,
				'from_status'       => CycleStatus::PENDING,
				'to_status'         => CycleStatus::PENDING,
				'order_id'          => $order->get_id(),
				'expected_total'    => $order->get_total(),
				'items_snapshot_id' => $items_snapshot_id,
			],
			$lock
		);
		if ( ! $linked ) {
			$order->delete( true );
			return null;
		}

		return $order;
	}

	/**
	 * Collect the order's payment: settle a paid order or an asynchronous charge in flight,
	 * complete a free one, charge through the engine when the gateway supports it, else leave
	 * the order (or a charge the gateway left pending) for the customer. Every charge first
	 * schedules its settlement ({@see Settlement::schedule_charge_settlement()}).
	 *
	 * @param ContractView      $contract The contract.
	 * @param CycleView         $cycle    The cycle being billed.
	 * @param WC_Order          $order    The pending renewal order.
	 * @param DateTimeImmutable $now      The current moment.
	 * @param ContractLock      $lock     The held lock, kept through the charge.
	 */
	private function collect_payment( ContractView $contract, CycleView $cycle, WC_Order $order, DateTimeImmutable $now, ContractLock $lock ): void {
		$settlement = new Settlement();

		// Paid, or an asynchronous charge in flight (a resumed run whose settlement was cut
		// short): settle what the order says instead of charging it again.
		if ( $order->is_paid() || $order->has_status( OrderStatus::ON_HOLD ) ) {
			$settlement->settle( $order, $now );
			return;
		}

		if ( (float) $order->get_total() <= 0 ) {
			Settlement::schedule_charge_settlement( $order->get_id() );
			$order->payment_complete();
			$settlement->settle( $order, $now );
			return;
		}

		if ( ! $contract->get_payment_token_id() || ! RenewalGateways::can_charge_renewals( (string) $contract->get_payment_method() ) ) {
			$this->leave_for_payment(
				$contract,
				$cycle,
				$order,
				__( 'Renewal order created for manual payment: the payment method cannot be charged automatically. The subscription is past due until the customer pays this order.', 'woocommerce-subscriptions-lite' ),
				$lock
			);
			return;
		}

		Settlement::schedule_charge_settlement( $order->get_id() );
		$handed_over = Payments::process_scheduled_payment( $order );
		$charged     = wc_get_order( $order->get_id() );
		if ( $charged instanceof WC_Order && $charged->has_status( OrderStatus::PENDING ) ) {
			// The gateway reported no outcome yet. A false hand-over may also mean it threw part
			// way, so that note does not claim the charge never ran.
			$this->leave_for_payment(
				$contract,
				$cycle,
				$charged,
				$handed_over
					? __( 'Renewal payment not completed yet: the payment gateway did not report an outcome. The subscription is past due until this order is paid.', 'woocommerce-subscriptions-lite' )
					: __( 'Renewal payment not completed: the payment gateway reported an error. Check the payment gateway logs before taking a payment again. The subscription is past due until this order is paid.', 'woocommerce-subscriptions-lite' ),
				$lock
			);
			return;
		}

		$settlement->settle( $order, $now );
	}

	/**
	 * Leave a pending renewal order for payment: note it, confirm the cycle is still pending
	 * on this order, and put the contract on the system hold, so it is not charged again.
	 * Paying the order settles the cycle and resumes the contract. Under the lock the cycle
	 * cannot move, so a lost compare-and-set is an anomaly: it is logged and nothing is held.
	 *
	 * @param ContractView $contract The contract.
	 * @param CycleView    $cycle    The cycle the order bills.
	 * @param WC_Order     $order    The pending renewal order.
	 * @param string       $note     Order note saying why the order awaits payment.
	 * @param ContractLock $lock     The held lock.
	 */
	private function leave_for_payment( ContractView $contract, CycleView $cycle, WC_Order $order, string $note, ContractLock $lock ): void {
		$order->add_order_note( $note );
		$pending = Contracts::transition_cycle(
			$cycle->get_id(),
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'from_status'    => CycleStatus::PENDING,
				'to_status'      => CycleStatus::PENDING,
				'order_id'       => $order->get_id(),
			],
			$lock
		);
		if ( ! $pending ) {
			$this->log( 'warning', sprintf( 'contract %d: cycle %d is no longer pending on order %d; the contract is not held for its payment.', $contract->get_id(), $cycle->get_id(), $order->get_id() ), $contract->get_id() );
			return;
		}

		Hold::system_hold( $lock, $contract, $cycle, Hold::REASON_AWAITING_PAYMENT );
	}

	/**
	 * Log under the Lite source.
	 *
	 * @param string $level       Log level.
	 * @param string $message     Message, without the class prefix.
	 * @param int    $contract_id Contract id.
	 */
	private function log( string $level, string $message, int $contract_id ): void {
		wc_get_logger()->log(
			$level,
			'RenewalProcessor: ' . $message,
			[
				'source'      => Package::EXTENSION_SLUG,
				'contract_id' => $contract_id,
			]
		);
	}
}
