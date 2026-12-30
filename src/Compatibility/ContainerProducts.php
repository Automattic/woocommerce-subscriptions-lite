<?php
/**
 * ContainerProducts - WooCommerce grouped products, Product Bundles, Composite Products and Mix
 * and Match: products that show and sell other products as their items.
 *
 * Lite does not support plans inside them. In the cart, the bundle, composite and Mix and Match
 * plugins add a container with its children as separate lines; how a child belongs to its
 * container is theirs to know, so Lite asks their own functions. On the storefront, each one
 * brackets the render of its items with its own hooks, and Lite counts the open renders.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Compatibility
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the children of a container from ordinary cart lines, and whether a container's items
 * are being rendered.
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
	 * The block that renders a grouped product's items in block themes.
	 */
	private const GROUPED_PRODUCT_SELECTOR_BLOCK = 'woocommerce/add-to-cart-with-options-grouped-product-selector';

	/**
	 * How many container item renders are open. They nest: a bundle inside a composite.
	 *
	 * @var int
	 */
	private static $open_item_renders = 0;

	/**
	 * Count the open item renders. Called once from the bootstrap.
	 *
	 * Composite Products brackets every component option it prices, on the page and in the
	 * options and product it renders over AJAX, so its price filter actions are the bracket.
	 */
	public static function register(): void {
		add_action( 'woocommerce_grouped_product_list_before', [ self::class, 'open_item_render' ], 10, 0 );
		add_action( 'woocommerce_grouped_product_list_after', [ self::class, 'close_item_render' ], 10, 0 );
		add_filter( 'render_block_data', [ self::class, 'open_block_item_render' ], 10, 1 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options-grouped-product-selector', [ self::class, 'close_block_item_render' ], 10, 1 );
		add_action( 'woocommerce_before_bundled_items', [ self::class, 'open_item_render' ], 10, 0 );
		add_action( 'woocommerce_after_bundled_items', [ self::class, 'close_item_render' ], 10, 0 );
		add_action( 'woocommerce_composite_products_apply_product_filters', [ self::class, 'open_item_render' ], 10, 0 );
		add_action( 'woocommerce_composite_products_remove_product_filters', [ self::class, 'close_item_render' ], 10, 0 );
		add_action( 'wc_mnm_before_child_items', [ self::class, 'open_item_render' ], 10, 0 );
		add_action( 'wc_mnm_after_child_items', [ self::class, 'close_item_render' ], 10, 0 );
	}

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
	 * Whether a container's items are being rendered.
	 */
	public static function is_rendering_items(): bool {
		return self::$open_item_renders > 0;
	}

	/**
	 * Mark the start of a container's item render.
	 */
	public static function open_item_render(): void {
		++self::$open_item_renders;
	}

	/**
	 * Mark the end of a container's item render. A close without an open (the action fired by
	 * other code) never goes below zero.
	 */
	public static function close_item_render(): void {
		self::$open_item_renders = max( 0, self::$open_item_renders - 1 );
	}

	/**
	 * Open the item render when the grouped product selector block starts rendering. The
	 * argument is untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $parsed_block The block about to render.
	 * @return mixed
	 */
	public static function open_block_item_render( $parsed_block ) {
		if ( is_array( $parsed_block ) && self::GROUPED_PRODUCT_SELECTOR_BLOCK === ( $parsed_block['blockName'] ?? null ) ) {
			self::open_item_render();
		}

		return $parsed_block;
	}

	/**
	 * Close the item render once the grouped product selector block has rendered.
	 *
	 * @param mixed $block_content The rendered block.
	 * @return mixed
	 */
	public static function close_block_item_render( $block_content ) {
		self::close_item_render();

		return $block_content;
	}

	/**
	 * Close every item render, so each test starts a fresh request.
	 *
	 * @internal For tests only.
	 */
	public static function reset(): void {
		self::$open_item_renders = 0;
	}
}
