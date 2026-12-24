<?php
/**
 * OutdatedPlanTerms - what happens to a cart item when its plan's terms changed.
 *
 * Loading the cart or checkout page, or adding more of the product, moves the cart item to the
 * current terms and tells the shopper. Placing an order on terms that are no longer current is
 * refused, so the shopper never pays on terms the checkout did not show.
 *
 * Tabs share one cart, so a page load in one tab updates the cart under a checkout open in
 * another. The checkout page therefore sends a hash of the terms it showed for each cart item.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use RuntimeException;
use WC_Cart;
use WP_Error;
use WP_REST_Request;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\PaymentRequirement;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Updates cart items on outdated terms and refuses orders on them.
 */
final class OutdatedPlanTerms {

	/**
	 * Classic checkout field with the hash of the terms shown for each cart item, by cart item key.
	 */
	public const HASHES_FIELD = '_wcsl_plan_terms_hashes';

	/**
	 * Notice data that marks the terms notice, printed as a `data-` attribute.
	 */
	private const NOTICE_MARKER = 'wcsl-plan-terms-changed';

	/**
	 * Saves the current terms on a cart item.
	 *
	 * @var CartItemPlanTerms
	 */
	private $cart_item_terms;

	/**
	 * Build over the plan resolver.
	 */
	public function __construct() {
		$this->cart_item_terms = new CartItemPlanTerms( new ProductPlanResolver() );
	}

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_after_cart_item_quantity_update', [ $instance, 'update_cart_item_on_quantity_increase' ], 10, 4 );
		// After WooCommerce's own redirects away from the cart and checkout pages.
		add_action( 'template_redirect', [ $instance, 'update_cart_on_page_load' ], 20 );
		add_filter( 'render_block_woocommerce/cart', [ $instance, 'prepend_unprinted_notices' ] );
		add_filter( 'render_block_woocommerce/checkout', [ $instance, 'prepend_unprinted_notices' ] );
		add_action( 'woocommerce_review_order_before_submit', [ $instance, 'render_hash_fields' ] );
		add_action( 'woocommerce_after_checkout_validation', [ $instance, 'validate_classic_checkout' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $instance, 'validate_store_api_checkout' ], 10, 2 );
	}

	/**
	 * Move a cart item to the current terms when its quantity goes up. An add of a product
	 * already in the cart raises the quantity, and through the Store API that is all it does.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 * @param mixed $quantity      New quantity.
	 * @param mixed $old_quantity  Quantity before.
	 * @param mixed $cart          Cart.
	 */
	public function update_cart_item_on_quantity_increase( $cart_item_key, $quantity = 0, $old_quantity = 0, $cart = null ): void {
		if ( is_string( $cart_item_key ) && $cart instanceof WC_Cart && $quantity > $old_quantity ) {
			$this->update_cart_item( $cart, $cart_item_key );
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

		$updated = false;
		foreach ( array_keys( $cart->get_cart() ) as $cart_item_key ) {
			$updated = $this->update_cart_item( $cart, (string) $cart_item_key ) || $updated;
		}
		if ( $updated ) {
			$cart->calculate_totals();
		}
	}

	/**
	 * Print the store notices above the cart or checkout block while a terms notice waits there.
	 * The Store Notices block prints them first where the template has one.
	 *
	 * @param mixed $content Block HTML.
	 * @return mixed
	 */
	public function prepend_unprinted_notices( $content ) {
		if ( ! is_string( $content ) || ! function_exists( 'wc_get_notices' ) ) {
			return $content;
		}
		foreach ( wc_get_notices( 'notice' ) as $notice ) {
			if ( isset( $notice['data'][ self::NOTICE_MARKER ] ) ) {
				ob_start();
				woocommerce_output_all_notices();
				return ob_get_clean() . $content;
			}
		}

		return $content;
	}

	/**
	 * Print the hash of the terms shown for each cart item. The fields are in the part of the
	 * classic checkout that is refreshed with the order review.
	 */
	public function render_hash_fields(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			$terms = PlanSnapshot::from_cart_item( $cart_item );
			if ( null !== $terms ) {
				printf(
					'<input type="hidden" name="%1$s[%2$s]" value="%3$s" />',
					esc_attr( self::HASHES_FIELD ),
					esc_attr( (string) $cart_item_key ),
					esc_attr( $terms->get_terms_hash() )
				);
			}
		}
	}

	/**
	 * Refuse a classic checkout on outdated terms, and have the page reload its order review.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $data   Posted checkout data.
	 * @param mixed $errors Checkout errors.
	 */
	public function validate_classic_checkout( $data, $errors ): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! $errors instanceof WP_Error || ! empty( $data['woocommerce_checkout_update_totals'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verified the checkout nonce; wc_clean() sanitizes.
		$shown_hashes = isset( $_POST[ self::HASHES_FIELD ] ) ? wc_clean( wp_unslash( $_POST[ self::HASHES_FIELD ] ) ) : [];
		$refusal      = $this->update_cart_for_order( $cart, $shown_hashes );
		if ( $refusal->has_errors() ) {
			$errors->merge_from( $refusal );
			WC()->session->set( 'refresh_totals', true );
		}
	}

	/**
	 * Refuse a Store API (block) checkout on outdated terms, before an order exists. The response
	 * carries the updated cart. Paying an existing order runs the same hook and is not checked.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $customer Customer (unused).
	 * @param mixed $request  The request.
	 * @throws InvalidCartException When the terms are outdated.
	 */
	public function validate_store_api_checkout( $customer, $request = null ): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! $request instanceof WP_REST_Request || PaymentRequirement::is_store_api_order_route( $request->get_route() ) ) {
			return;
		}

		$refusal = $this->update_cart_for_order( $cart, $request['extensions'][ Package::EXTENSION_SLUG ]['plan_terms_hashes'] ?? [] );
		if ( $refusal->has_errors() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Errors, not output.
			throw new InvalidCartException( 'woocommerce_subscriptions_lite_plan_terms_changed', $refusal );
		}
	}

	/**
	 * Check the terms an order is about to be placed on: the ones on each cart item and the ones
	 * the page showed must be the plan's current terms. Outdated cart items are updated, so the
	 * next attempt can go through.
	 *
	 * @param WC_Cart $cart         Cart.
	 * @param mixed   $shown_hashes Hash the page sent for each cart item, by cart item key. A cart
	 *                              item without one is checked on its own terms only.
	 * @return WP_Error One error for each refused cart item; none when the order can be placed.
	 */
	private function update_cart_for_order( WC_Cart $cart, $shown_hashes ): WP_Error {
		$shown_hashes = is_array( $shown_hashes ) ? $shown_hashes : [];
		$errors       = new WP_Error();
		foreach ( array_keys( $cart->get_cart() ) as $cart_item_key ) {
			try {
				$is_outdated = $this->cart_item_terms->replace_outdated_terms( $cart, (string) $cart_item_key );
			} catch ( RuntimeException $e ) {
				self::log_read_failure( (string) $cart_item_key, $e );
				$errors->add( 'woocommerce_subscriptions_lite_plan_read_failed', CartPlanHooks::get_checkout_failed_message() );
				continue;
			}

			$cart_item = $cart->cart_contents[ $cart_item_key ];
			$terms     = PlanSnapshot::from_cart_item( $cart_item );
			if ( null !== $terms && isset( $shown_hashes[ $cart_item_key ] ) && $shown_hashes[ $cart_item_key ] !== $terms->get_terms_hash() ) {
				$is_outdated = true;
			}
			if ( $is_outdated ) {
				/* translators: %s: product name */
				$message = __( 'The subscription terms for "%s" have changed. Please review the new terms and place your order again.', 'woocommerce-subscriptions-lite' );
				$errors->add( 'woocommerce_subscriptions_lite_plan_terms_changed', sprintf( $message, CartPlanHooks::get_message_product_name( $cart_item['data'] ) ) );
			}
		}
		if ( $errors->has_errors() ) {
			$cart->calculate_totals();
		}

		return $errors;
	}

	/**
	 * Move one cart item to the current terms and tell the shopper. A plan that cannot be read
	 * leaves the cart item as it is; placing the order reads it again.
	 *
	 * @param WC_Cart $cart          Cart.
	 * @param string  $cart_item_key Cart item key.
	 * @return bool Whether the terms changed.
	 */
	private function update_cart_item( WC_Cart $cart, string $cart_item_key ): bool {
		try {
			$is_updated = $this->cart_item_terms->replace_outdated_terms( $cart, $cart_item_key );
		} catch ( RuntimeException $e ) {
			self::log_read_failure( $cart_item_key, $e );
			return false;
		}
		if ( $is_updated ) {
			/* translators: %s: product name */
			$message = __( 'The subscription terms for "%s" have changed. Your cart now shows the new terms.', 'woocommerce-subscriptions-lite' );
			$product = $cart->cart_contents[ $cart_item_key ]['data'];
			wc_add_notice( sprintf( $message, CartPlanHooks::get_message_product_name( $product ) ), 'notice', [ self::NOTICE_MARKER => 'yes' ] );
		}

		return $is_updated;
	}

	/**
	 * Log a failed plan read, once per cart item per request.
	 *
	 * @param string           $cart_item_key Cart item key.
	 * @param RuntimeException $error         The read failure.
	 */
	private static function log_read_failure( string $cart_item_key, RuntimeException $error ): void {
		PlanReadFailureLog::log( $cart_item_key, sprintf( 'OutdatedPlanTerms: failed to read the plan of cart item %s', $cart_item_key ), $error );
	}
}
