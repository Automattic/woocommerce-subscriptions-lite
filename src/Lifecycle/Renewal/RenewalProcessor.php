<?php
/**
 * RenewalProcessor - renews a Lite contract: one cycle, one order, one charge.
 *
 * Runs under the contract lock (the dispatcher's, or Renew now's own) held through the charge;
 * the next lock holder resumes a cycle an interrupted run left pending. A gateway declaring the
 * engine's feature and `subscriptions` is charged through the engine; any other gets a manual
 * renewal order, with the contract past due until it is paid.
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
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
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
	 * Last manual attempt claimed under this contract's lock.
	 */
	private const ATTEMPT_META_KEY = '_wcsl_manual_renewal_attempt';

	/**
	 * Failure reason recorded on a cycle whose renewal order could not be built.
	 */
	public const REASON_ORDER_BUILD_FAILED = 'order-build-failed';

	/**
	 * Renew an active subscription under the dispatcher's lock.
	 *
	 * @param ContractView      $contract The contract read under the lock.
	 * @param DateTimeImmutable $anchor   The due moment.
	 * @param DateTimeImmutable $now      The current moment.
	 * @param ContractLock      $lock     The held lock.
	 */
	public function renew( ContractView $contract, DateTimeImmutable $anchor, DateTimeImmutable $now, ContractLock $lock ): ?WC_Order {
		if ( ContractStatus::ACTIVE !== $contract->get_status() || Package::EXTENSION_SLUG !== $contract->get_extension_slug() ) {
			return null;
		}

		return $this->process_renewal( $contract, Cycles::get_latest( $contract->get_id() ), $anchor, $now, false, $lock );
	}

	/**
	 * Bill the period or resume an interrupted renewal with the head read under the lock.
	 *
	 * @param ContractView      $contract The contract.
	 * @param CycleView|null    $head     The newest cycle.
	 * @param DateTimeImmutable $anchor   The due moment.
	 * @param DateTimeImmutable $now      The current moment.
	 * @param bool              $manual   Whether to retry a failed renewal.
	 * @param ContractLock      $lock     The held lock.
	 */
	private function process_renewal( ContractView $contract, ?CycleView $head, DateTimeImmutable $anchor, DateTimeImmutable $now, bool $manual, ContractLock $lock ): ?WC_Order {
		$contract_id = $contract->get_id();
		$terms       = ContractTerms::get_billing_terms_for( $contract );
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

		$cycle = $this->take_cycle( $contract, $head, $anchor, $now, $manual, $terms, $lock );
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

		$this->collect_payment( $contract, $cycle, $order, $now, $lock );

		return $order;
	}

	/**
	 * Forms share the same attempt until one submission consumes it.
	 *
	 * @param int $contract_id Contract id.
	 * @throws RuntimeException If the stored attempt cannot be advanced safely.
	 */
	public static function get_next_manual_attempt( int $contract_id ): int {
		$values = Contracts::get_meta( $contract_id, self::ATTEMPT_META_KEY );
		if ( [] === $values ) {
			return 1;
		}

		// Only a single canonical decimal value can identify the last attempt.
		$value = $values[0] ?? null;
		if ( 1 !== count( $values ) || ! is_string( $value ) || (string) (int) $value !== $value || (int) $value < 1 || PHP_INT_MAX === (int) $value ) {
			throw new RuntimeException( 'Invalid manual renewal attempt.' );
		}

		return (int) $value + 1;
	}

	/**
	 * Renew only the period the administrator saw. Settlement may have billed the
	 * same cycle without changing the contract status while the form was open.
	 *
	 * @param int    $contract_id           Contract id.
	 * @param string $expected_status       Displayed contract status.
	 * @param int    $expected_cycle_id     Displayed newest cycle id.
	 * @param string $expected_cycle_status Displayed newest cycle status.
	 * @param int    $expected_attempt      Displayed manual attempt number.
	 * @return WC_Order|WP_Error|null The renewal order; a lock conflict when another operation holds
	 *                                the lock; null when the contract is not renewable now.
	 */
	public function renew_now( int $contract_id, string $expected_status, int $expected_cycle_id, string $expected_cycle_status, int $expected_attempt ) {
		$lock     = HeldLocks::get( $contract_id );
		$acquired = null === $lock;
		if ( $acquired ) {
			$lock = HeldLocks::acquire( $contract_id, self::OPERATION );
			if ( null === $lock ) {
				return HeldLocks::get_conflict( $contract_id );
			}
		}

		try {
			$contract = Contracts::get( $contract_id );
			if ( null === $contract || $contract->get_status() !== $expected_status ) {
				return null;
			}

			$head = Cycles::get_latest( $contract_id );
			if ( null === $head || $head->get_id() !== $expected_cycle_id || $head->get_status() !== $expected_cycle_status
				|| ! self::can_renew_now( $contract, $head ) ) {
				return null;
			}

			// An inconclusive charge can leave the contract and cycle unchanged.
			// Consume this form before handing off, even if the gateway throws.
			if ( self::get_next_manual_attempt( $contract_id ) !== $expected_attempt ) {
				return null;
			}
			$claimed = Contracts::update_meta( $contract_id, Package::EXTENSION_SLUG, self::ATTEMPT_META_KEY, $expected_attempt, null, $lock );
			if ( ! $claimed ) {
				return null;
			}

			$utc    = new DateTimeZone( 'UTC' );
			$now    = new DateTimeImmutable( 'now', $utc );
			$anchor = $contract->get_next_payment_gmt() ?? $head->get_ends_at_gmt();

			return $this->process_renewal( $contract, $head, null === $anchor ? $now : new DateTimeImmutable( $anchor, $utc ), $now, true, $lock );
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * An active subscription may start a new period once its newest billed one has started, so
	 * at most one period is paid ahead. It also needs a gateway that charges automatically: an
	 * order to pay by hand exists only from the renewal date. Both active and past due
	 * subscriptions can retry the newest unpaid renewal.
	 *
	 * @param ContractView   $contract The contract.
	 * @param CycleView|null $head     Its newest cycle.
	 */
	public static function can_renew_now( ContractView $contract, ?CycleView $head ): bool {
		if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug() || null === $head || $contract->get_id() !== $head->get_contract_id() ) {
			return false;
		}

		$is_active = ContractStatus::ACTIVE === $contract->get_status();
		if ( $is_active && ! RenewalGateways::can_charge_renewals( (string) $contract->get_payment_method() ) ) {
			return false;
		}

		if ( CycleStatus::BILLED === $head->get_status() ) {
			return $is_active && $head->get_starts_at_gmt() <= gmdate( 'Y-m-d H:i:s' );
		}

		return ( $is_active || ContractStatus::PAST_DUE === $contract->get_status() )
			&& CycleStatus::PROCESSING !== $head->get_status()
			&& Cycles::needs_payment( $head );
	}

	/**
	 * Take the cycle this run renews: resume a pending or (manual) failed head, else append the
	 * next one. Null when the head waits on a charge confirmation, or already settled and only
	 * its contract write was lost: that write is re-applied here (re-arm or mark past due), so a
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
	private function take_cycle( ContractView $contract, CycleView $head, DateTimeImmutable $anchor, DateTimeImmutable $now, bool $manual, BillingTerms $terms, ContractLock $lock ): ?CycleView {
		switch ( $head->get_status() ) {
			case CycleStatus::PENDING:
				// The lock excludes a concurrent run, so a pending head is one an interrupted run left.
				return $head;
			case CycleStatus::FAILED:
				if ( ! $manual ) {
					$this->reapply_failure( $contract, $head, $lock );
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

		if ( CycleStatus::BILLED === $head->get_status() && new DateTimeImmutable( $head->get_ends_at_gmt(), new DateTimeZone( 'UTC' ) ) >= $ends_at ) {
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
	 * Re-apply the contract write of a failed settlement: mark the subscription past due.
	 *
	 * @param ContractView $contract The contract.
	 * @param CycleView    $head     The failed newest cycle.
	 * @param ContractLock $lock     The held lock.
	 */
	private function reapply_failure( ContractView $contract, CycleView $head, ContractLock $lock ): void {
		$this->log( 'warning', sprintf( 'contract %d is due while its newest renewal failed; it remains past due until the renewal is paid.', $contract->get_id() ), $contract->get_id() );
		PastDue::mark( $lock, $contract, $head, PastDue::REASON_RENEWAL_FAILED );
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

		$items_snapshot_id = BilledItems::store_or_reuse( $lock, $contract );
		$order             = ( new RenewalOrderBuilder() )->build( $contract, $cycle );
		if ( null === $order ) {
			// The renewal is owed but cannot be billed: fail the cycle and mark the contract past due, as
			// for a dead order. Renew now retries it once the cause (a deleted product, a
			// database error) is fixed.
			$this->log( 'error', sprintf( 'contract %d: the renewal order could not be built; the renewal failed and the contract is past due until it is renewed by hand.', $contract->get_id() ), $contract->get_id() );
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
				PastDue::mark( $lock, $contract, $cycle, PastDue::REASON_RENEWAL_FAILED );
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

		if ( ! RenewalGateways::can_charge_renewals( (string) $contract->get_payment_method() ) ) {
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
	 * on this order, and mark the contract past due, so it is not charged again.
	 * Paying the order settles the cycle and resumes the contract. Under the lock the cycle
	 * cannot move, so a lost compare-and-set is an anomaly: it is logged and the contract is left alone.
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
			$this->log( 'warning', sprintf( 'contract %d: cycle %d is no longer pending on order %d; the contract is unchanged.', $contract->get_id(), $cycle->get_id(), $order->get_id() ), $contract->get_id() );
			return;
		}

		PastDue::mark( $lock, $contract, $cycle, PastDue::REASON_AWAITING_PAYMENT );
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
