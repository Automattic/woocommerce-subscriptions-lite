<?php
/**
 * RecurringTotals - the amounts a subscription renews for.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use WC_Order;
use WC_Order_Item_Product;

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
		$lines    = 0.0;
		$discount = 0.0;
		$tax      = 0.0;
		$has_plan = false;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) ) {
				$has_plan  = true;
				$lines    += (float) $item->get_total();
				$discount += (float) $item->get_subtotal() - (float) $item->get_total();
				$tax      += (float) $item->get_total_tax();
			}
		}

		$shipping = $has_plan ? (float) $order->get_shipping_total() : 0.0;
		$tax     += $has_plan ? (float) $order->get_shipping_tax() : 0.0;

		$precision = wc_get_rounding_precision();

		return new self(
			wc_format_decimal( $lines + $shipping + $tax, wc_get_price_decimals() ),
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
