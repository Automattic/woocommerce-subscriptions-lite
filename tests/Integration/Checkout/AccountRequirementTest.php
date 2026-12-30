<?php
/**
 * Integration tests for the subscription account requirement.
 *
 * The filter is exercised against the real WooCommerce cart: a real applicable
 * product added with a plan (as the PDP submit carries it) drives the
 * "cart holds a plan" branch, so the test sees exactly what checkout sees.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\AccountRequirement;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\AccountRequirement
 */
final class AccountRequirementTest extends LiteIntegrationTestCase {

	use FillsCart;

	public function test_requires_an_account_for_a_guest_with_a_plan_in_the_cart(): void {
		wp_set_current_user( 0 );
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$this->assertTrue( ( new AccountRequirement() )->require_account_for_subscriptions( false ) );
	}

	public function test_leaves_the_setting_unchanged_for_a_logged_in_customer(): void {
		wp_set_current_user( $this->create_customer() );
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$this->assertFalse( ( new AccountRequirement() )->require_account_for_subscriptions( false ) );
	}

	public function test_leaves_the_setting_unchanged_for_a_guest_without_a_plan(): void {
		wp_set_current_user( 0 );
		$this->make_plan();
		$this->add_new_product_to_cart( null ); // One-time add.

		$this->assertFalse( ( new AccountRequirement() )->require_account_for_subscriptions( false ) );
	}

	public function test_preserves_an_already_required_registration(): void {
		wp_set_current_user( 0 ); // Guest, empty cart - not our concern.

		$this->assertTrue( ( new AccountRequirement() )->require_account_for_subscriptions( true ) );
	}

	/**
	 * What prints above the account fields of the classic checkout.
	 */
	private static function get_account_fields_text(): string {
		ob_start();
		do_action( 'woocommerce_before_checkout_registration_form', WC()->checkout() );

		return self::as_text( (string) ob_get_clean() );
	}

	public function test_tells_a_guest_with_a_plan_why_an_account_is_needed(): void {
		wp_set_current_user( 0 );
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$this->assertSame( 'You need an account to manage your subscription.', self::get_account_fields_text() );
	}

	public function test_says_nothing_to_a_guest_without_a_plan(): void {
		wp_set_current_user( 0 );
		$this->add_new_product_to_cart( null );

		$this->assertSame( '', self::get_account_fields_text() );
	}

	public function test_the_bootstrap_bound_filter_forces_registration_for_a_guest_plan_cart(): void {
		wp_set_current_user( 0 );
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		// Drive the real WooCommerce filter, proving the class is wired end to end.
		$this->assertTrue( apply_filters( 'woocommerce_checkout_registration_required', false ) );
	}
}
