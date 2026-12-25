<?php
/**
 * Integration tests for finding the subscriptions in a cart.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartSubscriptions;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartSubscriptions
 */
final class CartSubscriptionsTest extends LiteIntegrationTestCase {

	use FillsCart;

	public function test_a_one_time_cart_has_no_subscriptions(): void {
		$this->assertFalse( CartSubscriptions::has_subscriptions( WC()->cart ), 'Empty cart.' );

		$this->make_plan();
		$this->add_to_cart( null );

		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertFalse( CartSubscriptions::has_subscriptions( WC()->cart ) );
	}

	public function test_one_subscription_among_one_time_items_counts(): void {
		$plan_id = (int) $this->make_plan()->get_id();
		$this->add_to_cart( null );
		$this->add_to_cart( $plan_id );

		$this->assertCount( 2, WC()->cart->get_cart() );
		$this->assertTrue( CartSubscriptions::has_subscriptions( WC()->cart ) );
	}

	public function test_an_item_priced_as_one_time_is_no_subscription(): void {
		$deleted_plan_id = (int) $this->make_plan()->get_id();
		$this->add_to_cart( $deleted_plan_id );
		$unusable_plan_id = (int) $this->make_plan()->get_id();
		$this->add_to_cart( $unusable_plan_id );
		$this->assertTrue( CartSubscriptions::has_subscriptions( WC()->cart ) );

		$this->delete_plan( $deleted_plan_id );
		$billing_policy = [
			'period'   => 'month',
			'interval' => '1',
		];
		$this->update_plan_unvalidated( $unusable_plan_id, [ 'billing_policy' => $billing_policy ] );

		$this->assertFalse( CartSubscriptions::has_subscriptions( WC()->cart ) );
	}

	public function test_an_item_whose_plan_cannot_be_read_counts(): void {
		$this->add_to_cart( (int) $this->make_plan()->get_id() );
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );

		$this->assertTrue( CartSubscriptions::has_subscriptions( WC()->cart ), 'The shopper must see the subscription terms.' );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The failed read is logged.' );
	}

	public function test_the_plan_of_an_item_is_read_by_its_id(): void {
		$plan_id = (int) $this->make_plan()->get_id();

		$plan = CartSubscriptions::get_item_plan( [ CartPlanHooks::SELLING_PLAN_ID_KEY => $plan_id ] );

		$this->assertNotNull( $plan );
		$this->assertSame( $plan_id, (int) $plan->get_id() );
		$this->assertNull( CartSubscriptions::get_item_plan( [] ) );
	}
}
