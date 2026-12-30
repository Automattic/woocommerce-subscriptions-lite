<?php
/**
 * Store API endpoint data for subscription cart lines (Cart/Checkout Blocks).
 *
 * A thin, structured extension of WooCommerce *core's* Store API - the engine
 * exposes no Store API; the Blocks are consumer UI. Per-item data drives the
 * checkout filters (frequency suffix); a cart-level `has_subscriptions` flag
 * drives the "Total due today" relabel, the terms agreement and the account text, and
 * `recurring_totals` the recurring totals panel. It also corrects the price that the blocks
 * cross out on a subscription line.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks;

use WC_Cart;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlanPrice;
use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringSummary;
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
	 * Product of the subscription line whose Store API response is being built; null between lines.
	 *
	 * @var WC_Product|null
	 */
	private $current_product = null;

	/**
	 * Register the per-item and cart-level endpoint data, if core's Store API is present.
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

		add_filter( 'woocommerce_store_api_cart_item_images', [ $instance, 'remember_current_product' ], 10, 2 );
		add_filter( 'woocommerce_product_get_regular_price', [ $instance, 'get_regular_price' ], PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_product_variation_get_regular_price', [ $instance, 'get_regular_price' ], PHP_INT_MAX, 2 );
	}

	/**
	 * Remember the product of a subscription line until {@see self::get_item_data()}. The Store API
	 * has no filter for a line's prices; it reads them between this filter and the line's extension
	 * data.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $images    Line images, returned as they are.
	 * @param mixed $cart_item Cart item row.
	 * @return mixed
	 */
	public function remember_current_product( $images, $cart_item = [] ) {
		$product               = $cart_item['data'] ?? null;
		$is_subscription       = is_array( $cart_item ) && null !== PlanSnapshot::from_cart_item( $cart_item );
		$this->current_product = $is_subscription && $product instanceof WC_Product ? $product : null;

		return $images;
	}

	/**
	 * Give the blocks the one-time price to cross out on a subscription line, the sale price during
	 * a sale. Only while the line's response is built: whether a product is on sale, which coupons
	 * depend on, is read from the regular price too.
	 *
	 * Runs last, as the one-time price already has the changes of other plugins, such as a currency
	 * conversion. A price filter that reads the regular price gets it unchanged: its result would be
	 * wrong otherwise, and the one-time price, read through the same filters, would never end.
	 *
	 * @param mixed $price   Regular price.
	 * @param mixed $product Product whose price is read.
	 * @return mixed
	 */
	public function get_regular_price( $price, $product = null ) {
		if ( null === $this->current_product || $this->current_product !== $product ) {
			return $price;
		}
		if ( doing_filter( 'woocommerce_product_get_price' ) || doing_filter( 'woocommerce_product_variation_get_price' ) ) {
			return $price;
		}

		return CartItemPlanPrice::get_one_time_price( $product );
	}

	/**
	 * Build the per-item payload from the terms saved on a plan line; `[]` for a line without
	 * them.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @return array<string, mixed>
	 */
	public function get_item_data( array $cart_item ): array {
		$this->current_product = null;

		$snapshot = PlanSnapshot::from_cart_item( $cart_item );
		$terms    = null === $snapshot ? null : $snapshot->get_billing_terms();
		if ( null === $snapshot || null === $terms ) {
			return [];
		}

		// The cart item's product is priced on its plan (`Cart\CartItemPlanPrice`): the amount the cart charges.
		$product = $cart_item['data'] ?? null;

		return [
			'plan_id'          => $snapshot->get_selling_plan_id(),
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
	 * Build the cart-level payload: whether any line is a subscription, and what it renews for.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cart_data(): array {
		$cart = WC()->cart;

		return [
			'has_subscriptions' => $cart instanceof WC_Cart && CartItemPlan::has_item_with_plan( $cart ),
			'recurring_totals'  => $cart instanceof WC_Cart ? $this->get_recurring_totals( $cart ) : null,
		];
	}

	/**
	 * What the cart's subscription renews for; null when the cart has no recurring totals.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return array<string, string>|null
	 */
	private function get_recurring_totals( WC_Cart $cart ): ?array {
		$summary = RecurringSummary::from_cart( $cart );
		if ( null === $summary ) {
			return null;
		}

		return [
			'label'              => $summary->get_label(),
			'total'              => (string) woocommerce_store_api_get_formatter( 'money' )->format( $summary->get_total() ),
			'first_renewal_date' => $summary->get_first_renewal_date(),
			'length_text'        => $summary->get_length_text(),
		];
	}

	/**
	 * Describe the cart-level payload for the Store API schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cart_schema(): array {
		return [
			'has_subscriptions' => [
				'description' => __( 'Whether the cart contains at least one item on a subscription plan.', 'woocommerce-subscriptions-lite' ),
				'type'        => 'boolean',
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
			],
			'recurring_totals'  => [
				'description' => __( 'What the subscription in the cart renews for, or null when there is none to show.', 'woocommerce-subscriptions-lite' ),
				'type'        => [ 'object', 'null' ],
				'context'     => [ 'view', 'edit' ],
				'readonly'    => true,
				'properties'  => [
					'label'              => [
						'description' => __( 'Name of the total (e.g. "Monthly recurring total").', 'woocommerce-subscriptions-lite' ),
						'type'        => 'string',
						'context'     => [ 'view', 'edit' ],
						'readonly'    => true,
					],
					'total'              => [
						'description' => __( 'Amount of each renewal, in the smallest unit of the cart currency.', 'woocommerce-subscriptions-lite' ),
						'type'        => 'string',
						'context'     => [ 'view', 'edit' ],
						'readonly'    => true,
					],
					'first_renewal_date' => [
						'description' => __( 'Date of the first renewal, in the store date format.', 'woocommerce-subscriptions-lite' ),
						'type'        => 'string',
						'context'     => [ 'view', 'edit' ],
						'readonly'    => true,
					],
					'length_text'        => [
						'description' => __( 'Number of payments and date of the last one; empty when the subscription has no end.', 'woocommerce-subscriptions-lite' ),
						'type'        => 'string',
						'context'     => [ 'view', 'edit' ],
						'readonly'    => true,
					],
				],
			],
		];
	}
}
