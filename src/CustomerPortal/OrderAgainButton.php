<?php
/**
 * OrderAgainButton - no "Order again" on renewal orders.
 *
 * A renewal follows the terms of its subscription, not what the product and its plan offer
 * today, so buying it again as a new order makes no sense.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\CustomerPortal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Removes WooCommerce's "Order again" button from renewal orders.
 */
final class OrderAgainButton {

	/**
	 * Wire the hook, ahead of the button's own priority 10. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_details_after_order_table', [ new self(), 'remove_for_renewal_order' ], 5 );
	}

	/**
	 * Remove the button when the order shown is a Lite renewal order. A request shows one order.
	 *
	 * @param WC_Order $order The order shown.
	 */
	public function remove_for_renewal_order( $order ): void {
		if ( $order instanceof WC_Order && RenewalOrderBuilder::CREATED_VIA === $order->get_created_via() ) {
			remove_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' );
		}
	}
}
