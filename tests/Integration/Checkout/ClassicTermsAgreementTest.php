<?php
/**
 * Integration tests for the subscription terms in the classic checkout.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\ClassicTermsAgreement;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementCheckboxSetting;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DOMDocument;
use DOMXPath;

/**
 * The part of the checkout with the order button is rendered by WooCommerce, through the hooks
 * that Bootstrap registers.
 *
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ClassicTermsAgreement
 */
final class ClassicTermsAgreementTest extends LiteIntegrationTestCase {

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-classic-checkout';

	use FillsCart;

	/**
	 * Render the payment methods and the order button.
	 */
	private function render_payment(): string {
		ob_start();
		woocommerce_checkout_payment();

		return (string) ob_get_clean();
	}

	/**
	 * Render the payment methods and the order button with a theme's copy of the template.
	 *
	 * @param string $content Content of the copy.
	 */
	private function render_payment_with_theme_copy( string $content ): string {
		$override = get_temp_dir() . 'wcsl-terms-agreement-override.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test file in the temp dir.
		file_put_contents( $override, $content );
		add_filter(
			'wc_get_template',
			static function ( string $located, string $template_name ) use ( $override ): string {
				return ClassicTermsAgreement::TEMPLATE === $template_name ? $override : $located;
			},
			10,
			2
		);

		$html = $this->render_payment();
		wp_delete_file( $override );

		return $html;
	}

	public function test_the_texts_are_right_above_the_order_button(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'It <strong>renews</strong>.' );

		$this->assertMatchesRegularExpression(
			'~<div class="wc-subscriptions-lite-terms-agreement">\s*<p>It <strong>renews</strong>\.</p>'
			. '\s*<p>By selecting <span class="wc-subscriptions-lite-order-button-label">Place order</span>, you expressly agree to these charges\.</p>\s*</div>'
			. '\s*<button type="submit"[^>]* id="place_order"~',
			$this->render_payment()
		);
	}

	public function test_a_free_first_order_has_the_texts(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id(), '0' );

		$this->assertFalse( WC()->cart->needs_payment() );
		$this->assertStringContainsString( 'wc-subscriptions-lite-terms-agreement', $this->render_payment() );
	}

	public function test_an_item_whose_plan_cannot_be_read_has_the_texts(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		$this->capture_log();
		$this->fail_every_query( self::plan_read() );

		$this->assertStringContainsString( 'wc-subscriptions-lite-terms-agreement', $this->render_payment() );
	}

	public function test_a_one_time_cart_has_no_texts(): void {
		$this->make_plan();
		$this->add_new_product_to_cart( null );

		$html = $this->render_payment();

		$this->assertStringContainsString( 'id="place_order"', $html );
		$this->assertStringNotContainsString( 'wc-subscriptions-lite-terms-agreement', $html );
	}

	public function test_the_label_is_the_filtered_one_as_plain_text(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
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
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, '[order_button] starts a subscription.' );

		$this->assertStringContainsString(
			'<p><span class="wc-subscriptions-lite-order-button-label">Place order</span> starts a subscription.</p>',
			$this->render_payment()
		);
	}

	public function test_a_theme_can_override_the_template(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$html = $this->render_payment_with_theme_copy( '<p>OVERRIDDEN <?php echo $disclosure . "|" . $agreement_sentence; ?></p>' );

		$this->assertMatchesRegularExpression( '~<p>OVERRIDDEN [^|]+\|By selecting <span class="wc-subscriptions-lite-order-button-label">Place order</span>, you expressly agree~', $html );
		$this->assertStringNotContainsString( 'class="wc-subscriptions-lite-terms-agreement"', $html );
	}

	/**
	 * @testWith ["20.00"]
	 *           ["0"]
	 *
	 * @param string $price Price of the product.
	 */
	public function test_with_the_setting_on_a_required_box_without_a_tick_replaces_the_sentence( string $price ): void {
		AgreementCheckboxSetting::set_enabled( true );
		$this->add_new_product_to_cart( $this->make_plan()->get_id(), $price );
		TermsAgreementTexts::set( TermsAgreementTexts::AGREEMENT_CHECKBOX_LABEL, 'I agree to the <a href="https://example.com/terms">terms</a>: [order_button].' );

		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'It renews.' );

		$document = new DOMDocument();
		$document->loadHTML( $this->render_payment(), LIBXML_NOERROR );
		$xpath = new DOMXPath( $document );
		$terms = $xpath->query( '//div[@class="wc-subscriptions-lite-terms-agreement"]' )->item( 0 );

		// The hidden 0 first, so the box replaces it when it is ticked.
		[ $hidden, $checkbox ] = iterator_to_array( $xpath->query( './/input[@name="_wcsl_agreement_checkbox"]', $terms ) );
		$this->assertSame( [ 'hidden', '0' ], [ $hidden->getAttribute( 'type' ), $hidden->getAttribute( 'value' ) ] );
		$this->assertSame( [ 'checkbox', '1' ], [ $checkbox->getAttribute( 'type' ), $checkbox->getAttribute( 'value' ) ] );
		$this->assertSame( 'woocommerce_subscriptions_lite_agreement_checkbox', $checkbox->getAttribute( 'id' ) );
		$this->assertSame( 'true', $checkbox->getAttribute( 'aria-required' ) );
		$this->assertFalse( $checkbox->hasAttribute( 'checked' ) );

		$label = $xpath->query( 'ancestor::label', $checkbox )->item( 0 );
		$this->assertStringContainsString( 'I agree to the terms: Place order.', $xpath->evaluate( 'string(.)', $label ) );
		$this->assertSame( 'Place order', $xpath->evaluate( 'string(.//span[@class="wc-subscriptions-lite-order-button-label"])', $label ), 'The script updates the button name in this element.' );
		$this->assertSame( 'https://example.com/terms', $xpath->query( './/a', $label )->item( 0 )->getAttribute( 'href' ) );
		$this->assertStringStartsWith( 'It renews.', trim( $xpath->evaluate( 'string(.)', $terms ) ) );
		$this->assertStringNotContainsString( 'you expressly agree', $xpath->evaluate( 'string(.)', $terms ) );
	}

	public function test_with_the_setting_off_there_is_no_box(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$html = $this->render_payment();

		$this->assertStringContainsString( 'you expressly agree', $html );
		$this->assertStringNotContainsString( '_wcsl_agreement_checkbox', $html );
	}

	public function test_a_one_time_cart_has_no_box_with_the_setting_on(): void {
		AgreementCheckboxSetting::set_enabled( true );
		$this->make_plan();
		$this->add_new_product_to_cart( null );

		$this->assertStringNotContainsString( '_wcsl_agreement_checkbox', $this->render_payment() );
	}

	public function test_an_older_theme_copy_shows_the_sentence_with_the_setting_on(): void {
		AgreementCheckboxSetting::set_enabled( true );
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$html = $this->render_payment_with_theme_copy( '<p><?php echo $disclosure; ?></p><p><?php echo $agreement_sentence; ?></p>' );

		$this->assertStringContainsString( 'you expressly agree', $html );
		$this->assertStringNotContainsString( '_wcsl_agreement_checkbox', $html );
	}

	public function test_the_script_loads_with_the_order_button_whatever_the_cart_holds(): void {
		wp_dequeue_script( self::SCRIPT_HANDLE );

		$this->render_payment();

		$this->assertTrue( wp_script_is( self::SCRIPT_HANDLE ) );
		$this->assertContains( 'jquery', wp_scripts()->registered[ self::SCRIPT_HANDLE ]->deps );
	}
}
