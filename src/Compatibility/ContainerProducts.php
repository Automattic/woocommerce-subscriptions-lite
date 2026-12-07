<?php
/**
 * ContainerProducts - cart lines of Product Bundles, Composite Products and Mix and Match.
 *
 * These plugins add a container to the cart with its children as separate lines. How a child
 * belongs to its container is theirs to know, so Lite asks their own functions.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Compatibility
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the children of a container from ordinary cart lines.
 */
final class ContainerProducts {

	/**
	 * Functions of the plugins that tell whether a cart line is a child of a container that is in
	 * the cart.
	 */
	private const CHILD_CART_ITEM_CONDITIONALS = [
		'wc_pb_is_bundled_cart_item',
		'wc_cp_is_composited_cart_item',
		'wc_mnm_is_child_cart_item',
	];

	/**
	 * Cart item data keys the plugins set on a child, on a normal add and while ordering again.
	 */
	private const CHILD_CART_ITEM_KEYS = [
		'bundled_by',
		'order_again_bundled_by',
		'is_order_again_bundled',
		'composite_parent',
		'order_again_composite_parent',
		'is_order_again_composited',
		'mnm_container',
		'order_again_mnm_container',
		'is_order_again_mnm_item',
	];

	/**
	 * Whether a cart line is a child of a container that is in the cart. False when the plugin
	 * that would own the container is not active.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	public static function is_child_cart_item( array $cart_item ): bool {
		foreach ( self::CHILD_CART_ITEM_CONDITIONALS as $conditional ) {
			if ( function_exists( $conditional ) && $conditional( $cart_item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the data of an item being added looks like a child's. It does not check the
	 * container, which may not be in the cart yet, and a checkout link can set the same keys:
	 * check the cart line with {@see self::is_child_cart_item()} before it is paid for.
	 *
	 * @param array<string, mixed> $cart_item_data Cart item data.
	 */
	public static function maybe_is_child_cart_item( array $cart_item_data ): bool {
		return [] !== array_intersect_key( $cart_item_data, array_flip( self::CHILD_CART_ITEM_KEYS ) );
	}
}
