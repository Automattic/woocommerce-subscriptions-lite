<?php
/**
 * Integration tests for the recurring totals read from an order.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals
 */
final class RecurringTotalsTest extends LiteIntegrationTestCase {

	/**
	 * Add a product line with set amounts.
	 *
	 * @param WC_Order $order     The order.
	 * @param string   $subtotal  Line subtotal, before discounts.
	 * @param string   $total     Line total, after discounts.
	 * @param string   $total_tax Line tax.
	 * @param bool     $with_plan Whether the line carries the plan's terms.
	 */
	private function add_line( WC_Order $order, string $subtotal, string $total, string $total_tax, bool $with_plan ): void {
		$item = new WC_Order_Item_Product();
		$item->set_name( 'Coffee' );
		$item->set_quantity( 1 );
		$item->set_subtotal( $subtotal );
		$item->set_total( $total );
		$item->set_total_tax( $total_tax );
		if ( $with_plan ) {
			$item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $this->make_plan() )->to_array(), true );
		}
		$order->add_item( $item );
	}

	/**
	 * Add a shipping line and its totals on the order, as checkout records them.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $total Shipping total.
	 * @param string   $tax   Shipping tax.
	 */
	private static function add_shipping( WC_Order $order, string $total, string $tax ): void {
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( $total );
		$shipping->set_taxes( [ 'total' => [ 1 => $tax ] ] );
		$order->add_item( $shipping );
		$order->set_shipping_total( $total );
		$order->set_shipping_tax( $tax );
	}

	public function test_plan_lines_and_shipping_with_their_tax(): void {
		$order = wc_create_order();
		$this->add_line( $order, '20.00', '18.00', '1.80', true );
		self::add_shipping( $order, '4.00', '0.40' );
		$order->save();

		$totals = RecurringTotals::from_order( $order );

		$this->assertSame( '24.20', $totals->get_billing_total() );
		$this->assertSame( '2.00', $totals->get_discount_total(), 'The coupon discount on the plan line.' );
		$this->assertSame( '4.000000', $totals->get_shipping_total() );
		$this->assertSame( '2.200000', $totals->get_tax_total() );
	}

	public function test_a_fee_and_a_lowered_order_total_are_one_time(): void {
		$order = wc_create_order();
		$this->add_line( $order, '20.00', '20.00', '0', true );
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Setup fee' );
		$fee->set_total( '5.00' );
		$fee->set_total_tax( '0.50' );
		$order->add_item( $fee );
		// A gift card plugin lowers the total without a line.
		$order->set_total( '0' );
		$order->save();

		$totals = RecurringTotals::from_order( $order );

		$this->assertSame( '20.00', $totals->get_billing_total() );
		$this->assertSame( '0.000000', $totals->get_tax_total() );
	}

	public function test_a_line_without_a_plan_is_not_recurring(): void {
		$order = wc_create_order();
		$this->add_line( $order, '20.00', '20.00', '0', true );
		$this->add_line( $order, '7.00', '7.00', '0', false );
		$order->save();

		$this->assertSame( '20.00', RecurringTotals::from_order( $order )->get_billing_total() );
	}

	public function test_an_order_without_a_plan_line_renews_for_nothing(): void {
		$order = wc_create_order();
		$this->add_line( $order, '20.00', '20.00', '0', false );
		self::add_shipping( $order, '4.00', '0' );
		$order->save();

		$totals = RecurringTotals::from_order( $order );

		$this->assertSame( '0.00', $totals->get_billing_total() );
		$this->assertSame( '0.000000', $totals->get_shipping_total() );
	}

	public function test_the_billing_total_is_rounded_once(): void {
		$order = wc_create_order();
		$this->add_line( $order, '10.00', '10.00', '0.834', true );
		$this->add_line( $order, '10.00', '10.00', '0.834', true );
		$order->save();

		$this->assertSame( '21.67', RecurringTotals::from_order( $order )->get_billing_total(), '21.668 rounds once, not per line (21.66).' );
	}
}
