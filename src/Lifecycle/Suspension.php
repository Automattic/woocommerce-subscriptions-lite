<?php
/**
 * Suspension - stop an active subscription's renewals until it is resumed or cancelled.
 *
 * Suspending takes effect at once and clears the next payment. An unpaid renewal is cancelled with
 * its order, so it cannot be paid while the subscription is suspended. Paid cycles, the end date
 * and the billing day stay as they are. So does a payment that awaits confirmation (its order is
 * On hold). The history keeps the date it cleared.
 *
 * The subscription is updated first, so it never renews with its unpaid renewal already cancelled.
 * The other steps follow, and {@see PendingOperations} completes them when they are interrupted.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\Settlement;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use RuntimeException;
use Throwable;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Suspend a contract.
 */
final class Suspension {

	/**
	 * Operation label of a suspension's contract lock.
	 */
	public const OPERATION = 'suspend';

	/**
	 * Whether a contract in `$status` can be suspended now.
	 *
	 * @param string $status Contract status slug.
	 */
	public static function can_suspend( string $status ): bool {
		return ContractStatus::ACTIVE === $status;
	}

	/**
	 * Whether a suspension took effect: the subscription update is its first write, and the
	 * remaining steps only follow it.
	 *
	 * @param string $status Contract status slug.
	 */
	public static function is_started( string $status ): bool {
		return ContractStatus::SUSPENDED === $status;
	}

