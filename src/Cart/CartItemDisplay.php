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
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanDisplayPrice;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the plan's wording to cart items.
 */
final class CartItemDisplay {

	/**
	 * CSS class of the cost row in the Cart and Checkout blocks, whose stylesheet hides it. The
	 * Mini-Cart block sets its own class.
	 */
	private const MINI_CART_ROW_CLASS = 'wcsl-mini-cart-cost';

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
	 * Add a row for the Mini-Cart block with what the line's subscription costs:
	 * `$21.60 / month for 12 payments`. The other surfaces show the billing period next to the
	 * price, so the row is hidden there. It comes first: the blocks print a separator after each
	 * row but the last. A cart item without saved terms adds no row.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $item_data Existing rows.
	 * @param mixed $cart_item Cart item row.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_item_data( $item_data, $cart_item = [] ): array {
		$item_data = is_array( $item_data ) ? $item_data : [];
		$terms     = is_array( $cart_item ) ? PlanSnapshot::from_cart_item( $cart_item ) : null;
		$product   = $cart_item['data'] ?? null;
		if ( null === $terms || ! $product instanceof WC_Product ) {
			return $item_data;
		}
		$line_price = (float) wc_get_price_to_display(
			$product,
			[
				'qty'             => $cart_item['quantity'] ?? 1,
				'display_context' => 'cart',
			]
		);
		$row        = [
			'key'                                      => __( 'Subscription', 'woocommerce-subscriptions-lite' ),
			'value'                                    => PlanOptionFormatter::format_recurring_price( $line_price, $terms->get_billing_terms() ),
			'display'                                  => '',
			'className'                                => self::MINI_CART_ROW_CLASS,
			// Hidden in the classic templates; the second key overrides the first in the Store API.
			'hidden'                                   => true,
			'__experimental_woocommerce_blocks_hidden' => false,
		];
		array_unshift( $item_data, $row );
		return $item_data;
	}

	/**
	 * Show the plan on the classic cart's unit price: `<del>$24.00</del> $21.60 / month`. The price
	 * value is already the line's plan price ({@see CartItemPlanPrice}).
	 *
	 * @param mixed $price_html Formatted price HTML.
	 * @param mixed $cart_item  Cart item row.
	 * @return mixed
	 */
	public function cart_item_price( $price_html, $cart_item = [] ) {
		return $this->format_plan_price( $price_html, $cart_item, 1 );
	}

	/**
	 * Show the plan on the classic cart/checkout line subtotal, as on the unit price.
	 *
	 * @param mixed $subtotal_html Formatted subtotal HTML.
	 * @param mixed $cart_item     Cart item row.
	 * @return mixed
	 */
	public function cart_item_subtotal( $subtotal_html, $cart_item = [] ) {
		return $this->format_plan_price( $subtotal_html, $cart_item, $cart_item['quantity'] ?? 1 );
	}

	/**
	 * Append " {cadence}" to a formatted price string for a plan line, and put the one-time price
	 * crossed out before it when the plan is cheaper. A line without saved terms is unchanged. The
	 * arguments come from a filter, which guarantees no types: a price that is neither a string nor
	 * a number is returned as is.
	 *
	 * @param mixed $html      Formatted price/subtotal HTML.
	 * @param mixed $cart_item Cart item row.
	 * @param mixed $quantity  Quantity the price is for.
	 * @return mixed
	 */
	private function format_plan_price( $html, $cart_item, $quantity ) {
		$terms = is_array( $cart_item ) ? PlanSnapshot::from_cart_item( $cart_item ) : null;
		if ( null === $terms || ! ( is_string( $html ) || is_numeric( $html ) ) ) {
			return $html;
		}
		$product        = $cart_item['data'] ?? null;
		$one_time_price = $product instanceof WC_Product ? $this->get_crossed_out_price( $product, (float) $quantity ) : null;
		if ( null !== $one_time_price ) {
			$html = wc_format_sale_price( $one_time_price, $html );
		}
		// Wrap the suffix so it is styleable and does not inherit stray styling
		// from a preceding closed price element.
		return $html . ' <span class="wc-subscriptions-lite-cadence">' . esc_html( PlanOptionFormatter::cadence_suffix( $terms->get_billing_terms() ) ) . '</span>';
	}

	/**
	 * The one-time price of a cart item at the cart's tax display, or null when the plan is not
	 * cheaper.
	 *
	 * @param WC_Product $product  Cart item's product, priced on its plan.
	 * @param float      $quantity Quantity the price is for.
	 */
	private function get_crossed_out_price( WC_Product $product, float $quantity ): ?float {
		$args           = [
			'qty'             => $quantity,
			'display_context' => 'cart',
		];
		$plan_price     = (float) wc_get_price_to_display( $product, $args );
		$one_time_price = (float) wc_get_price_to_display( $product, $args + [ 'price' => CartItemPlanPrice::get_one_time_price( $product ) ] );

		return PlanDisplayPrice::is_lower_display_price( $plan_price, $one_time_price ) ? $one_time_price : null;
	}
}
