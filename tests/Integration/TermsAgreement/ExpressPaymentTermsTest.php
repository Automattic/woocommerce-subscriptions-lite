<?php
/**
 * Integration tests for the subscription terms Lite gives gateways that draw express payment
 * buttons, and for whether a button may be drawn.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement;

use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringSummary;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\ExpressPaymentTerms;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product_External;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\ExpressPaymentTerms
 */
final class ExpressPaymentTermsTest extends LiteIntegrationTestCase {

	use FillsCart;

	public function test_a_cart_without_a_subscription_has_no_terms(): void {
		$this->make_plan();
		$this->add_new_product_to_cart( null );

		$this->assertNull( ExpressPaymentTerms::for_cart( WC()->cart ) );
		$this->assertNull( ExpressPaymentTerms::for_cart(), 'The current cart by default.' );
	}

	public function test_a_cart_with_a_subscription_gives_the_agreement_and_the_figures_in_one_shape(): void {
		$this->add_new_product_to_cart( $this->make_plan( 'month', 1, 12 )->get_id(), '20.00' );
		WC()->cart->calculate_totals();
		$summary = RecurringSummary::from_cart( WC()->cart );

		$terms = ExpressPaymentTerms::for_cart();

		$this->assertNotNull( $terms );
		$this->assertSame(
			[ 'agreement_html', 'agreement_text', 'recurring_total', 'currency', 'period', 'interval', 'first_renewal_gmt', 'max_cycles', 'final_payment_gmt', 'management_url' ],
			array_keys( $terms )
		);
		$this->assertStringStartsWith( 'By continuing with your payment, you agree to the future charges shown on this page. You can cancel any time from <a href="', $terms['agreement_html'] );
		$this->assertSame( 'By continuing with your payment, you agree to the future charges shown on this page. You can cancel any time from your account.', $terms['agreement_text'] );
		$this->assertSame( '20.00', $terms['recurring_total'] );
		$this->assertSame( 'USD', $terms['currency'] );
		$this->assertSame( 'month', $terms['period'] );
		$this->assertSame( 1, $terms['interval'] );
		$this->assertSame( $summary->get_first_renewal()->format( 'Y-m-d H:i:s' ), $terms['first_renewal_gmt'] );
		$this->assertSame( 12, $terms['max_cycles'] );
		$this->assertSame( $summary->get_final_payment()->format( 'Y-m-d H:i:s' ), $terms['final_payment_gmt'] );
		$this->assertSame( wc_get_account_endpoint_url( 'subscriptions-lite' ), $terms['management_url'] );
	}

	public function test_a_subscription_without_an_end_has_no_final_payment(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$terms = ExpressPaymentTerms::for_cart();

		$this->assertNull( $terms['max_cycles'] );
		$this->assertNull( $terms['final_payment_gmt'] );
	}

	public function test_the_agreement_is_the_merchants_text(): void {
		TermsAgreementTexts::set( TermsAgreementTexts::EXPRESS_AGREEMENT, 'Pay and <a href="https://example.com/terms">agree</a>. [cancellation_instructions]' );
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$terms = ExpressPaymentTerms::for_cart();

		$this->assertStringStartsWith( 'Pay and <a href="https://example.com/terms">agree</a>. You can cancel any time from <a href="', $terms['agreement_html'] );
		$this->assertSame( 'Pay and agree. You can cancel any time from your account.', $terms['agreement_text'] );
	}

	public function test_a_product_sold_on_a_plan_gives_the_product_page_agreement(): void {
		[ $product_id ] = $this->make_product_on_plan();

		$terms = ExpressPaymentTerms::for_product( wc_get_product( $product_id ) );

		$this->assertSame( [ 'agreement_html', 'agreement_text', 'management_url' ], array_keys( $terms ) );
		$this->assertStringStartsWith( 'This is a subscription. By continuing with your payment, you agree to be charged the price shown on this page, at the frequency shown, until you cancel.', $terms['agreement_text'] );
		$this->assertSame( wc_get_account_endpoint_url( 'subscriptions-lite' ), $terms['management_url'] );
	}

	public function test_a_product_not_sold_on_a_plan_has_no_terms(): void {
		$this->make_plan();
		$one_time = $this->make_priced_product( '20.00' );
		$external = new WC_Product_External();
		$external->set_name( 'Affiliate Gadget' );
		$external->save();

		$this->assertNull( ExpressPaymentTerms::for_product( $one_time ) );
		$this->assertNull( ExpressPaymentTerms::for_product( $external ) );
	}

	public function test_a_product_whose_plans_cannot_be_read_has_no_terms_and_is_logged(): void {
		[ $product_id ] = $this->make_product_on_plan();
		$product        = wc_get_product( $product_id );
		$this->capture_log();
		$this->fail_every_query( self::plan_read() );

		$this->assertNull( ExpressPaymentTerms::for_product( $product ) );
		$this->assertTrue( $this->has_logged( 'ExpressPaymentTerms: failed to read the plans of product ' . $product_id ) );
	}

	public function test_a_button_may_be_drawn_where_lite_prints_the_agreement_and_not_in_a_block_that_hides_it(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		foreach ( [ ExpressPaymentTerms::LOCATION_PRODUCT, ExpressPaymentTerms::LOCATION_CART, ExpressPaymentTerms::LOCATION_CHECKOUT ] as $location ) {
			$this->assertTrue( ExpressPaymentTerms::can_offer_button( $location, 'wallet' ), $location );
		}
		foreach ( [ ExpressPaymentTerms::LOCATION_CART_BLOCK, ExpressPaymentTerms::LOCATION_CHECKOUT_BLOCK ] as $location ) {
			$this->assertFalse( ExpressPaymentTerms::can_offer_button( $location, 'wallet' ), $location );
		}
		$this->assertFalse( ExpressPaymentTerms::can_offer_button( 'mini-cart', 'wallet' ), 'An unknown location has no spot for the agreement.' );
	}

	public function test_a_button_may_be_drawn_in_the_blocks_for_a_one_time_cart_or_when_the_area_is_shown_by_a_filter(): void {
		$this->make_plan();
		$this->add_new_product_to_cart( null );
		$this->assertTrue( ExpressPaymentTerms::can_offer_button( ExpressPaymentTerms::LOCATION_CHECKOUT_BLOCK, 'wallet' ) );

		WC()->cart->empty_cart();
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		add_filter( 'woocommerce_subscriptions_lite_hide_express_payment_block', '__return_false' );

		$this->assertTrue( ExpressPaymentTerms::can_offer_button( ExpressPaymentTerms::LOCATION_CART_BLOCK, 'wallet' ) );
	}
}
