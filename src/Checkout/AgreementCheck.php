<?php
/**
 * AgreementCheck - refuses an order when the shopper did not tick the agreement checkbox.
 *
 * The page sends whether it showed the checkbox and whether it was ticked. An order from a page
 * without the checkbox is accepted, so the setting itself is not read here.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use WP_Error;
use WP_REST_Request;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks\TermsAgreementBlock;

defined( 'ABSPATH' ) || exit;

/**
 * Checks that the shopper ticked the checkbox the page showed.
 */
final class AgreementCheck {

	/**
	 * Classic checkout field: `1` ticked, `0` shown and not ticked, missing when not shown.
	 */
	public const CHECKBOX_FIELD = '_wcsl_agreement_checkbox';

	/**
	 * DOM id of the checkbox in both checkouts. The scripts repeat it.
	 */
	public const CHECKBOX_ID = 'woocommerce_subscriptions_lite_agreement_checkbox';

	private const ERROR_CODE = 'woocommerce_subscriptions_lite_agreement_required';

	/**
	 * Namespace of the block's data in the checkout request. WooCommerce keeps one schema per
	 * namespace, and {@see PlanTermsCheck} registers the one of the plugin's own.
	 */
	private const REQUEST_NAMESPACE = TermsAgreementBlock::INTEGRATION_NAME;

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_after_checkout_validation', [ $instance, 'refuse_classic_checkout' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $instance, 'refuse_store_api_checkout' ], 10, 2 );

		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			woocommerce_store_api_register_endpoint_data(
				[
					'endpoint'        => CheckoutSchema::IDENTIFIER,
					'namespace'       => self::REQUEST_NAMESPACE,
					'schema_callback' => [ $instance, 'get_checkout_schema' ],
					'schema_type'     => ARRAY_A,
				]
			);
		}
	}

	/**
	 * Describe what the checkout request can carry. Optional: a page without the checkbox sends
	 * nothing.
	 *
	 * @return array<string, mixed>
	 */
	public function get_checkout_schema(): array {
		return [
			'checkbox_checked' => [
				'description' => __( 'Whether the shopper ticked the checkbox to agree to the subscription terms. Missing or null when the page did not show it.', 'woocommerce-subscriptions-lite' ),
				'type'        => [ 'boolean', 'null' ],
				'context'     => [],
			],
		];
	}

	/**
	 * Refuse a classic checkout whose page showed the checkbox without a tick.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $data   Posted checkout data.
	 * @param mixed $errors Checkout errors.
	 */
	public function refuse_classic_checkout( $data, $errors ): void {
		if ( ! $errors instanceof WP_Error || ! empty( $data['woocommerce_checkout_update_totals'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verified the checkout nonce; wc_clean() sanitizes.
		$checkbox_value = isset( $_POST[ self::CHECKBOX_FIELD ] ) ? wc_clean( wp_unslash( $_POST[ self::CHECKBOX_FIELD ] ) ) : null;
		if ( '0' === $checkbox_value ) {
			// With the id, WooCommerce shows the message at the checkbox too.
			$errors->add( self::ERROR_CODE, self::get_message(), [ 'id' => self::CHECKBOX_ID ] );
		}
	}

	/**
	 * Refuse a Store API (block) checkout whose page showed the checkbox without a tick, before an
	 * order exists.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $customer Customer (unused).
	 * @param mixed $request  The request.
	 * @throws RouteException When the checkbox was shown and not ticked.
	 */
	public function refuse_store_api_checkout( $customer, $request = null ): void {
		if ( ! $request instanceof WP_REST_Request ) {
			return;
		}

		// WooCommerce turns a missing value into null.
		$is_checked = $request['extensions'][ self::REQUEST_NAMESPACE ]['checkbox_checked'] ?? null;
		if ( false === $is_checked ) {
			$refusal = new RouteException( self::ERROR_CODE, self::get_message(), 400 );
			throw $refusal;
		}
	}

	/**
	 * The message for a shopper who did not tick the checkbox.
	 */
	private static function get_message(): string {
		return __( 'Please agree to the recurring charges to place your order.', 'woocommerce-subscriptions-lite' );
	}
}
