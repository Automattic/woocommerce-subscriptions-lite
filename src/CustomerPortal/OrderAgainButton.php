<?php
/**
 * OrderAgainButton - no "Order again" on subscription orders.
 *
 * Ordering a subscription order again would start a second subscription next to the first, and
 * a renewal follows the terms of its subscription, not what the product offers today.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\CustomerPortal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\PaymentRequirement;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Removes WooCommerce's "Order again" button from subscription orders.
 */
final class OrderAgainButton {

	/**
	 * Wire the hook, ahead of the button's own priority 10. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_details_after_order_table', [ new self(), 'remove_for_subscription_order' ], 5 );
	}

	/**
	 * Remove the button when the order shown is a Lite renewal order or has an item on a plan, also
	 * next to one-time items. A request shows one order.
	 *
	 * @param WC_Order $order The order shown.
	 */
	public function remove_for_subscription_order( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// Renewal order lines carry no plan.
		if ( RenewalOrderBuilder::CREATED_VIA === $order->get_created_via() || PaymentRequirement::order_has_item_with_plan( $order ) ) {
			remove_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
		}
	}
}
