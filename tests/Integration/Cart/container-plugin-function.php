<?php
/**
 * Stand-in for the Product Bundles function that finds a child's container in the cart.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'wc_pb_is_bundled_cart_item' ) ) {
	/**
	 * Whether the line names a container that is in the cart.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	function wc_pb_is_bundled_cart_item( $cart_item ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The plugin's own name.
		return isset( $cart_item['bundled_by'], WC()->cart->cart_contents[ $cart_item['bundled_by'] ] );
	}
}
