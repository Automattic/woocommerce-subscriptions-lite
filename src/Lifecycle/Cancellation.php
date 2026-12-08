<?php
/**
 * Cancellation - cancel a subscription now or at the end of the current period.
 *
 * Both modes clear the contract's next-due moment, which is what stops renewals, and its
 * {@see HoldAnchor}. Cancelling now also cancels a renewal order that can still be paid; one
 * whose payment awaits confirmation is left to {@see Settlement}. Both run under the engine's
 * contract lock ({@see HeldLocks}).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\Settlement;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Throwable;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Cancel a contract.
 */
final class Cancellation {

	/**
	 * Operation label of a cancellation's contract lock.
	 */
	public const OPERATION = 'cancel';

	/**
	 * Statuses {@see self::cancel()} moves to cancelled.
	 */
	private const CANCELLABLE_STATUSES = [ ContractStatus::DRAFT, ContractStatus::ACTIVE, ContractStatus::ON_HOLD, ContractStatus::PENDING_CANCELLATION ];

	/**
	 * Statuses of a renewal order the customer can still pay. An on-hold order is not one: its
	 * payment awaits confirmation.
	 */
	private const PAYABLE_ORDER_STATUSES = [ OrderStatus::PENDING, OrderStatus::FAILED ];

	/**
	 * Whether a contract in `$status` can be cancelled now.
	 *
	 * @param string $status Contract status slug.
	 */
	public static function can_cancel( string $status ): bool {
		return in_array( $status, self::CANCELLABLE_STATUSES, true );
	}

	/**
	 * Cancel a draft, active, on-hold or pending-cancellation contract now, under its lock.
	 * Repeating it on a cancelled contract only cancels an order still left payable, and succeeds.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null The cancelled contract; a lock conflict when another
	 *                                    operation holds the lock; null when it does not exist or is not Lite's.
	 * @throws LifecycleNotAllowedException If the contract's status cannot be cancelled.
	 */
	public function cancel( int $contract_id ) {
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
			if ( null === $contract ) {
				return null;
			}

			$status = $contract->get_status();
			if ( ContractStatus::CANCELLED !== $status && ! self::can_cancel( $status ) ) {
				throw new LifecycleNotAllowedException( 'Only a draft, active, on-hold or pending-cancellation contract can be cancelled.' );
			}

			return $this->cancel_now( $contract, Cycles::get_latest( $contract_id ), $lock );
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * Cancel `$contract` and its unpaid newest cycle under the held lock.
	 *
	 * @param ContractView   $contract     Contract in a cancellable status, or already cancelled.
	 * @param CycleView|null $latest_cycle Its newest cycle, if any.
	 * @param ContractLock   $lock         The held lock on the contract.
	 * @return ContractView|null The cancelled contract; null when it no longer exists.
	 */
	private function cancel_now( ContractView $contract, ?CycleView $latest_cycle, ContractLock $lock ): ?ContractView {
		// Before the contract: if this throws, the subscription can still be cancelled again.
		if ( null !== $latest_cycle ) {
			self::cancel_unpaid_cycle( $latest_cycle, $lock );
		}

		$cancelled_contract = $contract;
		if ( ContractStatus::CANCELLED !== $contract->get_status() ) {
			$cancelled_contract = Contracts::update(
				$contract->get_id(),
				[
					'extension_slug'   => Package::EXTENSION_SLUG,
					'status'           => ContractStatus::CANCELLED,
					'next_payment_gmt' => null,
				],
				$lock
			);
			if ( null === $cancelled_contract ) {
				return null;
			}

			History::add( $cancelled_contract, History::TYPE_CANCELLED );

			HoldAnchor::clear( $lock );
		}

		/**
		 * Fires after a contract is cancelled, also for a repeated cancel. Runs under the
		 * contract lock: a callback writes the contract with `HeldLocks::get( $id )`, since
		 * an unlocked write is refused, and passes `$contract->get_extension_slug()` as the
		 * owner; a non-owner slug throws.
		 *
		 * @param ContractView $cancelled_contract The cancelled contract.
		 */
		do_action( 'woocommerce_subscriptions_lite_contract_cancelled', $cancelled_contract );

		return $cancelled_contract;
	}

	/**
	 * Cancel a cycle and its order, as part of cancelling the subscription, if the order can still be
	 * paid; any other cycle is left alone. The cycle goes first: settlement of the cancelled order
	 * then writes nothing, and a payment that arrives later is flagged for a refund. A failure to
	 * cancel the order is logged, not thrown.
	 *
	 * @param CycleView    $cycle The cycle, as stored now.
	 * @param ContractLock $lock  The held lock on its contract.
	 * @throws ContractLockedException If the lock was lost.
	 */
	public static function cancel_unpaid_cycle( CycleView $cycle, ContractLock $lock ): void {
		$order = self::get_payable_order( $cycle );
		if ( null === $order ) {
			return;
		}

		$contract_id = $cycle->get_contract_id();
		$order_id    = $order->get_id();
		$cancelled   = Contracts::transition_cycle(
			$cycle->get_id(),
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'from_status'    => $cycle->get_status(),
				'to_status'      => CycleStatus::CANCELLED,
			],
			$lock
		);
		if ( ! $cancelled ) {
			self::log_order_failure( sprintf( 'Cancellation: cycle %d of contract %d changed while it was being cancelled; its order %d is not cancelled.', $cycle->get_id(), $contract_id, $order_id ), $contract_id, $order_id );
			return;
		}

		try {
			/* translators: %d: subscription number. */
			$order_cancelled = $order->update_status( OrderStatus::CANCELLED, sprintf( __( 'Order cancelled because subscription #%d was cancelled.', 'woocommerce-subscriptions-lite' ), $contract_id ) );
			if ( ! $order_cancelled ) {
				self::log_order_failure( sprintf( 'Cancellation: renewal order %d could not be cancelled with contract %d and may still be payable.', $order_id, $contract_id ), $contract_id, $order_id );
			}
		} catch ( Throwable $e ) {
			self::log_order_failure( sprintf( 'Cancellation: cancelling renewal order %d with contract %d was cut short: %s', $order_id, $contract_id, $e->getMessage() ), $contract_id, $order_id );
		}
	}

