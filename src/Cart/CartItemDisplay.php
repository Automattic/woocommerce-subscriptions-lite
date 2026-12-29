<?php
/**
 * CartItemDisplay - shows a cart item's plan in the cart and checkout.
 *
 * The wording comes from the terms saved on the cart item, not from the current plan. The block
 * cart gets the plan row through WooCommerce's Store API and the cadence through
 * {@see Blocks\StoreApiExtension}.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the plan's wording to cart items.
 */
final class CartItemDisplay {

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_filter( 'woocommerce_get_item_data', [ $instance, 'get_item_data' ], 10, 2 );
		add_filter( 'woocommerce_cart_item_price', [ $instance, 'cart_item_price' ], 10, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', [ $instance, 'cart_item_subtotal' ], 10, 2 );
	}

	/**
	 * Add a row under the cart line with what the subscription costs, for the line's quantity:
	 * `$21.60 / month for 12 payments`. WooCommerce's Store API passes it to the blocks; it is
	 * the only place the Mini-Cart block shows the billing period. A cart item without saved
	 * terms adds no row.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $item_data Existing rows.
	 * @param mixed $cart_item Cart item row.
	 * @return array<int, array{key:string,value:string,display?:string}>
	 */
	public function get_item_data( $item_data, $cart_item = [] ): array {
		$item_data = is_array( $item_data ) ? $item_data : [];
		$terms     = is_array( $cart_item ) ? PlanSnapshot::from_cart_item( $cart_item ) : null;
		$product   = $cart_item['data'] ?? null;
		if ( null === $terms || ! $product instanceof WC_Product ) {
			return $item_data;
		}
		$line_price  = (float) wc_get_price_to_display(
			$product,
			[
				'qty'             => $cart_item['quantity'] ?? 1,
				'display_context' => 'cart',
			]
		);
		$item_data[] = [
			'key'     => __( 'Subscription', 'woocommerce-subscriptions-lite' ),
			'value'   => PlanOptionFormatter::format_recurring_price( $line_price, $terms->get_billing_terms() ),
			'display' => '',
		];
		return $item_data;
	}

	/**
	 * Append the cadence to the classic cart/checkout unit price
	 * ("$21.60 every 1 month"). The price value is already the line's plan price
	 * ({@see CartItemPlanPrice}).
	 *
	 * @param mixed $price_html Formatted price HTML.
	 * @param mixed $cart_item  Cart item row.
	 * @return mixed
	 */
	public function cart_item_price( $price_html, $cart_item = [] ) {
		return $this->append_cadence( $price_html, $cart_item );
	}

	/**
	 * Append the cadence to the classic cart/checkout line subtotal.
	 *
	 * @param mixed $subtotal_html Formatted subtotal HTML.
	 * @param mixed $cart_item     Cart item row.
	 * @return mixed
	 */
	public function cart_item_subtotal( $subtotal_html, $cart_item = [] ) {
		return $this->append_cadence( $subtotal_html, $cart_item );
	}

	/**
	 * Append " {cadence}" to a formatted price string for a plan line. A line without saved
	 * terms appends nothing. The arguments come from a filter, which guarantees no types: a price
	 * that is neither a string nor a number is returned as is.
	 *
	 * @param mixed $html      Formatted price/subtotal HTML.
	 * @param mixed $cart_item Cart item row.
	 * @return mixed
	 */
	private function append_cadence( $html, $cart_item ) {
		$terms = is_array( $cart_item ) ? PlanSnapshot::from_cart_item( $cart_item ) : null;
		if ( null === $terms || ! ( is_string( $html ) || is_numeric( $html ) ) ) {
			return $html;
		}
		// Wrap the suffix so it is styleable and does not inherit stray styling
		// from a preceding closed price element.
		return $html . ' <span class="wc-subscriptions-lite-cadence">' . esc_html( PlanOptionFormatter::cadence_suffix( $terms->get_billing_terms() ) ) . '</span>';
	}
}
