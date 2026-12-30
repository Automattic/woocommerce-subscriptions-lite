<?php
/**
 * PlanTermsCheck - refuses an order when a plan's terms changed since checkout showed them.
 *
 * The terms saved on each cart item must be the plan's current terms. Tabs share one cart, so a
 * page load in one tab updates the cart under a checkout open in another. The checkout page
 * therefore also sends a hash of the terms it showed for each cart item, which must match too. A
 * client that sends no hash is checked on the cart item's terms only.
 *
 * A refusal updates the cart item, so the shopper can review the new terms and try again.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use RuntimeException;
use WC_Cart;
use WP_Error;
use WP_REST_Request;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartMessages;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the plan terms an order is about to be placed on.
 */
final class PlanTermsCheck {

	/**
	 * Classic checkout field with the hash of the terms shown for each cart item, by cart item key.
	 */
	public const HASHES_FIELD = '_wcsl_plan_terms_hashes';

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_review_order_before_submit', [ $instance, 'render_hash_fields' ] );
		add_action( 'woocommerce_after_checkout_validation', [ $instance, 'refuse_classic_checkout' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $instance, 'refuse_store_api_checkout' ], 10, 2 );

		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			woocommerce_store_api_register_endpoint_data(
				[
					'endpoint'        => CheckoutSchema::IDENTIFIER,
					'namespace'       => Package::EXTENSION_SLUG,
					'schema_callback' => [ $instance, 'get_checkout_schema' ],
					'schema_type'     => ARRAY_A,
				]
			);
		}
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
	 * Describe what the checkout request can carry under Lite's namespace: the `terms_hash` of each
	 * cart item the page showed, by cart item key, and what {@see AgreementCapture} reads. Optional,
	 * because not every client sends it. One schema per namespace and endpoint: a second
	 * registration would replace this one.
	 *
	 * @return array<string, mixed>
	 */
	public function get_checkout_schema(): array {
		return [
			'plan_terms_hashes' => [
				'description'          => __( 'Hash of the subscription terms shown for each cart line, by cart item key.', 'woocommerce-subscriptions-lite' ),
				'type'                 => [ 'object', 'null' ],
				'context'              => [],
				'additionalProperties' => [ 'type' => 'string' ],
			],
		] + AgreementCapture::get_checkout_schema();
	}

	/**
	 * Refuse a classic checkout on outdated terms, and have the page reload its order review.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $data   Posted checkout data.
	 * @param mixed $errors Checkout errors.
	 */
	public function refuse_classic_checkout( $data, $errors ): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! $errors instanceof WP_Error || ! empty( $data['woocommerce_checkout_update_totals'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verified the checkout nonce; wc_clean() sanitizes.
		$shown_hashes = isset( $_POST[ self::HASHES_FIELD ] ) ? wc_clean( wp_unslash( $_POST[ self::HASHES_FIELD ] ) ) : [];
		try {
			$cart_item_key = self::get_outdated_cart_item_key( $cart, $shown_hashes );
			if ( null === $cart_item_key ) {
				return;
			}
			CartItemPlan::update_terms( $cart, $cart_item_key );
		} catch ( RuntimeException $e ) {
			// The cart check, which runs first, has usually refused the order with the same message.
			$message = CartMessages::get_checkout_failed_message();
			if ( ! wc_has_notice( $message, 'error' ) ) {
				$errors->add( 'woocommerce_subscriptions_lite_plan_read_failed', $message );
			}
			return;
		}

		$cart->calculate_totals();
		$errors->add( 'woocommerce_subscriptions_lite_plan_terms_changed', self::get_terms_changed_message( $cart, $cart_item_key ) );
		WC()->session->set( 'refresh_totals', true );
	}

	/**
	 * Refuse a Store API (block) checkout on outdated terms, before an order exists. The response
	 * carries the updated cart. Paying an existing order runs the same hook and is not checked.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $customer Customer (unused).
	 * @param mixed $request  The request.
	 * @throws InvalidCartException When the terms are outdated or cannot be read.
	 */
	public function refuse_store_api_checkout( $customer, $request = null ): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! $request instanceof WP_REST_Request || PaymentRequirement::is_store_api_order_route( $request->get_route() ) ) {
			return;
		}

		$shown_hashes = $request['extensions'][ Package::EXTENSION_SLUG ]['plan_terms_hashes'] ?? [];
		try {
			$cart_item_key = self::get_outdated_cart_item_key( $cart, $shown_hashes );
			if ( null === $cart_item_key ) {
				return;
			}
			CartItemPlan::update_terms( $cart, $cart_item_key );
		} catch ( RuntimeException $e ) {
			$refusal = self::create_store_api_refusal( 'woocommerce_subscriptions_lite_plan_read_failed', CartMessages::get_checkout_failed_message() );
			throw $refusal;
		}

		$cart->calculate_totals();
		$refusal = self::create_store_api_refusal( 'woocommerce_subscriptions_lite_plan_terms_changed', self::get_terms_changed_message( $cart, $cart_item_key ) );
		throw $refusal;
	}

	/**
	 * The exception that refuses a Store API checkout. Block checkout shows the message as text.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message for the shopper.
	 */
	private static function create_store_api_refusal( string $code, string $message ): InvalidCartException {
		return new InvalidCartException( $code, new WP_Error( $code, $message ) );
	}

	/**
	 * Key of the first cart item whose saved terms, or the terms the page showed for it, are not
	 * its plan's current terms. Null when there is none. A cart item on a plan that no longer
	 * exists is left to the cart check.
	 *
	 * @param WC_Cart $cart         Cart.
	 * @param mixed   $shown_hashes Hash the page sent for each cart item, by cart item key.
	 * @throws RuntimeException When a plan cannot be read.
	 */
	private static function get_outdated_cart_item_key( WC_Cart $cart, $shown_hashes ): ?string {
		$shown_hashes = is_array( $shown_hashes ) ? $shown_hashes : [];
		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			$current = CartItemPlan::get_current_terms( $cart_item );
			if ( null === $current ) {
				continue;
			}
			$current_hash = $current->get_terms_hash();
			$saved        = PlanSnapshot::from_cart_item( $cart_item );
			$shown_hash   = $shown_hashes[ $cart_item_key ] ?? $current_hash;
			if ( null === $saved || $saved->get_terms_hash() !== $current_hash || $shown_hash !== $current_hash ) {
				return (string) $cart_item_key;
			}
		}

		return null;
	}

	/**
	 * The message for an order refused because the terms of a cart item changed.
	 *
	 * @param WC_Cart $cart          Cart.
	 * @param string  $cart_item_key Cart item key.
	 */
	private static function get_terms_changed_message( WC_Cart $cart, string $cart_item_key ): string {
		/* translators: %s: product name */
		$message = __( 'The subscription terms for "%s" have changed. Please review the new terms and place your order again.', 'woocommerce-subscriptions-lite' );

		return sprintf( $message, CartMessages::get_product_name( $cart->cart_contents[ $cart_item_key ]['data'] ) );
	}
}
