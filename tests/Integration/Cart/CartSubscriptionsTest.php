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
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartSubscriptions
 */
final class CartSubscriptionsTest extends LiteIntegrationTestCase {

	/**
	 * Start each test from an initialized, empty cart.
	 */
	public function set_up(): void {
		parent::set_up();
		wc_load_cart();
		WC()->cart->empty_cart();
	}

	/**
	 * Empty the cart between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
		parent::tear_down();
	}

	/**
	 * Add a new product to the cart.
	 *
	 * @param int|null $plan_id Plan, or null for a one-time purchase.
	 */
	private function add_to_cart( ?int $plan_id ): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = null === $plan_id ? '' : (string) $plan_id;
		WC()->cart->add_to_cart( $product_id );
	}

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

	public function test_an_unreadable_plan_does_not_hide_the_next_subscription(): void {
		$plan_id = (int) $this->make_plan()->get_id();
		$this->add_to_cart( $plan_id );
		$this->add_to_cart( $plan_id );
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );

		$this->assertTrue( CartSubscriptions::has_subscriptions( WC()->cart ) );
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
