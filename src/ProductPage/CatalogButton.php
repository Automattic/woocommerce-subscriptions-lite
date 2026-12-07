<?php
/**
 * CatalogButton - the shop and product grid button of a subscription-only product.
 *
 * The button of a simple product adds it to the cart without opening the product page,
 * where the plan is chosen. For a product sold only on a plan it opens that page instead.
 * A variable product's button already does.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Catalog button text, link and AJAX support.
 */
final class CatalogButton {

	/**
	 * Wire the button filters. Called once from the bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_filter( 'woocommerce_product_add_to_cart_text', [ $instance, 'get_text' ], 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_description', [ $instance, 'get_description' ], 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', [ $instance, 'get_url' ], 10, 2 );
		add_filter( 'woocommerce_product_has_options', [ $instance, 'has_options' ], 10, 2 );
		add_filter( 'woocommerce_product_supports', [ $instance, 'is_feature_supported' ], 10, 3 );
	}

	/**
	 * The button text.
	 *
	 * @param string     $text    Button text.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public function get_text( $text, $product ) {
		return self::needs_plan_selection( $product ) ? __( 'Select plan', 'woocommerce-subscriptions-lite' ) : $text;
	}

	/**
	 * The button's accessible label.
	 *
	 * @param string     $description Button description.
	 * @param WC_Product $product     Product.
	 * @return string
	 */
	public function get_description( $description, $product ) {
		if ( ! self::needs_plan_selection( $product ) ) {
			return $description;
		}

		/* translators: %s: product name */
		return sprintf( __( 'Select plan for &ldquo;%s&rdquo;', 'woocommerce-subscriptions-lite' ), $product->get_name() );
	}

	/**
	 * The button link.
	 *
	 * @param string     $url     Button URL.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public function get_url( $url, $product ) {
		return self::needs_plan_selection( $product ) ? $product->get_permalink() : $url;
	}

	/**
	 * Whether the product has options to choose on its page: block buttons and grouped products
	 * then link to it.
	 *
	 * @param bool       $has_options Whether the product has options.
	 * @param WC_Product $product     Product.
	 * @return bool
	 */
	public function has_options( $has_options, $product ) {
		return self::needs_plan_selection( $product ) ? true : $has_options;
	}

	/**
	 * Whether the product supports a feature: no AJAX add, so the button is a link.
	 *
	 * @param bool       $supported Whether the feature is supported.
	 * @param string     $feature   Feature name.
	 * @param WC_Product $product   Product.
	 * @return bool
	 */
	public function is_feature_supported( $supported, $feature, $product ) {
		return 'ajax_add_to_cart' === $feature && self::needs_plan_selection( $product ) ? false : $supported;
	}

	/**
	 * Whether the shopper must open the product page to choose a plan before adding the product.
	 * Not on that page itself, whose form uses the same product data.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function needs_plan_selection( WC_Product $product ): bool {
		return $product->is_type( 'simple' )
			&& $product->is_purchasable()
			&& $product->is_in_stock()
			&& ! is_single( $product->get_id() )
			&& ( new ProductPlanResolver() )->needs_plan( $product->get_id() );
	}
}
