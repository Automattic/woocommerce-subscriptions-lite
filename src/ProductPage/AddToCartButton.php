<?php
/**
 * AddToCartButton - the add-to-cart button text, label, link and AJAX support of a product sold
 * only on plans, in lists and in its form.
 *
 * The button of a simple product adds it to the cart without the form, where the plan is
 * chosen. For a product sold only on a plan it leads to the form instead: from the shop it opens
 * the product page, and on that page it scrolls to the top. A variable product's button already
 * opens the page.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Add-to-cart button text, label, link and AJAX support.
 */
final class AddToCartButton {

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
		add_filter( 'woocommerce_loop_add_to_cart_args', [ $instance, 'get_button_args' ], 10, 2 );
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
	 * The button link. On the product's own page `#top` scrolls up and the form keeps what the
	 * shopper chose; the page reloads only when its address has a query string.
	 *
	 * @param string     $url     Button URL.
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public function get_url( $url, $product ) {
		if ( ! self::needs_plan_selection( $product ) ) {
			return $url;
		}

		return $product->get_permalink() . ( is_single( $product->get_id() ) ? '#top' : '' );
	}

	/**
	 * Whether the product has options to choose on its page: block buttons and grouped products
	 * then link to it. Not on that page itself, where the block form would start disabled.
	 *
	 * @param bool       $has_options Whether the product has options.
	 * @param WC_Product $product     Product.
	 * @return bool
	 */
	public function has_options( $has_options, $product ) {
		return $has_options || ( self::needs_plan_selection( $product ) && ! is_single( $product->get_id() ) );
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
	 * The block button's arguments. The form's submit button adds the product on the chosen plan,
	 * so its accessible label says that instead of "Select plan".
	 *
	 * @param array<string, mixed> $args    Button arguments.
	 * @param WC_Product           $product Product.
	 * @return array<string, mixed>
	 */
	public function get_button_args( $args, $product ) {
		if ( 'submit' === ( $args['attributes']['type'] ?? '' ) && self::needs_plan_selection( $product ) ) {
			/* translators: 1: button text, such as "Add to cart", 2: product name */
			$label = __( '%1$s: &ldquo;%2$s&rdquo;', 'woocommerce-subscriptions-lite' );

			$args['attributes']['aria-label'] = sprintf( $label, $product->single_add_to_cart_text(), $product->get_name() );
		}

		return $args;
	}

	/**
	 * Whether the shopper must choose a plan in the product's form before adding the product.
	 * Takes the filters' untyped product, so anything other than a product is left alone.
	 *
	 * @param mixed $product Product.
	 */
	private static function needs_plan_selection( $product ): bool {
		return $product instanceof WC_Product
			&& $product->is_type( 'simple' )
			&& $product->is_purchasable()
			&& $product->is_in_stock()
			&& ( new ProductPlanResolver() )->needs_plan( $product->get_id() );
	}
}
