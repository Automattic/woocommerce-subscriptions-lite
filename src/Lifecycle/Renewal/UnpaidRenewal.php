<?php
/**
 * UnpaidRenewal - the renewal a contract still waits to be paid for.
 *
 * A failed charge, a charge the gateway left pending and a manual renewal order all leave the contract on hold with no due
 * moment, which a customer hold also does; what tells them apart is the fact on the chain:
 * the newest cycle is unpaid (`failed`, or `pending` / `processing` with an order).
 *
 * Cancelling the subscription cancels that renewal too ({@see self::cancel()}).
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
	 * The order of the newest cycle when the customer can still pay it, else null.
	 *
	 * @param CycleView|null $head The contract's newest cycle.
	 */
	private static function get_payable_order( ?CycleView $head ): ?WC_Order {
		if ( null === $head || null === $head->get_order_id() || CycleStatus::BILLED === $head->get_status() ) {
			return null;
		}

		$order = wc_get_order( $head->get_order_id() );

		return $order instanceof WC_Order && $order->has_status( self::PAYABLE_ORDER_STATUSES ) ? $order : null;
	}

	/**
	 * Whether the contract's newest renewal has an order the customer can still pay. False while
	 * its payment awaits confirmation.
	 *
	 * @param int $contract_id Contract id.
	 */
	public static function has_payable_order( int $contract_id ): bool {
		$head = Contracts::get_cycles( $contract_id, 1 )[0] ?? null;

		return null !== self::get_payable_order( $head );
	}

	/**
	 * Cancel the newest renewal of a subscription being cancelled, when its order can still be
	 * paid: the cycle, then the order. With the cycle cancelled first, settlement of the cancelled
	 * order writes nothing, and a payment that still arrives is flagged for a refund. A failure to
	 * cancel the order is logged and does not stop the subscription's cancellation.
	 *
	 * @param ContractLock $lock The held lock on the contract.
	 * @throws ContractLockedException If the lock was lost.
	 */
	public static function cancel( ContractLock $lock ): void {
		$contract_id = $lock->get_contract_id();
		$head        = Contracts::get_cycles( $contract_id, 1 )[0] ?? null;
		$order       = self::get_payable_order( $head );
		if ( null === $head || null === $order ) {
			return;
		}

		// Already cancelled when an earlier run was cut short before the order.
		if ( CycleStatus::CANCELLED !== $head->get_status() ) {
			$cancelled = Contracts::transition_cycle(
				$head->get_id(),
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'from_status'    => $head->get_status(),
					'to_status'      => CycleStatus::CANCELLED,
				],
				$lock
			);
			if ( ! $cancelled ) {
				self::log_failure( sprintf( 'UnpaidRenewal: cycle %d of contract %d changed while it was being cancelled; its order %d is not cancelled.', $head->get_id(), $contract_id, $order->get_id() ), $contract_id, $order->get_id() );
				return;
			}
		}

		/* translators: %d: subscription number. */
		$order_cancelled = $order->update_status( OrderStatus::CANCELLED, sprintf( __( 'Order cancelled because subscription #%d was cancelled.', 'woocommerce-subscriptions-lite' ), $contract_id ) );
		if ( ! $order_cancelled ) {
			self::log_failure( sprintf( 'UnpaidRenewal: renewal order %d could not be cancelled with contract %d and may still be payable.', $order->get_id(), $contract_id ), $contract_id, $order->get_id() );
		}
	}

	/**
	 * Log a renewal order left uncancelled, under the Lite source.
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
