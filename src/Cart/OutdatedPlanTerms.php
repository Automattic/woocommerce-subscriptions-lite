<?php
/**
 * OutdatedPlanTerms - moves cart items to the current terms after their plan changed.
 *
 * Opening the cart or checkout page, or raising a quantity, updates the cart item, and the
 * shopper is told where the page can show a notice. Nothing is refused here: placing an order on
 * outdated terms is refused by `Checkout\PlanTermsCheck`.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use RuntimeException;
use WC_Cart;

defined( 'ABSPATH' ) || exit;

/**
 * Updates cart items on outdated terms.
 */
final class OutdatedPlanTerms {

	/**
	 * Notice data that marks the notices added here.
	 */
	private const NOTICE_DATA = [ 'wcsl-plan-terms' => 'changed' ];

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_after_cart_item_quantity_update', [ $instance, 'update_cart_item_on_quantity_increase' ], 10, 4 );
		// After WooCommerce's own redirects away from the cart and checkout pages.
		add_action( 'template_redirect', [ $instance, 'update_cart_on_page_load' ], 20 );
		add_action( 'wp_footer', [ $instance, 'remove_unprinted_notices' ] );
	}

	/**
	 * Move a cart item to the current terms when its quantity goes up. An add of a product
	 * already in the cart raises the quantity, and through the Store API that is all it does.
	 * The cart block cannot show a notice after a Store API request, so none is added there.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 * @param mixed $quantity      New quantity.
	 * @param mixed $old_quantity  Quantity before.
	 * @param mixed $cart          Cart.
	 */
	public function update_cart_item_on_quantity_increase( $cart_item_key, $quantity = 0, $old_quantity = 0, $cart = null ): void {
		if ( ! is_string( $cart_item_key ) || ! $cart instanceof WC_Cart || $quantity <= $old_quantity ) {
			return;
		}

		$is_updated = self::update_cart_item( $cart, $cart_item_key );
		if ( $is_updated && ! WC()->is_store_api_request() ) {
			self::add_notice( $cart, $cart_item_key );
		}
	}

	/**
	 * Move every cart item to the current terms when the shopper opens the cart or checkout page.
	 * The order payment page is not included: it charges the terms saved on the order.
	 */
	public function update_cart_on_page_load(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! ( is_cart() || is_checkout() ) || is_wc_endpoint_url() ) {
			return;
		}

		$is_cart_updated = false;
		foreach ( array_keys( $cart->get_cart() ) as $cart_item_key ) {
			$is_updated = self::update_cart_item( $cart, (string) $cart_item_key );
			if ( $is_updated ) {
				self::add_notice( $cart, (string) $cart_item_key );
				$is_cart_updated = true;
			}
		}
		if ( $is_cart_updated ) {
			$cart->calculate_totals();
		}
	}

	/**
	 * Drop the notices that the cart or checkout page did not print, so they do not appear later
	 * on an unrelated page. The page itself already shows the new terms.
	 */
	public function remove_unprinted_notices(): void {
		if ( ! WC()->session || ! ( is_cart() || is_checkout() ) ) {
			return;
		}

		$notices = wc_get_notices();
		if ( empty( $notices['notice'] ) ) {
			return;
		}

		$notices['notice'] = array_values(
			array_filter(
				$notices['notice'],
				static function ( $notice ): bool {
					return self::NOTICE_DATA !== ( $notice['data'] ?? [] );
				}
			)
		);
		wc_set_notices( array_filter( $notices ) );
	}

	/**
	 * Move one cart item to the current terms. A plan that cannot be read leaves the cart item as
	 * it is; placing the order reads it again.
	 *
	 * @param WC_Cart $cart          Cart.
	 * @param string  $cart_item_key Cart item key.
	 * @return bool Whether the terms changed.
	 */
	private static function update_cart_item( WC_Cart $cart, string $cart_item_key ): bool {
		try {
			return CartItemPlan::update_terms( $cart, $cart_item_key );
		} catch ( RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Tell the shopper that the terms of a cart item changed.
	 *
	 * @param WC_Cart $cart          Cart.
	 * @param string  $cart_item_key Cart item key.
	 */
	private static function add_notice( WC_Cart $cart, string $cart_item_key ): void {
		/* translators: %s: product name */
		$message = __( 'The subscription terms for "%s" have changed. Your cart now shows the new terms.', 'woocommerce-subscriptions-lite' );
		wc_add_notice( sprintf( $message, CartMessages::get_product_name( $cart->cart_contents[ $cart_item_key ]['data'] ) ), 'notice', self::NOTICE_DATA );
	}
}
