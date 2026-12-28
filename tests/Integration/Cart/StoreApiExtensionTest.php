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

		$key = $this->add_new_product_to_cart( (int) $plan->get_id() );

		$data = ( new StoreApiExtension() )->get_item_data( WC()->cart->get_cart()[ $key ] );

		$this->assertSame( (int) $plan->get_id(), $data['plan_id'] );
		$this->assertSame( 'Monthly', $data['plan_label'] );
		$this->assertSame( '/ month', $data['price_cadence'] );
		$this->assertSame( 'month', $data['billing_period'] );
		$this->assertSame( 1, $data['billing_interval'] );
		$this->assertSame( 18.0, (float) $data['recurring_amount'] );
		$this->assertSame( PlanSnapshot::from_plan( $plan )->get_terms_hash(), $data['terms_hash'] );
	}

	public function test_recurring_amount_uses_the_sale_price_and_does_not_compound_after_totals(): void {
		$plan       = $this->make_policy_plan( 'percentage', 10 );
		$product_id = $this->make_priced_product( '20.00', '12.00' )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$key       = $this->add_to_cart( $product_id, (int) $plan->get_id() );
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
		$this->add_new_product_to_cart( (int) $this->make_plan()->get_id() );

		$this->assertTrue( ( new StoreApiExtension() )->get_cart_data()['has_subscriptions'] );
	}

	public function test_cart_flag_is_false_for_a_one_time_cart(): void {
		$this->add_new_product_to_cart( null );

		$this->assertFalse( ( new StoreApiExtension() )->get_cart_data()['has_subscriptions'] );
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
