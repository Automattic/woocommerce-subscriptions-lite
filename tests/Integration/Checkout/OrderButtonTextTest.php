<?php
/**
 * Integration tests for the merchant's text on the order button.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks\TermsAgreementBlock;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * The classic button is rendered by WooCommerce, through the hooks that Bootstrap registers. The
 * block checkout gets the text as script data.
 *
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderButtonText
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks\TermsAgreementBlock
 */
final class OrderButtonTextTest extends LiteIntegrationTestCase {

	use FillsCart {
		set_up as private set_up_cart;
	}

	public function set_up(): void {
		$this->set_up_cart();
		// A country plugin's label.
		add_filter(
			'woocommerce_order_button_text',
			static function (): string {
				return 'Store label';
			},
			9999
		);
	}

	/**
	 * Render the payment methods and the order button of the classic checkout.
	 */
	private function render_payment(): string {
		ob_start();
		woocommerce_checkout_payment();

		return (string) ob_get_clean();
	}

	/**
	 * Get the text that the block checkout's script receives.
	 */
	private function get_block_text(): string {
		return ( new TermsAgreementBlock() )->get_script_data()['order_button_text'];
	}

	public function test_a_subscription_cart_shows_the_merchant_s_text(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		TermsAgreementTexts::set( TermsAgreementTexts::ORDER_BUTTON_TEXT, 'Buy now & pay' );

		$html = $this->render_payment();

		$this->assertMatchesRegularExpression( '~ id="place_order"[^>]*>Buy now &amp; pay</button>~', $html );
		$this->assertStringContainsString( 'By selecting <span class="wc-subscriptions-lite-order-button-label">Buy now &amp; pay</span>,', $html );
		$this->assertSame( 'Buy now & pay', $this->get_block_text() );
	}

	public function test_an_empty_setting_keeps_the_store_s_label(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$this->assertMatchesRegularExpression( '~ id="place_order"[^>]*>Store label</button>~', $this->render_payment() );
		$this->assertSame( '', $this->get_block_text() );
	}

	public function test_a_one_time_cart_keeps_the_store_s_label(): void {
		$this->make_plan();
		$this->add_new_product_to_cart( null );
		TermsAgreementTexts::set( TermsAgreementTexts::ORDER_BUTTON_TEXT, 'Buy now' );

		$this->assertMatchesRegularExpression( '~ id="place_order"[^>]*>Store label</button>~', $this->render_payment() );
		$this->assertSame( '', $this->get_block_text() );
	}
}
