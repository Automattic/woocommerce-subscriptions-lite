<?php
/**
 * Integration tests for the plan's wording on cart items.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemDisplay;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemDisplay
 */
final class CartItemDisplayTest extends LiteIntegrationTestCase {

	public function test_get_item_data_adds_a_plan_label_row(): void {
		// Post the name/description drop, a plan's customer-facing label is its
		// cadence read as an adjective.
		$plan      = $this->make_plan( 'month', 1 );
		$cart_item = [ PlanSnapshot::CART_ITEM_DATA_KEY => PlanSnapshot::from_plan( $plan )->to_array() ];

		$rows = ( new CartItemDisplay() )->get_item_data( [], $cart_item );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Monthly', $rows[0]['value'] );
	}

	public function test_get_item_data_leaves_one_time_lines_untouched(): void {
		$rows = ( new CartItemDisplay() )->get_item_data( [], [] );

		$this->assertSame( [], $rows );
	}

	public function test_cart_item_price_appends_the_cadence(): void {
		$plan      = $this->make_plan( 'month', 1 );
		$cart_item = [ PlanSnapshot::CART_ITEM_DATA_KEY => PlanSnapshot::from_plan( $plan )->to_array() ];

		$html = ( new CartItemDisplay() )->cart_item_price( '<span>$18.00</span>', $cart_item );

		$this->assertStringContainsString( '<span class="wc-subscriptions-lite-cadence">/ month</span>', $html, 'The cadence is wrapped so it can be styled.' );
	}

	/**
	 * @testWith ["woocommerce_cart_item_price"]
	 *           ["woocommerce_cart_item_subtotal"]
	 *
	 * @param string $hook Price filter.
	 */
	public function test_a_price_another_plugin_removed_is_returned_as_is( string $hook ): void {
		$cart_item = [ PlanSnapshot::CART_ITEM_DATA_KEY => PlanSnapshot::from_plan( $this->make_plan() )->to_array() ];

		$this->assertNull( apply_filters( $hook, null, $cart_item, 'key' ) );
	}
}
