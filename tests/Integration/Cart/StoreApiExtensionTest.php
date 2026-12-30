<?php
/**
 * Integration tests for the Blocks Store API endpoint data.
 *
 * Per-item payloads are built from a real persisted plan; the cart-level flag
 * is read off the real WooCommerce cart after a real add-to-cart.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\StoreApiExtension;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product_Simple;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\StoreApiExtension
 */
final class StoreApiExtensionTest extends LiteIntegrationTestCase {

	use FillsCart;

	public function test_per_item_payload_exposes_structured_fields(): void {
		$plan = $this->make_plan(
			'month',
			1,
			null,
			[
				'name'           => 'Coffee Club',
				'pricing_policy' => [
					'discount' => [
						'type'  => 'percentage',
						'value' => 10.0,
					],
				],
			]
		);

		$key = $this->add_new_product_to_cart( $plan->get_id() );

		$data = ( new StoreApiExtension() )->get_item_data( WC()->cart->get_cart()[ $key ] );

		$this->assertSame( (int) $plan->get_id(), $data['plan_id'] );
		$this->assertSame( '/ month', $data['price_cadence'] );
		$this->assertSame( 'month', $data['billing_period'] );
		$this->assertSame( 1, $data['billing_interval'] );
		$this->assertSame( 18.0, (float) $data['recurring_amount'] );
		$this->assertSame( PlanSnapshot::from_plan( $plan )->get_terms_hash(), $data['terms_hash'] );
	}

	public function test_recurring_amount_uses_the_sale_price_and_does_not_compound_after_totals(): void {
		$key       = $this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10 )->get_id(), '20.00', '12.00' );
		$extension = new StoreApiExtension();

		$before = $extension->get_item_data( WC()->cart->get_cart()[ $key ] );
		WC()->cart->calculate_totals();
		$after = $extension->get_item_data( WC()->cart->get_cart()[ $key ] );

		$this->assertSame( 10.8, (float) $before['recurring_amount'] );
		$this->assertSame( 10.8, (float) $after['recurring_amount'], 'The line already carries the plan price.' );
	}

	public function test_per_item_payload_is_empty_for_a_one_time_line(): void {
		$data = ( new StoreApiExtension() )->get_item_data( [ 'data' => new WC_Product_Simple() ] );

		$this->assertSame( [], $data );
	}

	public function test_cart_flag_is_true_when_a_subscription_is_present(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$this->assertTrue( ( new StoreApiExtension() )->get_cart_data()['has_subscriptions'] );
	}

	public function test_cart_flag_is_false_for_a_one_time_cart(): void {
		$this->add_new_product_to_cart( null );

		$this->assertFalse( ( new StoreApiExtension() )->get_cart_data()['has_subscriptions'] );
	}

	/**
	 * The cart as the blocks get it.
	 *
	 * @return array<string, mixed>
	 */
	private function get_store_api_cart(): array {
		$data = wp_json_encode( $this->dispatch_store_api( 'GET', '/cart' )->get_data() );

		return json_decode( (string) $data, true );
	}

	public function test_the_cart_gives_the_blocks_its_recurring_totals(): void {
		$this->add_new_product_to_cart( $this->make_plan( 'month', 2, 12 )->get_id() );

		$totals = $this->get_store_api_cart()['extensions']['woocommerce-subscriptions-lite']['recurring_totals'];

		$this->assertSame( 'Recurring total every 2 months', $totals['label'] );
		$this->assertSame( '2000', $totals['total'] );
		$this->assertNotSame( '', $totals['first_renewal_date'] );
		$this->assertStringStartsWith( '12 payments, last one on ', $totals['length_text'] );
	}

	public function test_a_one_time_cart_has_no_recurring_totals(): void {
		$this->add_new_product_to_cart( null );

		$this->assertNull( $this->get_store_api_cart()['extensions']['woocommerce-subscriptions-lite']['recurring_totals'] );
	}

	public function test_the_blocks_cross_out_the_sale_price_on_a_plan_line_only(): void {
		$this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10.0 )->get_id(), '15.00', '12.00' );
		$this->add_new_product_to_cart( null, '15.00', '12.00' );

		$items = $this->get_store_api_cart()['items'];

		$this->assertSame( [ '1200', '1080' ], [ $items[0]['prices']['regular_price'], $items[0]['prices']['price'] ] );
		$this->assertSame( [ '1500', '1200' ], [ $items[1]['prices']['regular_price'], $items[1]['prices']['price'] ] );
	}

	public function test_the_blocks_cross_out_the_sale_price_of_a_variation(): void {
		[ $parent_id, $variation_id ] = $this->make_variable_product();
		$variation                    = wc_get_product( $variation_id );
		$variation->set_sale_price( '20.00' );
		$variation->save();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $this->make_policy_plan( 'percentage', 10.0 )->get_id();
		WC()->cart->add_to_cart( $parent_id, 1, $variation_id );

		$prices = $this->get_store_api_cart()['items'][0]['prices'];

		$this->assertSame( [ '2000', '1800' ], [ $prices['regular_price'], $prices['price'] ] );
	}

	public function test_a_price_filter_can_read_the_regular_price(): void {
		$this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10.0 )->get_id(), '15.00', '12.00' );
		$calls = 0;
		add_filter(
			'woocommerce_product_get_price',
			static function ( $price, $product ) use ( &$calls ) {
				// Stop an endless loop, so that the test fails instead of the process.
				return ++$calls > 500 ? $price : (float) $product->get_regular_price() - 5.0;
			},
			10,
			2
		);

		$prices = $this->get_store_api_cart()['items'][0]['prices'];

		$this->assertLessThan( 500, $calls );
		$this->assertSame( [ '1000', '900' ], [ $prices['regular_price'], $prices['price'] ] );
	}

	public function test_a_currency_conversion_applies_once_to_the_crossed_out_price(): void {
		$this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10.0 )->get_id(), '20.00' );
		$convert = static function ( $price ) {
			return is_numeric( $price ) ? (float) $price * 2 : $price;
		};
		add_filter( 'woocommerce_product_get_price', $convert, 99 );
		add_filter( 'woocommerce_product_get_regular_price', $convert, 99 );

		$prices = $this->get_store_api_cart()['items'][0]['prices'];

		$this->assertSame( [ '4000', '3600' ], [ $prices['regular_price'], $prices['price'] ] );
	}

	public function test_a_plan_line_on_sale_still_counts_as_on_sale(): void {
		$key = $this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10.0 )->get_id(), '15.00', '12.00' );
		$this->get_store_api_cart();

		$product = WC()->cart->get_cart()[ $key ]['data'];

		$this->assertTrue( $product->is_on_sale(), 'Coupons that exclude sale items check this.' );
		$this->assertSame( 15.0, (float) $product->get_regular_price() );
	}

	public function test_a_line_without_saved_terms_has_no_payload(): void {
		$data = ( new StoreApiExtension() )->get_item_data(
			[
				CartItemPlan::SELLING_PLAN_ID_KEY => (int) $this->make_plan()->get_id(),
				'data'                            => new WC_Product_Simple(),
			]
		);

		$this->assertSame( [], $data );
	}
}
