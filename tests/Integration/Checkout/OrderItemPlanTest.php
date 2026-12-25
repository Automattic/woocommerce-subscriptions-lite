<?php
/**
 * Integration tests for the plan terms saved on an order line.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Order_Item_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderItemPlan
 */
final class OrderItemPlanTest extends LiteIntegrationTestCase {

	public function test_a_plan_line_without_terms_stops_the_order(): void {
		$item = new WC_Order_Item_Product();

		$this->expectExceptionMessage( 'Your subscription could not be processed right now. Please try again.' );
		( new OrderItemPlan() )->copy_to_line_item_meta( $item, 'cart-key', [ CartItemPlan::SELLING_PLAN_ID_KEY => 999999 ] );
	}

	public function test_copy_to_line_item_meta_saves_the_plan_terms(): void {
		$plan  = $this->make_plan();
		$order = wc_create_order();
		$item  = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		( new OrderItemPlan() )->copy_to_line_item_meta(
			$item,
			'cart-key',
			[
				CartItemPlan::SELLING_PLAN_ID_KEY => (int) $plan->get_id(),
				PlanSnapshot::CART_ITEM_DATA_KEY  => PlanSnapshot::from_plan( $plan )->to_array(),
			]
		);

		$this->assertEquals( PlanSnapshot::from_plan( $plan ), PlanSnapshot::from_order_item( $item ) );
		$this->assertFalse( $item->meta_exists( CartItemPlan::SELLING_PLAN_ID_KEY ), 'The plan id is in the saved terms.' );
	}

	public function test_copy_to_line_item_meta_skips_one_time_lines(): void {
		$item = new WC_Order_Item_Product();

		( new OrderItemPlan() )->copy_to_line_item_meta( $item, 'cart-key', [] );

		$this->assertFalse( $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) );
	}

	public function test_the_saved_terms_are_not_shown_with_the_order_line(): void {
		$plan  = $this->make_plan();
		$order = $this->create_subscription_order( $this->create_customer() );
		$this->stamp_plan( $order, $plan );
		$items = wc_get_order( $order->get_id() )->get_items();
		$item  = reset( $items );
		$item->add_meta_data( '_visible', 'yes' );
		$item->save();

		// The admin order screen passes '' to show underscored keys too.
		$shown = wp_list_pluck( $item->get_all_formatted_meta_data( '' ), 'key' );

		$this->assertTrue( $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) );
		$this->assertSame( [ '_visible' ], array_values( $shown ) );
	}
}
