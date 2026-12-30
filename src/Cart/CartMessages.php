<?php
/**
 * CartMessages - customer messages the cart and checkout share.
 *
 * Notices and Store API errors show the same text.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Builds customer messages about cart items.
 */
final class CartMessages {

	/**
	 * The product name for a customer message: without tags, so it is safe in a notice, and not
	 * escaped, because block checkout shows the message as text.
	 *
	 * @param WC_Product|null|false $product Product or variation.
	 */
	public static function get_product_name( $product ): string {
		return $product instanceof WC_Product ? wp_strip_all_tags( $product->get_name() ) : '';
	}

	/**
	 * The error for a checkout refused because a line's plan could not be read.
	 */
	public static function get_checkout_failed_message(): string {
		return __( 'There was an internal error while loading your cart. Please try again later.', 'woocommerce-subscriptions-lite' );
	}
}
