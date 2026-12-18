<?php
/**
 * AddToCartButton - the add-to-cart button text, label, link and AJAX support of a product sold
 * only on plans, in lists and in its form.
 *
 * The button of a simple product adds it to the cart without the form, where the plan is
 * chosen. A simple product sold only on one plan is added from a list on that plan ("Sign up");
 * one sold only on several plans, or on none left, leads to the form instead: from the shop it
 * opens the product page, and on that page it scrolls to the top. A variable product's button
 * already opens the page.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use RuntimeException;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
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
		add_filter( 'woocommerce_product_single_add_to_cart_text', [ $instance, 'get_single_text' ], 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_description', [ $instance, 'get_description' ], 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', [ $instance, 'get_url' ], 10, 2 );
		add_filter( 'woocommerce_product_has_options', [ $instance, 'has_options' ], 10, 2 );
		add_filter( 'woocommerce_product_supports', [ $instance, 'is_feature_supported' ], 10, 3 );
		add_filter( 'woocommerce_loop_add_to_cart_args', [ $instance, 'get_button_args' ], 10, 2 );
	}

	/**
	 * The button text: "Select plan" when the shopper must choose a plan in the form, "Sign up"
	 * when the product is added on its default plan.
	 *
	 * @param mixed $text    Button text.
	 * @param mixed $product Product.
	 * @return mixed
	 */
	public function get_text( $text, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $text;
		}
		if ( self::needs_plan_selection( $product ) ) {
			return __( 'Select plan', 'woocommerce-subscriptions-lite' );
		}

		return self::can_add_on_default_plan( $product ) ? self::get_sign_up_text() : $text;
	}

	/**
	 * The product form's button text: "Sign up" for every product sold only on plans, simple or
	 * variable, that has a plan, whatever their number. One with no plan left keeps WooCommerce's
	 * text, since its add is refused; so does one whose plans cannot be read (logged).
	 *
	 * @param mixed $text    Button text.
	 * @param mixed $product Product.
	 * @return mixed
	 */
	public function get_single_text( $text, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $text;
		}

		$resolver = new ProductPlanResolver();
		if ( ! $resolver->needs_plan( $product->get_id() ) ) {
			return $text;
		}
		try {
			$plans = $resolver->get_plans_for_product( $product->get_id() );
		} catch ( RuntimeException $e ) {
			$key = $resolver->get_cache_key( $product->get_id() );
			PlanReadFailureLog::log( $key, sprintf( 'AddToCartButton: failed to read the plans for %s', $key ), $e );
			return $text;
		}

		return [] === $plans ? $text : self::get_sign_up_text();
	}

	/**
	 * The button's accessible label.
	 *
	 * @param mixed $description Button description.
	 * @param mixed $product     Product.
	 * @return mixed
	 */
	public function get_description( $description, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $description;
		}
		if ( self::needs_plan_selection( $product ) ) {
			/* translators: %s: product name */
			return sprintf( __( 'Select plan for &ldquo;%s&rdquo;', 'woocommerce-subscriptions-lite' ), $product->get_name() );
		}

		return self::can_add_on_default_plan( $product ) ? self::get_add_label( self::get_sign_up_text(), $product ) : $description;
	}

	/**
	 * The button link. On the product's own page `#top` scrolls up and the form keeps what the
	 * shopper chose; the page reloads only when its address has a query string.
	 *
	 * @param mixed $url     Button URL.
	 * @param mixed $product Product.
	 * @return mixed
	 */
	public function get_url( $url, $product ) {
		if ( ! $product instanceof WC_Product || ! self::needs_plan_selection( $product ) ) {
			return $url;
		}

		return $product->get_permalink() . ( is_single( $product->get_id() ) ? '#top' : '' );
	}

	/**
	 * Whether the product has options to choose on its page: block buttons and grouped products
	 * then link to it. Not on that page itself, where the block form would start disabled.
	 *
	 * @param mixed $has_options Whether the product has options.
	 * @param mixed $product     Product.
	 * @return mixed
	 */
	public function has_options( $has_options, $product ) {
		if ( $has_options || ! $product instanceof WC_Product ) {
			return $has_options;
		}

		return self::needs_plan_selection( $product ) && ! is_single( $product->get_id() );
	}

	/**
	 * Whether the product supports a feature: no AJAX add, so the button is a link.
	 *
	 * @param mixed $supported Whether the feature is supported.
	 * @param mixed $feature   Feature name.
	 * @param mixed $product   Product.
	 * @return mixed
	 */
	public function is_feature_supported( $supported, $feature, $product ) {
		if ( 'ajax_add_to_cart' !== $feature || ! $product instanceof WC_Product ) {
			return $supported;
		}

		return self::needs_plan_selection( $product ) ? false : $supported;
	}

	/**
	 * The block button's arguments. The form's submit button adds the product on the chosen plan,
	 * so its accessible label says that instead of "Select plan".
	 *
	 * @param mixed $args    Button arguments.
	 * @param mixed $product Product.
	 * @return mixed
	 */
	public function get_button_args( $args, $product ) {
		if ( ! is_array( $args ) || ! $product instanceof WC_Product ) {
			return $args;
		}
		if ( 'submit' === ( $args['attributes']['type'] ?? '' ) && self::needs_plan_selection( $product ) ) {
			$args['attributes']['aria-label'] = self::get_add_label( $product->single_add_to_cart_text(), $product );
		}

		return $args;
	}

	/**
	 * Whether the shopper must choose a plan in the product's form before adding the product:
	 * a simple product for sale, sold only on plans, that has no default plan to be added on.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function needs_plan_selection( WC_Product $product ): bool {
		return $product->is_type( 'simple' )
			&& $product->is_purchasable()
			&& $product->is_in_stock()
			&& ( new ProductPlanResolver() )->needs_plan( $product->get_id() )
			&& ! self::can_add_on_default_plan( $product );
	}

	/**
	 * Whether the button adds the product on its default plan ({@see ProductPlanResolver::get_default_plan()}),
	 * as the cart does for a plan-less add. Not for the items a container renders, which Lite does
	 * not sell on plans. A failed plans read is logged and counts as no default plan.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function can_add_on_default_plan( WC_Product $product ): bool {
		if ( ! $product->is_purchasable() || ! $product->is_in_stock() || ContainerProducts::is_rendering_items() ) {
			return false;
		}

		$resolver = new ProductPlanResolver();
		try {
			$plan = $resolver->get_default_plan( $product->get_id() );
		} catch ( RuntimeException $e ) {
			$key = $resolver->get_cache_key( $product->get_id() );
			PlanReadFailureLog::log( $key, sprintf( 'AddToCartButton: failed to read the plans for %s', $key ), $e );
			return false;
		}

		return null !== $plan;
	}

	/**
	 * The text of a button that adds a product sold only on plans.
	 */
	private static function get_sign_up_text(): string {
		return __( 'Sign up', 'woocommerce-subscriptions-lite' );
	}

	/**
	 * The accessible label of a button that adds the product: its text and the product name.
	 *
	 * @param string     $text    Button text.
	 * @param WC_Product $product Product.
	 */
	private static function get_add_label( string $text, WC_Product $product ): string {
		/* translators: 1: button text, such as "Add to cart", 2: product name */
		$label = __( '%1$s: &ldquo;%2$s&rdquo;', 'woocommerce-subscriptions-lite' );

		return sprintf( $label, $text, $product->get_name() );
	}
}
