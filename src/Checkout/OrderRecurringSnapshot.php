<?php
/**
 * OrderRecurringSnapshot - saves what the cart's subscription renews for on the order.
 *
 * Runs for classic and block checkout, and again when checkout is retried, so the order always has
 * the amounts of its last attempt. {@see ContractCreationHandler} creates the subscription from
 * them once the order is paid.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use WC_Cart;
use WC_Order;
use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringCarts;
use Automattic\WooCommerce\SubscriptionsLite\Orders\OrderUtil;
use Automattic\WooCommerce\SubscriptionsLite\Orders\RecurringSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the recurring snapshot of an order.
 */
final class OrderRecurringSnapshot {

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_checkout_create_order', [ $instance, 'update_classic_checkout_order' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', [ $instance, 'update_store_api_order' ] );
	}

	/**
	 * Update the order classic checkout is about to save.
	 *
	 * The argument is untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $order The order.
	 */
	public function update_classic_checkout_order( $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->update_order( $order );
		}
	}

	/**
	 * Update and save the order of a Store API (block) checkout, which is already saved.
	 *
	 * The argument is untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $order The order.
	 */
	public function update_store_api_order( $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->update_order( $order );
			$order->save();
		}
	}

	/**
	 * Set the order's snapshot from the current cart, or remove one from an earlier attempt when
	 * the cart gives none. The order is not saved.
	 *
	 * @param WC_Order $order The order.
	 */
	private function update_order( WC_Order $order ): void {
		$cart            = WC()->cart;
		$recurring_carts = $cart instanceof WC_Cart && OrderUtil::has_item_with_plan( $order ) ? RecurringCarts::get_for( $cart ) : [];
		if ( [] === $recurring_carts ) {
			$order->delete_meta_data( RecurringSnapshot::ORDER_META_KEY );
			return;
		}

		$snapshot = RecurringSnapshot::from_recurring_cart( reset( $recurring_carts ), $order );
		if ( null === $snapshot ) {
			wc_get_logger()->warning(
				sprintf( 'OrderRecurringSnapshot: the plan lines of order %d do not match the cart, so its recurring amounts are not saved; the subscription will renew for the order\'s own lines and shipping.', $order->get_id() ),
				[ 'source' => Package::EXTENSION_SLUG ]
			);
			$order->delete_meta_data( RecurringSnapshot::ORDER_META_KEY );
			return;
		}

		$order->update_meta_data( RecurringSnapshot::ORDER_META_KEY, $snapshot->to_array() );
	}
}
