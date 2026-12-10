<?php
/**
 * OrderAgainButton - no "Order again" on orders that cannot be placed again as they were.
 *
 * Ordering a subscription order again would start a second subscription next to the first, and
 * a renewal follows the terms of its subscription, not what the product offers today. A one-time
 * item whose product is sold only on a plan would be refused, leaving a bundle without it.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\CustomerPortal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use Automattic\WooCommerce\SubscriptionsLite\Orders\OrderUtil;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Removes WooCommerce's "Order again" button from orders that involve subscriptions.
 */
final class OrderAgainButton {

	/**
	 * Wire the hook, ahead of the button's own priority 10. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_details_after_order_table', [ new self(), 'maybe_remove_button' ], 5 );
	}

	/**
	 * Remove the button when the order shown is a Lite renewal order, has an item on a plan, or has
	 * a product now sold only on a plan, also next to other items. A request shows one order.
	 *
	 * @param WC_Order $order The order shown.
	 */
	public function maybe_remove_button( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// Renewal order lines carry no plan.
		if ( RenewalOrderBuilder::CREATED_VIA === $order->get_created_via()
			|| OrderUtil::has_item_with_plan( $order )
			|| OrderUtil::has_product_that_needs_plan( $order )
		) {
			remove_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
		}
	}
}
