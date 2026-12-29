<?php
/**
 * Cancellation - cancel a subscription now or at the end of the current period.
 *
 * Both modes stop scheduled renewals. Immediate cancellation also cancels an
 * unpaid order, leaving any in-flight charge to settlement under the contract lock.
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
	private const CANCELLABLE_STATUSES = [ ContractStatus::DRAFT, ContractStatus::ACTIVE, ContractStatus::SUSPENDED, ContractStatus::PAST_DUE, ContractStatus::PENDING_CANCELLATION ];

	/**
	 * Whether a contract in `$status` can be cancelled now.
	 *
	 * @param string $status Contract status slug.
	 */
	public static function can_cancel( string $status ): bool {
		return in_array( $status, self::CANCELLABLE_STATUSES, true );
	}

	/**
	 * Cancel immediately for a merchant or internal operation such as erasure.
	 * Repeating a cancellation also cleans up an order still left payable.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null
	 * @throws LifecycleNotAllowedException If the contract cannot be cancelled.
	 */
	public function cancel( int $contract_id ) {
		return $this->process_cancellation( $contract_id, false );
	}

	/**
	 * Choose the customer cancellation date from the locked subscription
	 * and its latest renewal.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null
	 * @throws LifecycleNotAllowedException If the customer may no longer cancel.
	 */
	public function cancel_for_customer( int $contract_id ) {
		return $this->process_cancellation( $contract_id, true );
	}

	/**
	 * Whether an otherwise eligible period-end request must take effect now.
	 *
	 * @param ContractView   $contract     The contract.
	 * @param CycleView|null $latest_cycle Its newest cycle, if any.
	 */
	public static function needs_immediate_cancellation( ContractView $contract, ?CycleView $latest_cycle ): bool {
		return in_array( $contract->get_status(), [ ContractStatus::SUSPENDED, ContractStatus::PAST_DUE ], true )
			|| ( null !== $latest_cycle && null !== Cycles::get_payable_order( $latest_cycle ) );
	}

	/**
	 * Recheck the caller's scope before choosing the cancellation timing.
	 *
	 * @param int  $contract_id  Contract id.
	 * @param bool $for_customer Whether to apply customer permissions and timing.
	 * @return ContractView|WP_Error|null
	 * @throws LifecycleNotAllowedException If this cancellation is unavailable.
	 */
	private function process_cancellation( int $contract_id, bool $for_customer ) {
		$lock     = HeldLocks::get( $contract_id );
		$acquired = null === $lock;
		if ( $acquired ) {
			$lock = PendingOperations::acquire( $contract_id, self::OPERATION );
			if ( null === $lock ) {
				return HeldLocks::get_conflict( $contract_id );
			}
		}

		try {
			$contract = Contracts::get( $contract_id );
			if ( null === $contract || Package::EXTENSION_SLUG !== $contract->get_extension_slug() ) {
				return null;
			}

			$status = $contract->get_status();
			if ( $for_customer ) {
				if ( ! current_user_can( CustomerActions::MANAGE_CAPABILITY, $contract ) ) {
					return null;
				}
				if ( ! CustomerActionRules::can_cancel( $status ) ) {
					throw new LifecycleNotAllowedException( 'The customer cannot cancel this subscription.' );
				}
			} elseif ( ContractStatus::CANCELLED !== $status && ! self::can_cancel( $status ) ) {
				throw new LifecycleNotAllowedException( 'This subscription cannot be cancelled in its current status.' );
			}

			$latest_cycle = Cycles::get_latest( $contract_id );
			if ( $for_customer && Cycles::needs_payment_recovery( $contract, $latest_cycle ) ) {
				throw new LifecycleNotAllowedException( 'The paid renewal must settle before the customer can cancel.' );
			}
			if ( $for_customer && ! self::needs_immediate_cancellation( $contract, $latest_cycle ) ) {
				return $this->schedule_cancellation( $contract, $lock );
			}

			return $this->cancel_now( $contract, $latest_cycle, $lock );
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * Cancel `$contract`, and its newest cycle if its order can still be paid, under the held lock.
	 *
	 * @param ContractView   $contract     Contract in a cancellable status, or already cancelled.
	 * @param CycleView|null $latest_cycle Its newest cycle, if any.
	 * @param ContractLock   $lock         The held lock on the contract.
	 * @return ContractView|null The cancelled contract; null when it no longer exists.
	 */
	private function cancel_now( ContractView $contract, ?CycleView $latest_cycle, ContractLock $lock ): ?ContractView {
		// Before the contract: if this throws, the subscription can still be cancelled again.
		if ( null !== $latest_cycle ) {
			self::cancel_unpaid_cycle( $latest_cycle, ContractStatus::CANCELLED, $lock );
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
	 * Cancel a cycle and its order, as part of cancelling or suspending the subscription, if the
	 * order can still be paid; any other cycle is left alone. The cycle goes first: settlement of the
	 * cancelled order then writes nothing, and a payment that arrives later is flagged for a refund.
	 * A failure to cancel the order is logged, not thrown.
	 *
	 * @param CycleView    $cycle           The cycle, as stored now.
	 * @param string       $contract_status Why the cycle is cancelled: the subscription is `cancelled` or `suspended`.
	 * @param ContractLock $lock            The held lock on its contract.
	 * @throws ContractLockedException If the lock was lost.
	 */
	public static function cancel_unpaid_cycle( CycleView $cycle, string $contract_status, ContractLock $lock ): void {
		$order = Cycles::get_payable_order( $cycle );
		if ( null === $order ) {
			return;
		}

		$cancelled = self::cancel_cycle( $cycle, $order->get_id(), $lock );
		if ( $cancelled ) {
			self::cancel_order( $order, $cycle->get_contract_id(), $contract_status );
		}
	}

	/**
	 * Cancel an unpaid cycle whose order is cancelled next ({@see self::cancel_order()}). A cycle
	 * already cancelled is left as it is.
	 *
	 * @param CycleView    $cycle    The cycle, as stored now.
	 * @param int          $order_id Its order, for the log.
	 * @param ContractLock $lock     The held lock on its contract.
	 * @return bool Whether the cycle is cancelled; false, logged, when it changed meanwhile.
	 * @throws ContractLockedException If the lock was lost.
	 */
	public static function cancel_cycle( CycleView $cycle, int $order_id, ContractLock $lock ): bool {
		if ( CycleStatus::CANCELLED === $cycle->get_status() ) {
			return true;
		}

		$cancelled = Contracts::transition_cycle(
			$cycle->get_id(),
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'from_status'    => $cycle->get_status(),
				'to_status'      => CycleStatus::CANCELLED,
			],
			$lock
		);
		if ( ! $cancelled ) {
			$contract_id = $cycle->get_contract_id();
			self::log_order_failure( sprintf( 'Cycle %d of contract %d changed while it was being cancelled; its order %d is not cancelled.', $cycle->get_id(), $contract_id, $order_id ), $contract_id, $order_id );
		}

		return $cancelled;
	}

	/**
	 * Cancel the order of a cancelled cycle, with a note saying why. A failure is logged, not
	 * thrown, whatever a callback on the order's status change does.
	 *
	 * @param WC_Order $order           The unpaid renewal order.
	 * @param int      $contract_id     Contract id.
	 * @param string   $contract_status Why it is cancelled: the subscription is `cancelled` or `suspended`.
	 */
	public static function cancel_order( WC_Order $order, int $contract_id, string $contract_status ): void {
		$order_id   = $order->get_id();
		$order_note = ContractStatus::SUSPENDED === $contract_status
			/* translators: %d: subscription number. */
			? __( 'Order cancelled because subscription #%d was suspended.', 'woocommerce-subscriptions-lite' )
			/* translators: %d: subscription number. */
			: __( 'Order cancelled because subscription #%d was cancelled.', 'woocommerce-subscriptions-lite' );

		try {
			$order_cancelled = $order->update_status( OrderStatus::CANCELLED, sprintf( $order_note, $contract_id ) );
			if ( ! $order_cancelled ) {
				self::log_order_failure( sprintf( 'Renewal order %d of contract %d could not be cancelled and may still be payable.', $order_id, $contract_id ), $contract_id, $order_id );
			}
		} catch ( Throwable $e ) {
			self::log_order_failure( sprintf( 'Cancelling renewal order %d of contract %d was cut short: %s', $order_id, $contract_id, $e->getMessage() ), $contract_id, $order_id );
		}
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
	 * Schedule the end of the current period, preserving an existing end date.
	 *
	 * @param ContractView $contract Active contract.
	 * @param ContractLock $lock     The held lock on the contract.
	 */
	private function schedule_cancellation( ContractView $contract, ContractLock $lock ): ?ContractView {
		$pending_contract = Contracts::update( $contract->get_id(), [ 'extension_slug' => Package::EXTENSION_SLUG ] + $this->get_period_end_fields( $contract ), $lock );
		if ( null === $pending_contract ) {
			return null;
		}

		History::add( $pending_contract, History::TYPE_CANCELLATION_SCHEDULED, [ 'payload' => [ 'end_gmt' => $pending_contract->get_end_gmt() ] ] );

		/**
		 * Fires after a contract is set to end with its current period.
		 * Runs under the contract lock: a callback writes the contract with
		 * `HeldLocks::get( $id )`, since an unlocked write is refused, and passes
		 * `$contract->get_extension_slug()` as the owner; a non-owner slug throws.
		 *
		 * @param ContractView $pending_contract The pending-cancellation contract.
		 */
		do_action( 'woocommerce_subscriptions_lite_contract_pending_cancellation', $pending_contract );

		return $pending_contract;
	}

	/**
	 * The fields that wind `$contract` down: pending-cancellation, no next-due moment, and
	 * the period end as its end date unless one is already set.
	 *
	 * @param ContractView $contract Active contract.
	 * @return array<string, string|null>
	 */
	private function get_period_end_fields( ContractView $contract ): array {
		$fields = [
			'status'           => ContractStatus::PENDING_CANCELLATION,
			'next_payment_gmt' => null,
		];

		$period_end = $contract->get_next_payment_gmt();
		if ( null === $contract->get_end_gmt() && null !== $period_end ) {
			$fields['end_gmt'] = $period_end;
		}

		return $fields;
	}
}
