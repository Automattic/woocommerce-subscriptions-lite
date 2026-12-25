<?php
/**
 * CartItemValidation - refuses checkout for a cart item that has no valid plan.
 *
 * WooCommerce runs these checks on the cart and checkout pages and before an order is placed.
 * They do not compare the saved terms with the plan: {@see OutdatedPlanTerms} and
 * `Checkout\PlanTermsCheck` do.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use RuntimeException;
use WC_Cart;
use WP_Error;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the plan of each cart item.
 */
final class CartItemValidation {

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_check_cart_items', [ $instance, 'check_cart_items' ] );
		add_action( 'woocommerce_store_api_validate_cart_item', [ $instance, 'validate_cart_item' ], 10, 2 );
	}

	/**
	 * Refuse classic checkout for a line with an error.
	 */
	public function check_cart_items(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $cart_item ) {
			$error = $this->get_cart_item_error( $cart_item );
			if ( null !== $error && ! wc_has_notice( $error->get_error_message(), 'error' ) ) {
				wc_add_notice( $error->get_error_message(), 'error' );
			}
		}
	}

	/**
	 * Refuse Store API (block) checkout for a line with an error.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $product   Product of the cart item (unused).
	 * @param mixed $cart_item Cart item row.
	 * @throws RouteException When the line cannot be checked out.
	 */
	public function validate_cart_item( $product, $cart_item ): void {
		if ( ! is_array( $cart_item ) ) {
			return;
		}
		$error = $this->get_cart_item_error( $cart_item );
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Block checkout shows the message as text.
			throw new RouteException( esc_html( (string) $error->get_error_code() ), $error->get_error_message(), 409 );
		}
	}

	/**
	 * Why a line cannot be checked out: its plan cannot be read or is no longer available, it has
	 * no saved terms, or its product is subscription-only and it has no plan. Null when it can.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	private function get_cart_item_error( array $cart_item ): ?WP_Error {
		try {
			$current_terms = CartItemPlan::get_current_terms( $cart_item );
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_read_failed', CartMessages::get_checkout_failed_message() );
		}
		if ( null !== $current_terms ) {
			return null !== PlanSnapshot::from_cart_item( $cart_item )
				? null
				: new WP_Error( 'woocommerce_subscriptions_lite_plan_read_failed', CartMessages::get_checkout_failed_message() );
		}
		$product = $cart_item['data'];
		if ( CartItemPlan::get_plan_id( $cart_item ) > 0 ) {
			/* translators: %s: product name */
			$message = __( 'The subscription plan you selected for "%s" is no longer available. Please update your cart to continue.', 'woocommerce-subscriptions-lite' );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_unavailable', sprintf( $message, CartMessages::get_product_name( $product ) ) );
		}
		// A container decides how its children are sold, so they need no plan.
		if ( ( new ProductPlanResolver() )->needs_plan( $product->get_id() ) && ! ContainerProducts::is_child_cart_item( $cart_item ) ) {
			/* translators: %s: product name */
			$message = __( '"%s" can only be purchased on a subscription plan. Please update your cart to continue.', 'woocommerce-subscriptions-lite' );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_required', sprintf( $message, CartMessages::get_product_name( $product ) ) );
		}

		return null;
	}
}