	/**
	 * Suspend immediately for a merchant. A contract that is already suspended is
	 * returned as it is, with no new history entry. Once the contract is suspended, a failure to
	 * cancel the unpaid cycle or write the history entry is retried in the background
	 * ({@see PendingOperations}); a failure to cancel its order is only logged.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null The suspended contract; a conflict when another operation holds the
	 *                                    lock or is not finished; null when Lite has no such contract.
	 * @throws LifecycleNotAllowedException If the contract is neither active nor suspended, also after
	 *                                      a missed payment was recorded first. A failed write that
	 *                                      leaves it active is thrown as it is.
	 */
	public function suspend( int $contract_id ) {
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
			if ( ContractStatus::SUSPENDED === $contract->get_status() ) {
				return $contract;
			}

			$latest_cycle = Cycles::get_latest( $contract_id );
			$paid_order   = self::get_unrecorded_paid_order( $contract, $latest_cycle );
			if ( null !== $paid_order ) {
				// Suspending clears the dates a paid renewal still has to set.
				( new Settlement() )->settle( $paid_order );
				$contract     = Contracts::get( $contract_id );
				$latest_cycle = Cycles::get_latest( $contract_id );
				if ( null === $contract ) {
					return null;
				}
			}

			if ( ! self::can_suspend( $contract->get_status() ) ) {
				throw new LifecycleNotAllowedException( 'Only an active subscription can be suspended.' );
			}

			return $this->suspend_now( $contract, $latest_cycle, $lock );
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * Complete a suspension that took effect: cancel the unpaid renewal it recorded, add the
	 * history entry, then cancel the order, whose callbacks see a suspended subscription. Each
	 * step can be repeated. A renewal paid, replaced or awaiting confirmation meanwhile is left alone.
	 *
	 * @param PendingOperation $operation The suspension's record.
	 * @param ContractLock     $lock      The held lock on the contract.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws RuntimeException If a write fails.
	 */
	public function finish( PendingOperation $operation, ContractLock $lock ): void {
		$contract_id     = $lock->get_contract_id();
		$latest_cycle    = null === $operation->get_cycle_id() ? null : Cycles::get_latest( $contract_id );
		$order           = null !== $latest_cycle && $latest_cycle->get_id() === $operation->get_cycle_id() ? Cycles::get_payable_order( $latest_cycle ) : null;
		$cycle_cancelled = false;
		if ( null !== $order ) {
			$cycle_cancelled = Cancellation::cancel_cycle( $latest_cycle, $lock );
		}

		History::add_or_throw(
			$contract_id,
			History::TYPE_SUSPENDED,
			$operation->get_actor(),
			[
				'payload'      => [ 'next_payment_gmt' => $operation->get_next_payment_gmt() ],
				'creation_key' => 'suspended-' . $operation->get_id(),
			]
		);

		if ( $cycle_cancelled ) {
			Cancellation::cancel_order( $order, $contract_id, ContractStatus::SUSPENDED );
		}
	}

	/**
	 * What to tell the merchant when a suspension that took effect could not be completed.
	 *
	 * @param PendingOperation $operation The suspension's record.
	 */
	public static function get_unfinished_message( PendingOperation $operation ): string {
		if ( null === $operation->get_order_id() ) {
			return __( 'The subscription is suspended, but the suspension could not be fully completed. Check the subscription.', 'woocommerce-subscriptions-lite' );
		}

		return sprintf(
			/* translators: %d: order number. */
			__( 'The subscription is suspended, but its unpaid renewal could not be fully cancelled. Cancel renewal order #%d if it is still unpaid.', 'woocommerce-subscriptions-lite' ),
			$operation->get_order_id()
		);
	}

	/**
	 * Suspend an active contract under the held lock. The contract update decides whether the
	 * suspension happened: when it fails nothing has changed and the failure is thrown.
	 *
	 * @param ContractView   $contract     The active contract.
	 * @param CycleView|null $latest_cycle Its newest cycle, if any.
	 * @param ContractLock   $lock         The held lock on the contract.
	 * @return ContractView|null The suspended contract; null when it no longer exists.
	 * @throws Throwable If the record or the contract could not be written.
	 */
	private function suspend_now( ContractView $contract, ?CycleView $latest_cycle, ContractLock $lock ): ?ContractView {
		$unpaid_order = null === $latest_cycle ? null : Cycles::get_payable_order( $latest_cycle );
		$operation    = PendingOperation::create(
			self::OPERATION,
			History::get_actor( $contract ),
			null === $unpaid_order ? null : $latest_cycle->get_id(),
			null === $unpaid_order ? null : $unpaid_order->get_id(),
			$contract->get_next_payment_gmt()
		);
		PendingOperations::add( $operation, $lock );

		try {
			$suspended_contract = Contracts::update(
				$contract->get_id(),
				[
					'extension_slug'   => Package::EXTENSION_SLUG,
					'status'           => ContractStatus::SUSPENDED,
					'next_payment_gmt' => null,
				],
				$lock
			);
		} catch ( Throwable $e ) {
			// Drops the record, because the suspension did not start.
			PendingOperations::finish( $lock );
			throw $e;
		}
		if ( null === $suspended_contract ) {
			return null;
		}

		PendingOperations::run( $operation, $lock );

		return $suspended_contract;
	}

	/**
	 * The newest cycle's order when it is paid but the payment is not fully recorded on the cycle
	 * or the contract.
	 *
	 * @param ContractView   $contract     The contract.
	 * @param CycleView|null $latest_cycle Its newest cycle, if any.
	 */
	private static function get_unrecorded_paid_order( ContractView $contract, ?CycleView $latest_cycle ): ?WC_Order {
		if ( null === $latest_cycle || null === $latest_cycle->get_order_id() || ! SubscriptionStatuses::can_renew( $contract->get_status() ) ) {
			return null;
		}

		$is_unbilled = in_array( $latest_cycle->get_status(), [ CycleStatus::PENDING, CycleStatus::PROCESSING, CycleStatus::FAILED ], true );
		if ( ! $is_unbilled && ! Cycles::needs_payment_recovery( $contract, $latest_cycle ) ) {
			return null;
		}

		$order = wc_get_order( $latest_cycle->get_order_id() );

		return $order instanceof WC_Order && $order->is_paid() ? $order : null;
	}
}
