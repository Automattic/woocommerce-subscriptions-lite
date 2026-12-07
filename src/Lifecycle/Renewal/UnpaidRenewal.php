<?php
/**
 * UnpaidRenewal - the renewal a contract still waits to be paid for.
 *
 * A failed charge, a charge the gateway left pending and a manual renewal order all leave the contract on hold with no due
 * moment, which a customer hold also does; what tells them apart is the fact on the chain:
 * the newest cycle is unpaid (`failed`, or `pending` / `processing` with an order).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Throwable;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Unpaid renewal lookup and cancellation.
 */
final class UnpaidRenewal {

	/**
	 * Statuses of a renewal order the customer can still pay. An on-hold order is not one: its
	 * payment awaits confirmation.
	 */
	private const PAYABLE_ORDER_STATUSES = [ OrderStatus::PENDING, OrderStatus::FAILED ];

	/**
	 * The contract's newest cycle when it is unpaid, else null.
	 *
	 * @param ContractView $contract The contract.
	 */
	public static function find( ContractView $contract ): ?CycleView {
		$head = Contracts::get_cycles( $contract->get_id(), 1 )[0] ?? null;
		if ( null === $head ) {
			return null;
		}

		$status = $head->get_status();
		if ( CycleStatus::FAILED === $status ) {
			return $head;
		}

		if ( in_array( $status, [ CycleStatus::PENDING, CycleStatus::PROCESSING ], true ) && null !== $head->get_order_id() ) {
			return $head;
		}

		return null;
	}

	/**
	 * The contract's newest cycle when its order can still be paid, else null.
	 *
	 * @param ContractView $contract The contract.
	 */
	public static function find_payable( ContractView $contract ): ?CycleView {
		$head = Contracts::get_cycles( $contract->get_id(), 1 )[0] ?? null;
		if ( null === $head || CycleStatus::BILLED === $head->get_status() ) {
			return null;
		}

		$order = wc_get_order( (int) $head->get_order_id() );

		return $order instanceof WC_Order && $order->has_status( self::PAYABLE_ORDER_STATUSES ) ? $head : null;
	}

	/**
	 * Cancel a renewal found by {@see self::find_payable()}: the cycle, then its order. With the
	 * cycle cancelled first, settlement of the cancelled order writes nothing, and a payment that
	 * arrives later is flagged for a refund. A failure to cancel the order is logged, not thrown.
	 *
	 * @param CycleView    $renewal The renewal's cycle.
	 * @param ContractLock $lock    The held lock on its contract.
	 * @throws ContractLockedException If the lock was lost.
	 */
	public static function cancel( CycleView $renewal, ContractLock $lock ): void {
		$contract_id = $lock->get_contract_id();
		$order_id    = (int) $renewal->get_order_id();

		$cancelled = Contracts::transition_cycle(
			$renewal->get_id(),
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'from_status'    => $renewal->get_status(),
				'to_status'      => CycleStatus::CANCELLED,
			],
			$lock
		);
		if ( ! $cancelled ) {
			self::log_failure( sprintf( 'UnpaidRenewal: cycle %d of contract %d changed while it was being cancelled; its order %d is not cancelled.', $renewal->get_id(), $contract_id, $order_id ), $contract_id, $order_id );
			return;
		}

		try {
			$order = wc_get_order( $order_id );
			/* translators: %d: subscription number. */
			$order_cancelled = $order instanceof WC_Order && $order->update_status( OrderStatus::CANCELLED, sprintf( __( 'Order cancelled because subscription #%d was cancelled.', 'woocommerce-subscriptions-lite' ), $contract_id ) );
			if ( ! $order_cancelled ) {
				self::log_failure( sprintf( 'UnpaidRenewal: renewal order %d could not be cancelled with contract %d and may still be payable.', $order_id, $contract_id ), $contract_id, $order_id );
			}
		} catch ( Throwable $e ) {
			self::log_failure( sprintf( 'UnpaidRenewal: cancelling renewal order %d with contract %d was cut short: %s', $order_id, $contract_id, $e->getMessage() ), $contract_id, $order_id );
		}
	}

	/**
	 * Log a failure to cancel a renewal order, under the Lite source.
	 *
	 * @param string $message     Message.
	 * @param int    $contract_id Contract id.
	 * @param int    $order_id    Renewal order id.
	 */
	private static function log_failure( string $message, int $contract_id, int $order_id ): void {
		wc_get_logger()->error(
			$message,
			[
				'source'      => Package::EXTENSION_SLUG,
				'contract_id' => $contract_id,
				'order_id'    => $order_id,
			]
		);
	}
}
