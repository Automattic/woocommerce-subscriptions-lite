<?php
/**
 * Integration tests for subscription texts ready to print.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement;

use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer
 */
final class TermsAgreementTextRendererTest extends LiteIntegrationTestCase {

	/**
	 * Create a page and set it as one of WooCommerce's pages.
	 *
	 * @param string $option Option with the page's id.
	 * @param string $title  Page title.
	 */
	private function set_page( string $option, string $title ): string {
		$page_id = self::factory()->post->create(
			[
				'post_type'  => 'page',
				'post_title' => $title,
			]
		);
		update_option( $option, $page_id );

		return (string) get_permalink( $page_id );
	}

	/**
	 * Save a disclosure and get it ready to print.
	 *
	 * @param string $text Disclosure.
	 */
	private function render_disclosure( string $text ): string {
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, $text );

		return TermsAgreementTextRenderer::get_html( TermsAgreementTexts::DISCLOSURE );
	}

	public function test_the_default_texts_are_ready_to_print(): void {
		$this->set_page( 'woocommerce_myaccount_page_id', 'My account' );
		// Cleaning writes the escaped ampersand of a plain permalink its own way.
		$url          = wp_kses_post( esc_url( wc_get_account_endpoint_url( 'subscriptions-lite' ) ) );
		$instructions = 'You can cancel any time from <a href="' . $url . '">your account</a>.';

		$this->assertStringContainsString( 'subscriptions-lite', $url );
		$this->assertSame( $instructions, TermsAgreementTextRenderer::get_html( TermsAgreementTexts::CANCELLATION_INSTRUCTIONS ) );
		$this->assertStringEndsWith( 'or you cancel. ' . $instructions, TermsAgreementTextRenderer::get_html( TermsAgreementTexts::DISCLOSURE ) );
		$this->assertSame(
			'By selecting [order_button], you expressly agree to these charges.',
			TermsAgreementTextRenderer::get_html( TermsAgreementTexts::AGREEMENT_SENTENCE )
		);
	}

	public function test_store_links_are_filled_in(): void {
		$terms   = $this->set_page( 'woocommerce_terms_page_id', 'Terms' );
		$privacy = $this->set_page( 'wp_page_for_privacy_policy', 'Privacy' );
		update_option( 'woocommerce_email_from_address', 'shop@example.com' );

		$html = $this->render_disclosure( '[terms] | [privacy_policy] | [store_email]' );

		$this->assertStringContainsString( 'href="' . esc_url( $terms ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $privacy ) . '"', $html );
		$this->assertStringEndsWith( '| <a href="mailto:shop@example.com">shop@example.com</a>', $html );
	}

	public function test_missing_pages_leave_words_without_a_link(): void {
		update_option( 'woocommerce_myaccount_page_id', 0 );
		update_option( 'woocommerce_terms_page_id', 0 );
		update_option( 'woocommerce_email_from_address', '' );

		$this->assertSame( 'your account, terms and conditions, .', $this->render_disclosure( '[my_account], [terms], [store_email].' ) );
	}

	public function test_the_cancellation_instructions_do_not_contain_themselves(): void {
		TermsAgreementTexts::set( TermsAgreementTexts::CANCELLATION_INSTRUCTIONS, 'Email us. [cancellation_instructions]' );

		$this->assertSame( 'Email us. [cancellation_instructions]', TermsAgreementTextRenderer::get_html( TermsAgreementTexts::CANCELLATION_INSTRUCTIONS ) );
		$this->assertSame( 'Renews. Email us. [cancellation_instructions]', $this->render_disclosure( 'Renews. [cancellation_instructions]' ) );
	}

	public function test_other_words_in_square_brackets_stay_as_written(): void {
		$this->assertSame( '[gallery] [Terms] [order_button]', $this->render_disclosure( '[gallery] [Terms] [order_button]' ) );
	}

	public function test_the_link_words_are_in_the_language_of_the_store(): void {
		wp_set_current_user(
			self::factory()->user->create(
				[
					'role'   => 'administrator',
					'locale' => 'de_DE',
				]
			)
		);
		set_current_screen( 'dashboard' );
		add_filter(
			'gettext_woocommerce-subscriptions-lite',
			static function ( string $translation ): string {
				return determine_locale() . ' ' . $translation;
			}
		);
		$this->assertSame( 'de_DE', determine_locale(), 'The admin uses another language.' );

		$this->assertStringContainsString( 'en_US your account', $this->render_disclosure( '[my_account]' ) );
		$this->assertSame( 'de_DE', determine_locale(), 'The language of the admin is restored.' );
	}

	public function test_unsafe_html_in_a_stored_text_is_not_printed(): void {
		update_option( 'woocommerce_subscriptions_lite_disclosure', 'Renews.<img src="x" onerror="alert(1)">' );

		$this->assertSame( 'Renews.<img src="x">', TermsAgreementTextRenderer::get_html( TermsAgreementTexts::DISCLOSURE ) );
	}
}
