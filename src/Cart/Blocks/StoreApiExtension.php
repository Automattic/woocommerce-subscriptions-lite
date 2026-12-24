<?php
/**
 * Store API endpoint data for subscription cart lines (Cart/Checkout Blocks).
 *
 * A thin, structured extension of WooCommerce *core's* Store API - the engine
 * exposes no Store API; the Blocks are consumer UI. Per-item data drives the
 * checkout filters (frequency suffix); a cart-level `has_subscriptions` flag
 * drives the "Total due today" relabel. The structured fields are the
 * forward-compatible contract: Premium adds trial/fee/divergence fields and a
 * recurring-totals panel additively on top of this, without Lite carrying any
 * recurring-carts machinery.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks;

use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Cart\OutdatedPlanTerms;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Lite's per-item and cart-level Store API data.
 */
final class StoreApiExtension {

	/**
	 * Extension namespace - the key the front-end reads under
	 * `cartItem.extensions[...]` / `cart.extensions[...]`.
	 */
	private const DATA_NAMESPACE = Package::EXTENSION_SLUG;

	/**
	 * Register the per-item and cart-level endpoint data and the checkout request field, if
	 * core's Store API is present.
	 */
	public static function register(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		$instance = new self();

		woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema::IDENTIFIER,
				'namespace'       => self::DATA_NAMESPACE,
				'data_callback'   => [ $instance, 'get_item_data' ],
				'schema_callback' => [ $instance, 'get_item_schema' ],
				'schema_type'     => ARRAY_A,
			]
		);

		woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => self::DATA_NAMESPACE,
				'data_callback'   => [ $instance, 'get_cart_data' ],
				'schema_callback' => [ $instance, 'get_cart_schema' ],
				'schema_type'     => ARRAY_A,
			]
		);

		woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER,
				'namespace'       => self::DATA_NAMESPACE,
				'schema_callback' => [ $instance, 'get_checkout_schema' ],
				'schema_type'     => ARRAY_A,
			]
		);
	}

	/**
	 * Build the per-item payload from the terms saved on a plan line; `[]` for a line without
	 * them.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @return array<string, mixed>
	 */
	public function get_item_data( array $cart_item ): array {
		$snapshot = PlanSnapshot::from_cart_item( $cart_item );
		$terms    = null === $snapshot ? null : $snapshot->get_billing_terms();
		if ( null === $snapshot || null === $terms ) {
			return [];
		}

		// The cart item's product is priced on its plan (`Cart\CartItemPlanPrice`): the amount the cart charges.
		$product = $cart_item['data'] ?? null;

		return [
			'plan_id'          => $snapshot->get_selling_plan_id(),
			'plan_label'       => PlanOptionFormatter::plan_label( $terms ),
			'price_cadence'    => PlanOptionFormatter::cadence_suffix( $terms ),
			'billing_period'   => $terms->get_period(),
			'billing_interval' => $terms->get_interval(),
			'recurring_amount' => $product instanceof WC_Product ? (float) $product->get_price() : 0.0,
			'terms_hash'       => $snapshot->get_terms_hash(),
		];
	}

	/**
	 * Describe the per-item payload for the Store API schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		return [
			'plan_id'          => [
				'description' => __( 'Selling plan id applied to this line.', 'woocommerce-subscriptions-lite' ),
				'type'        => 'integer',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
			'plan_label'       => [
				'description' => __( 'Display name of the applied selling plan.', 'woocommerce-subscriptions-lite' ),
				'type'        => 'string',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
			'price_cadence'    => [
				'description' => __( 'Cadence suffix for the line price (e.g. "/ month").', 'woocommerce-subscriptions-lite' ),
				'type'        => 'string',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
			'billing_period'   => [
				'description' => __( 'Billing period (day, week, month, year).', 'woocommerce-subscriptions-lite' ),
				'type'        => 'string',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
			'billing_interval' => [
				'description' => __( 'Number of periods between renewals.', 'woocommerce-subscriptions-lite' ),
				'type'        => 'integer',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
			'recurring_amount' => [
				'description' => __( 'Recurring charge per billing period.', 'woocommerce-subscriptions-lite' ),
				'type'        => 'number',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
			'terms_hash'       => [
				'description' => __( 'Hash of the subscription terms shown for this line. Send it back when placing the order.', 'woocommerce-subscriptions-lite' ),
				'type'        => 'string',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
		];
	}

	/**
	 * Build the cart-level payload: whether any line is a subscription. The
	 * "Total due today" relabel trigger. Not a recurring-totals array. A line without
	 * saved terms does not count: the flag only changes a label.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cart_data(): array {
		$has  = false;
		$cart = function_exists( 'WC' ) && WC()->cart ? WC()->cart->get_cart() : [];
		foreach ( $cart as $cart_item ) {
			if ( null !== PlanSnapshot::from_cart_item( $cart_item ) ) {
				$has = true;
				break;
			}
		}
		return [ 'has_subscriptions' => $has ];
	}

	/**
	 * Describe the cart-level payload for the Store API schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cart_schema(): array {
		return [
			'has_subscriptions' => [
				'description' => __( 'Whether the cart contains at least one subscription line.', 'woocommerce-subscriptions-lite' ),
				'type'        => 'boolean',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
		];
	}

	/**
	 * Describe what the checkout request can carry: the `terms_hash` of each line the page showed,
	 * by cart item key ({@see OutdatedPlanTerms}). Optional, because not every client sends it.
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
		];
	}
}
