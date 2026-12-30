<?php
/**
 * Integration tests for the plan's wording on cart items.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemDisplay;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemDisplay
 */
final class CartItemDisplayTest extends LiteIntegrationTestCase {

	use FillsCart;

	/**
	 * @testWith [null, "$36.00 / month"]
	 *           [12, "$36.00 / month for 12 payments"]
	 *
	 * @param int|null $max_cycles Number of payments, or null for no end.
	 * @param string   $expected   Row text.
	 */
	public function test_the_row_gives_the_cost_of_the_line( ?int $max_cycles, string $expected ): void {
		$rows = $this->get_rows( $this->make_plan( 'month', 1, $max_cycles ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( $expected, html_entity_decode( wp_strip_all_tags( $rows[0]['value'] ) ) );
	}

	public function test_the_row_follows_the_cart_tax_display(): void {
		$this->enable_taxes( 'incl' );

		$rows = $this->get_rows( $this->make_plan( 'month', 1 ) );

		$this->assertSame( '$39.60 / month', html_entity_decode( wp_strip_all_tags( $rows[0]['value'] ) ) );
	}

	/**
	 * The rows of a cart line with two $18.00 products on a plan.
	 *
	 * @param PlanView $plan The plan.
	 * @return array<int, array<string, string>>
	 */
	private function get_rows( PlanView $plan ): array {
		return ( new CartItemDisplay() )->get_item_data(
			[],
			[
				PlanSnapshot::CART_ITEM_DATA_KEY => PlanSnapshot::from_plan( $plan )->to_array(),
				'data'                           => $this->make_priced_product( '18.00' ),
				'quantity'                       => 2,
			]
		);
	}

	public function test_the_row_is_not_shown_in_the_classic_cart(): void {
		$cart_item = [
			PlanSnapshot::CART_ITEM_DATA_KEY => PlanSnapshot::from_plan( $this->make_plan() )->to_array(),
			'data'                           => $this->make_priced_product( '18.00' ),
		];

		$this->assertStringNotContainsString( 'Subscription', wc_get_formatted_cart_item_data( $cart_item ) );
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
	 * The unit price and the subtotal of the cart's only line, as the classic cart shows them.
	 *
	 * @param int $quantity Quantity.
	 * @return array{0: string, 1: string}
	 */
	private function get_line_prices( int $quantity ): array {
		$cart = WC()->cart;
		$key  = (string) array_key_first( $cart->get_cart() );
		$cart->set_quantity( $key, $quantity );
		$item = $cart->get_cart()[ $key ];

		return [
			(string) apply_filters( 'woocommerce_cart_item_price', $cart->get_product_price( $item['data'] ), $item, $key ),
			(string) apply_filters( 'woocommerce_cart_item_subtotal', $cart->get_product_subtotal( $item['data'], $quantity ), $item, $key ),
		];
	}

	public function test_a_cheaper_plan_crosses_out_the_sale_price(): void {
		$this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10.0 )->get_id(), '15.00', '12.00' );

		[ $price, $subtotal ] = $this->get_line_prices( 2 );

		$this->assertMatchesRegularExpression( '~<del[^>]*>.*12\.00.*</del>.*10\.80.*/ month~', $price );
		$this->assertMatchesRegularExpression( '~<del[^>]*>.*24\.00.*</del>.*21\.60.*/ month~', $subtotal );
	}

	public function test_the_crossed_out_price_follows_the_cart_tax_display(): void {
		$this->enable_taxes( 'incl' );
		$this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10.0 )->get_id() );

		$this->assertMatchesRegularExpression( '~<del[^>]*>.*22\.00.*</del>.*19\.80~', $this->get_line_prices( 1 )[0] );
	}

	public function test_a_plan_without_a_saving_crosses_out_nothing(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id(), '15.00', '12.00' );

		$this->assertStringNotContainsString( '<del', implode( '', $this->get_line_prices( 1 ) ) );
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

	public function test_a_price_given_as_a_number_gets_the_cadence(): void {
		$cart_item = [ PlanSnapshot::CART_ITEM_DATA_KEY => PlanSnapshot::from_plan( $this->make_plan( 'month', 1 ) )->to_array() ];

		$this->assertSame(
			'18 <span class="wc-subscriptions-lite-cadence">/ month</span>',
			apply_filters( 'woocommerce_cart_item_price', 18, $cart_item, 'key' )
		);
	}
}
