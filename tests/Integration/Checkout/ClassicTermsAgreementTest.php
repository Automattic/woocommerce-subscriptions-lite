<?php
/**
 * Integration tests for the subscription terms in the classic checkout.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * The part of the checkout with the order button is rendered by WooCommerce, through the hooks
 * that Bootstrap registers.
 *
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ClassicTermsAgreement
 */
final class ClassicTermsAgreementTest extends LiteIntegrationTestCase {

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-classic-checkout';

	/**
	 * Start each test from an initialized, empty cart.
	 */
	public function set_up(): void {
		parent::set_up();
		wc_load_cart();
		WC()->cart->empty_cart();
	}

	/**
	 * Clear the cart, the request and the script queue between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
		wp_dequeue_script( self::SCRIPT_HANDLE );
		wp_deregister_script( self::SCRIPT_HANDLE );
		parent::tear_down();
	}

	/**
	 * Add a product to the cart.
	 *
	 * @param bool   $is_subscription Whether to buy it on a plan.
	 * @param string $price           Price.
	 */
	private function add_to_cart( bool $is_subscription, string $price = '20.00' ): void {
		$plan_id    = (int) $this->make_plan()->get_id();
		$product_id = $this->make_priced_product( $price )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = $is_subscription ? (string) $plan_id : '';
		WC()->cart->add_to_cart( $product_id );
	}

	/**
	 * Render the payment methods and the order button.
	 */
	private function render_payment(): string {
		ob_start();
		woocommerce_checkout_payment();

		return (string) ob_get_clean();
	}

	public function test_the_texts_are_right_above_the_order_button(): void {
		$this->add_to_cart( true );
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'It <strong>renews</strong>.' );

		$this->assertMatchesRegularExpression(
			'~<div class="wc-subscriptions-lite-terms-agreement"><p>It <strong>renews</strong>\.</p>'
			. '<p>By selecting <span class="wc-subscriptions-lite-order-button-label">Place order</span>, you expressly agree to these charges\.</p></div>'
			. '\s*<button type="submit"[^>]* id="place_order"~',
			$this->render_payment()
		);
	}

	public function test_a_free_first_order_has_the_texts(): void {
		$this->add_to_cart( true, '0' );

		$this->assertFalse( WC()->cart->needs_payment() );
		$this->assertStringContainsString( 'wc-subscriptions-lite-terms-agreement', $this->render_payment() );
	}

	public function test_a_one_time_cart_has_no_texts(): void {
		$this->add_to_cart( false );

		$html = $this->render_payment();

		$this->assertStringContainsString( 'id="place_order"', $html );
		$this->assertStringNotContainsString( 'wc-subscriptions-lite-terms-agreement', $html );
	}

	public function test_the_label_is_the_filtered_one_as_plain_text(): void {
		$this->add_to_cart( true );
		add_filter(
			'woocommerce_order_button_text',
			static function (): string {
				return 'Pay <b>now</b> [terms]';
			}
		);

		$this->assertStringContainsString(
			'By selecting <span class="wc-subscriptions-lite-order-button-label">Pay &lt;b&gt;now&lt;/b&gt; [terms]</span>,',
			$this->render_payment()
		);
	}

	public function test_the_script_loads_with_the_checkout_form_whatever_the_cart_holds(): void {
		$this->assertFalse( wp_script_is( self::SCRIPT_HANDLE ) );

		// WooCommerce's own callbacks print the login and coupon forms.
		ob_start();
		do_action( 'woocommerce_before_checkout_form', WC()->checkout() );
		ob_end_clean();

		$this->assertTrue( wp_script_is( self::SCRIPT_HANDLE ) );
		$this->assertContains( 'jquery', wp_scripts()->registered[ self::SCRIPT_HANDLE ]->deps );
	}
}
