<?php
/**
 * RecurringTotals - the amounts a subscription renews for.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Orders\OrderUtil;
use WC_Cart;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * The recurring money facts a contract is created with: billing, discount, shipping and tax
 * totals, as decimal strings. The billing and discount totals are in the store's price decimals,
 * as an order's are; shipping and tax keep WooCommerce's rounding precision.
 */
final class RecurringTotals {

	/**
	 * The amount each renewal charges.
	 *
	 * @var string
	 */
	private $billing_total;

	/**
	 * Coupon discounts on the plan lines.
	 *
	 * @var string
	 */
	private $discount_total;

	/**
	 * Shipping, without its tax.
	 *
	 * @var string
	 */
	private $shipping_total;

	/**
	 * Tax on the plan lines and shipping.
	 *
	 * @var string
	 */
	private $tax_total;

	/**
	 * Store the formatted totals.
	 *
	 * @param string $billing_total  Billing total.
	 * @param string $discount_total Discount total.
	 * @param string $shipping_total Shipping total.
	 * @param string $tax_total      Tax total.
	 */
	private function __construct( string $billing_total, string $discount_total, string $shipping_total, string $tax_total ) {
		$this->billing_total  = $billing_total;
		$this->discount_total = $discount_total;
		$this->shipping_total = $shipping_total;
		$this->tax_total      = $tax_total;
	}

	/**
	 * The recurring totals of an order with one plan: its plan lines and shipping, with their
	 * tax. Fees and any change made only to the order total (a gift card, for example) are
	 * one-time. An order without a plan line renews for nothing.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function from_order( WC_Order $order ): self {
		$lines = [];
		foreach ( OrderUtil::get_items_with_plan( $order ) as $item ) {
			$lines[] = [
				'subtotal' => (float) $item->get_subtotal(),
				'total'    => (float) $item->get_total(),
				'tax'      => (float) $item->get_total_tax(),
			];
		}

		return self::from_lines( $lines, (float) $order->get_shipping_total(), (float) $order->get_shipping_tax() );
	}

	/**
	 * The recurring totals of a calculated cart with one plan, by the same rule as
	 * {@see self::from_order()}.
	 *
	 * @param WC_Cart $cart The cart.
	 */
	public static function from_cart( WC_Cart $cart ): self {
		$lines = [];
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( CartItemPlan::get_plan_id( $cart_item ) > 0 ) {
				$lines[] = [
					'subtotal' => (float) ( $cart_item['line_subtotal'] ?? 0 ),
					'total'    => (float) ( $cart_item['line_total'] ?? 0 ),
					'tax'      => (float) ( $cart_item['line_tax'] ?? 0 ),
				];
			}
		}

		return self::from_lines( $lines, (float) $cart->get_shipping_total(), (float) $cart->get_shipping_tax() );
	}

	/**
	 * Add up plan lines and shipping. Without a line there is nothing to renew, shipping included.
	 *
	 * @param array<int, array{subtotal: float, total: float, tax: float}> $lines        Plan lines.
	 * @param float                                                        $shipping     Shipping, without its tax.
	 * @param float                                                        $shipping_tax Tax on the shipping.
	 */
	private static function from_lines( array $lines, float $shipping, float $shipping_tax ): self {
		if ( [] === $lines ) {
			$shipping     = 0.0;
			$shipping_tax = 0.0;
		}
		$total    = 0.0;
		$discount = 0.0;
		$tax      = 0.0;
		foreach ( $lines as $line ) {
			$total    += $line['total'];
			$discount += $line['subtotal'] - $line['total'];
			$tax      += $line['tax'];
		}
		$tax += $shipping_tax;

		$precision = wc_get_rounding_precision();

		return new self(
			wc_format_decimal( $total + $shipping + $tax, wc_get_price_decimals() ),
			wc_format_decimal( $discount, wc_get_price_decimals() ),
			wc_format_decimal( $shipping, $precision ),
			wc_format_decimal( $tax, $precision )
		);
	}

	/**
	 * The amount each renewal charges.
	 */
	public function get_billing_total(): string {
		return $this->billing_total;
	}

	/**
	 * Coupon discounts on the plan lines.
	 */
	public function get_discount_total(): string {
		return $this->discount_total;
	}

	/**
	 * Shipping, without its tax.
	 */
	public function get_shipping_total(): string {
		return $this->shipping_total;
	}

	/**
	 * Tax on the plan lines and shipping.
	 */
	public function get_tax_total(): string {
		return $this->tax_total;
	}
}