	/**
	 * The order of an unbilled cycle when the customer can still pay it, else null.
	 *
	 * @param CycleView $cycle The cycle.
	 */
	private static function get_payable_order( CycleView $cycle ): ?WC_Order {
		if ( CycleStatus::BILLED === $cycle->get_status() ) {
			return null;
		}

		$order = wc_get_order( (int) $cycle->get_order_id() );

		return $order instanceof WC_Order && $order->has_status( self::PAYABLE_ORDER_STATUSES ) ? $order : null;
	}

	/**
	 * Log a failure to cancel a renewal order, under the Lite source.
	 *
	 * @param string $message     Message.
	 * @param int    $contract_id Contract id.
	 * @param int    $order_id    Renewal order id.
	 */
	private static function log_order_failure( string $message, int $contract_id, int $order_id ): void {
		wc_get_logger()->error(
			$message,
			[
				'source'      => Package::EXTENSION_SLUG,
				'contract_id' => $contract_id,
				'order_id'    => $order_id,
			]
		);
	}

	/**
	 * Wind an active or on-hold contract down at the end of the current period, under its
	 * lock: it moves to pending-cancellation and, when it has no end date yet, ends at its
	 * next-due moment (the hold anchor for a held contract). Repeating it on a
	 * pending-cancellation contract writes nothing and still succeeds. A contract
	 * with a renewal order that can still be paid is cancelled now instead.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null The pending-cancellation or cancelled contract; a lock conflict when another
	 *                                    operation holds the lock; null when it does not exist or is not Lite's.
	 * @throws LifecycleNotAllowedException If the contract is not active, on hold or pending cancellation.
	 */
	public function cancel_at_period_end( int $contract_id ) {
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
			if ( null === $contract ) {
				return null;
			}

			$status = $contract->get_status();
			if ( ! in_array( $status, [ ContractStatus::ACTIVE, ContractStatus::ON_HOLD, ContractStatus::PENDING_CANCELLATION ], true ) ) {
				throw new LifecycleNotAllowedException( 'Only an active or on-hold contract can be cancelled at period end.' );
			}

			$latest_cycle = Cycles::get_latest( $contract_id );
			if ( null !== $latest_cycle && null !== self::get_payable_order( $latest_cycle ) ) {
				return $this->cancel_now( $contract, $latest_cycle, $lock );
			}

			$pending_contract = $contract;
			if ( ContractStatus::PENDING_CANCELLATION !== $status ) {
				$pending_contract = Contracts::update( $contract_id, [ 'extension_slug' => Package::EXTENSION_SLUG ] + $this->get_period_end_fields( $contract ), $lock );
				if ( null === $pending_contract ) {
					return null;
				}

				History::add( $pending_contract, History::TYPE_CANCELLATION_SCHEDULED, [ 'payload' => [ 'end_gmt' => $pending_contract->get_end_gmt() ] ] );

				HoldAnchor::clear( $lock );
			}

			/**
			 * Fires after a contract is set to end with its current period, also for a repeat.
			 * Runs under the contract lock: a callback writes the contract with
			 * `HeldLocks::get( $id )`, since an unlocked write is refused, and passes
			 * `$contract->get_extension_slug()` as the owner; a non-owner slug throws.
			 *
			 * @param ContractView $pending_contract The pending-cancellation contract.
			 */
			do_action( 'woocommerce_subscriptions_lite_contract_pending_cancellation', $pending_contract );

			return $pending_contract;
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * The fields that wind `$contract` down: pending-cancellation, no next-due moment, and
	 * the period end as its end date unless one is already set.
	 *
	 * @param ContractView $contract Active or on-hold contract.
	 * @return array<string, string|null>
	 */
	private function get_period_end_fields( ContractView $contract ): array {
		$fields = [
			'status'           => ContractStatus::PENDING_CANCELLATION,
			'next_payment_gmt' => null,
		];

		$period_end = $contract->get_next_payment_gmt();
		if ( null === $period_end && ContractStatus::ON_HOLD === $contract->get_status() ) {
			$period_end = HoldAnchor::read( $contract->get_id() );
		}

		if ( null === $contract->get_end_gmt() && null !== $period_end ) {
			$fields['end_gmt'] = $period_end;
		}

		return $fields;
	}
}
