<?php
/**
 * Integration tests for the subscription terms in the classic checkout.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * The part of the checkout with the order button is rendered by WooCommerce, through the hooks
 * that Bootstrap registers.
 *
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ClassicTermsAgreement
 */
final class ClassicTermsAgreementTest extends LiteIntegrationTestCase {

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-classic-checkout';

	use FillsCart {
		tear_down as private clear_cart;
	}

	/**
	 * Clear the cart and the script queue between tests.
	 */
	public function tear_down(): void {
		wp_dequeue_script( self::SCRIPT_HANDLE );
		$this->clear_cart();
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
		$this->add_to_cart( $this->make_plan()->get_id() );
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'It <strong>renews</strong>.' );

		$this->assertMatchesRegularExpression(
			'~<div class="wc-subscriptions-lite-terms-agreement">\s*<p>It <strong>renews</strong>\.</p>'
			. '\s*<p>By selecting <span class="wc-subscriptions-lite-order-button-label">Place order</span>, you expressly agree to these charges\.</p>\s*</div>'
			. '\s*<button type="submit"[^>]* id="place_order"~',
			$this->render_payment()
		);
	}

	public function test_a_free_first_order_has_the_texts(): void {
		$this->add_to_cart( $this->make_plan()->get_id(), '0' );

		$this->assertFalse( WC()->cart->needs_payment() );
		$this->assertStringContainsString( 'wc-subscriptions-lite-terms-agreement', $this->render_payment() );
	}

	public function test_an_item_whose_plan_cannot_be_read_has_the_texts(): void {
		$this->add_to_cart( $this->make_plan()->get_id() );
		$this->capture_log();
		$this->fail_every_query( self::plan_read() );

		$this->assertStringContainsString( 'wc-subscriptions-lite-terms-agreement', $this->render_payment() );
	}

	public function test_a_one_time_cart_has_no_texts(): void {
		$this->make_plan();
		$this->add_to_cart( null );

		$html = $this->render_payment();

		$this->assertStringContainsString( 'id="place_order"', $html );
		$this->assertStringNotContainsString( 'wc-subscriptions-lite-terms-agreement', $html );
	}

	public function test_the_label_is_the_filtered_one_as_plain_text(): void {
		$this->add_to_cart( $this->make_plan()->get_id() );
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

	public function test_the_disclosure_names_the_button_too(): void {
		$this->add_to_cart( $this->make_plan()->get_id() );
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, '[order_button] starts a subscription.' );

		$this->assertStringContainsString(
			'<p><span class="wc-subscriptions-lite-order-button-label">Place order</span> starts a subscription.</p>',
			$this->render_payment()
		);
	}

	public function test_the_script_loads_with_the_order_button_whatever_the_cart_holds(): void {
		$this->assertFalse( wp_script_is( self::SCRIPT_HANDLE ) );

		$this->render_payment();

		$this->assertTrue( wp_script_is( self::SCRIPT_HANDLE ) );
		$this->assertContains( 'jquery', wp_scripts()->registered[ self::SCRIPT_HANDLE ]->deps );
	}
}
