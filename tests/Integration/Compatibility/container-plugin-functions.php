<?php
/**
 * Stand-ins for the container plugins' functions that find a child's container in the cart. They
 * need the same cart item data as the real ones.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The plugins' own names.

/**
 * Product Bundles.
 *
 * @param array<string, mixed> $cart_item Cart item row.
 */
function wc_pb_is_bundled_cart_item( $cart_item ): bool {
	return ! empty( $cart_item['bundled_item_id'] ) && ! empty( $cart_item['stamp'] )
		&& isset( $cart_item['bundled_by'], WC()->cart->cart_contents[ $cart_item['bundled_by'] ] );
}

/**
 * Composite Products.
 *
 * @param array<string, mixed> $cart_item Cart item row.
 */
function wc_cp_is_composited_cart_item( $cart_item ): bool {
	return ! empty( $cart_item['composite_item'] ) && ! empty( $cart_item['composite_data'] )
		&& isset( $cart_item['composite_parent'], WC()->cart->cart_contents[ $cart_item['composite_parent'] ] );
}

/**
 * Mix and Match Products.
 *
 * @param array<string, mixed> $cart_item Cart item row.
 */
function wc_mnm_is_child_cart_item( $cart_item ): bool {
	return isset( $cart_item['mnm_container'], WC()->cart->cart_contents[ $cart_item['mnm_container'] ] );
}
