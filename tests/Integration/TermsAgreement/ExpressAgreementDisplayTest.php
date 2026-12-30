<?php
/**
 * Integration tests for the express agreement Lite prints where gateways draw express payment
 * buttons on the classic cart, the classic checkout and the product page.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement;

use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanPicker;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\ExpressAgreementDisplay;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;
use WC_Product_Simple;
use WC_Product_Variable;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\ExpressAgreementDisplay
 */
final class ExpressAgreementDisplayTest extends LiteIntegrationTestCase {

	use FillsCart;

	public function tear_down(): void {
		unset( $GLOBALS['product'] );
		wp_dequeue_script_module( PlanPicker::MODULE_ID );
		parent::tear_down();
	}

	/**
	 * Run an action and return what it printed.
	 *
	 * @param string $hook Action hook.
	 */
	private function render_hook( string $hook ): string {
		ob_start();
		do_action( $hook );

		return (string) ob_get_clean();
	}

	/**
	 * A saved product sold on every storewide plan.
	 *
	 * @param string $product_class  Product class.
	 * @param bool   $allow_one_time Whether one-time purchase stays offered.
	 */
	private function subscribable_product( string $product_class = WC_Product_Simple::class, bool $allow_one_time = true ): WC_Product {
		$product = new $product_class();
		$product->set_name( 'Coffee Box' );
		if ( ! $product instanceof WC_Product_Variable ) {
			$product->set_regular_price( '24.00' );
		}
		$product->save();
		( new ApplicabilityStore() )->set( $product->get_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], $allow_one_time ) );

		return $product;
	}

	/**
	 * @testWith ["woocommerce_proceed_to_checkout"]
	 *           ["woocommerce_checkout_before_customer_details"]
	 *
	 * @param string $hook The hook a gateway draws its buttons on.
	 */
	public function test_the_cart_and_checkout_positions_print_the_agreement_for_a_subscription_cart( string $hook ): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		TermsAgreementTexts::set( TermsAgreementTexts::EXPRESS_AGREEMENT, 'Pay and <a href="https://example.com/terms">agree</a>. [cancellation_instructions]' );

		$html = $this->render_hook( $hook );

		$this->assertStringContainsString( '<p class="wc-subscriptions-lite-express-agreement">Pay and <a href="https://example.com/terms">agree</a>. You can cancel any time from <a href="', $html );
	}

	/**
	 * @testWith ["woocommerce_proceed_to_checkout"]
	 *           ["woocommerce_checkout_before_customer_details"]
	 *
	 * @param string $hook The hook a gateway draws its buttons on.
	 */
	public function test_a_one_time_cart_gets_no_agreement( string $hook ): void {
		$this->make_plan();
		$this->add_new_product_to_cart( null );

		$this->assertStringNotContainsString( 'wc-subscriptions-lite-express-agreement', $this->render_hook( $hook ) );
	}

	public function test_the_agreement_comes_after_the_buttons_a_gateway_draws(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		add_action(
			'woocommerce_proceed_to_checkout',
			static function (): void {
				echo '<div class="wallet-button"></div>';
			},
			21
		);

		$html = $this->render_hook( 'woocommerce_proceed_to_checkout' );

		$this->assertLessThan( strpos( $html, 'wc-subscriptions-lite-express-agreement' ), strpos( $html, 'wallet-button' ) );
	}

	public function test_the_product_page_prints_the_agreement_hidden_while_one_time_is_offered(): void {
		$this->make_plan();
		$product            = $this->subscribable_product();
		$GLOBALS['product'] = $product;
		( new PlanPicker() )->render( $product ); // Seeds the store's server state, as the form does.

		$html = $this->render_hook( 'woocommerce_after_add_to_cart_form' );

		$this->assertMatchesRegularExpression(
			'~<p\s+class="wc-subscriptions-lite-express-agreement wc-subscriptions-lite-express-agreement--product"\s+data-wp-interactive="woocommerce-subscriptions-lite/plan-picker"\s+data-wp-context="[^"]*"\s+data-wp-bind--hidden="state.isAgreementHidden"\s+hidden\s*>This is a subscription\.~',
			$html
		);
		$this->assertStringContainsString( esc_attr( '{"productId":"' . $product->get_id() . '","initiallyHidden":true}' ), $html );
	}

	public function test_the_product_page_prints_the_agreement_shown_for_a_subscribe_only_product(): void {
		$this->make_plan();
		$product            = $this->subscribable_product( WC_Product_Simple::class, false );
		$GLOBALS['product'] = $product;

		$html = $this->render_hook( 'woocommerce_after_add_to_cart_form' );

		$this->assertStringContainsString( 'data-wp-bind--hidden="state.isAgreementHidden"', $html );
		$this->assertDoesNotMatchRegularExpression( '~data-wp-bind--hidden="state.isAgreementHidden"\s+hidden~', $html );
		$this->assertStringContainsString( '"initiallyHidden":false', html_entity_decode( $html ) );
	}

	public function test_a_variable_product_starts_with_the_agreement_hidden_until_a_variation_shows(): void {
		$this->make_plan();
		$product            = $this->subscribable_product( WC_Product_Variable::class, false );
		$GLOBALS['product'] = $product;

		$html = $this->render_hook( 'woocommerce_after_add_to_cart_form' );

		$this->assertMatchesRegularExpression( '~data-wp-bind--hidden="state.isAgreementHidden"\s+hidden~', $html );
	}

	public function test_a_product_not_sold_on_a_plan_gets_no_agreement(): void {
		$this->make_plan();
		$GLOBALS['product'] = $this->make_priced_product( '20.00' );

		$this->assertSame( '', $this->render_hook( 'woocommerce_after_add_to_cart_form' ) );
	}

	public function test_block_themes_keep_the_painted_state_through_server_side_directives(): void {
		$this->make_plan();
		$product            = $this->subscribable_product();
		$GLOBALS['product'] = $product;
		( new PlanPicker() )->render( $product ); // Seeds the store's server state.

		$processed = wp_interactivity_process_directives( $this->render_hook( 'woocommerce_after_add_to_cart_form' ) );

		$this->assertMatchesRegularExpression( '~<p[^>]*\shidden[^>]*>This is a subscription~', $processed, 'The server-side processor keeps `hidden`.' );
	}
}
