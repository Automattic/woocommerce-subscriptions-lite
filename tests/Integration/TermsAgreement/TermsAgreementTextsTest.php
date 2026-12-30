<?php
/**
 * Integration tests for the editable subscription texts.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement;

use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts
 */
final class TermsAgreementTextsTest extends LiteIntegrationTestCase {

	private const DISCLOSURE_OPTION = 'woocommerce_subscriptions_lite_disclosure';

	public function test_unedited_texts_are_the_defaults(): void {
		$this->assertSame( 'You can cancel any time from [my_account].', TermsAgreementTexts::get( TermsAgreementTexts::CANCELLATION_INSTRUCTIONS ) );
		$this->assertSame(
			"Your cart contains an automatically renewing subscription. You'll be charged the recurring amount shown automatically until the subscription ends or you cancel. [cancellation_instructions]",
			TermsAgreementTexts::get( TermsAgreementTexts::DISCLOSURE )
		);
		$this->assertSame( 'By selecting [order_button], you expressly agree to these charges.', TermsAgreementTexts::get( TermsAgreementTexts::AGREEMENT_SENTENCE ) );
		$this->assertSame( 'I agree to be charged the recurring amount shown automatically until I cancel.', TermsAgreementTexts::get( TermsAgreementTexts::AGREEMENT_CHECKBOX_LABEL ) );
		$this->assertSame( 'Renews automatically. Cancel anytime.', TermsAgreementTexts::get( TermsAgreementTexts::RENEWAL_LINE ) );
		$this->assertSame( '', TermsAgreementTexts::get( TermsAgreementTexts::ORDER_BUTTON_TEXT ) );
		$this->assertSame( TermsAgreementTexts::get_ids(), array_keys( TermsAgreementTexts::get_defaults() ) );
	}

	public function test_an_edited_text_is_stored_in_its_own_option(): void {
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, "  It renews. <a href=\"https://example.com/refunds\">Refunds</a>\n" );

		$expected = 'It renews. <a href="https://example.com/refunds">Refunds</a>';
		$this->assertSame( $expected, TermsAgreementTexts::get( TermsAgreementTexts::DISCLOSURE ) );
		$this->assertSame( $expected, get_option( self::DISCLOSURE_OPTION ) );
		$this->assertSame( TermsAgreementTexts::get_defaults()[ TermsAgreementTexts::AGREEMENT_SENTENCE ], TermsAgreementTexts::get( TermsAgreementTexts::AGREEMENT_SENTENCE ) );
	}

	public function test_unsafe_html_is_removed_on_save(): void {
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'It <strong onclick="alert(1)">renews</strong>.' );

		$this->assertSame( 'It <strong>renews</strong>.', get_option( self::DISCLOSURE_OPTION ) );
	}

	/**
	 * @testWith [" Buy <strong>now</strong> & pay ", "Buy now & pay"]
	 *           ["<3 Subscribe & \"pay\"", "<3 Subscribe & \"pay\""]
	 *           ["%20 off, pay now", "%20 off, pay now"]
	 *
	 * @param string $text     Text to save.
	 * @param string $expected Text on the button.
	 */
	public function test_the_order_button_text_is_plain_text( string $text, string $expected ): void {
		TermsAgreementTexts::set( TermsAgreementTexts::ORDER_BUTTON_TEXT, $text );

		$this->assertSame( $expected, TermsAgreementTexts::get( TermsAgreementTexts::ORDER_BUTTON_TEXT ) );
	}

	/**
	 * @dataProvider provide_texts_that_restore_the_default
	 *
	 * @param string|null $text Text to save, or null for the default.
	 */
	public function test_an_empty_or_default_text_is_not_stored( ?string $text ): void {
		$default = TermsAgreementTexts::get_defaults()[ TermsAgreementTexts::DISCLOSURE ];
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'Edited' );

		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, $text ?? $default );

		$this->assertFalse( get_option( self::DISCLOSURE_OPTION ) );
		$this->assertSame( $default, TermsAgreementTexts::get( TermsAgreementTexts::DISCLOSURE ) );
	}

	/**
	 * @return array<string,array{0:string|null}>
	 */
	public function provide_texts_that_restore_the_default(): array {
		return [
			'empty'           => [ '' ],
			'only spaces'     => [ " \n " ],
			'only a bad tag'  => [ '<iframe src="https://example.com"></iframe>' ],
			'default wording' => [ null ],
		];
	}

	public function test_a_default_that_cleaning_changes_is_still_recognized(): void {
		$default = 'Terms & conditions apply.';
		add_filter(
			'gettext_woocommerce-subscriptions-lite',
			static function () use ( $default ): string {
				return $default;
			}
		);

		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, $default );

		$this->assertFalse( get_option( self::DISCLOSURE_OPTION ) );
	}

	public function test_defaults_use_the_language_of_the_store_and_not_of_the_admin(): void {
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
				return determine_locale() . ': ' . $translation;
			}
		);
		$this->assertSame( 'de_DE', determine_locale(), 'The admin uses another language.' );

		$default = TermsAgreementTexts::get_defaults()[ TermsAgreementTexts::AGREEMENT_SENTENCE ];

		$this->assertStringStartsWith( 'en_US: ', $default );
		$this->assertSame( 'de_DE', determine_locale(), 'The language of the admin is restored.' );

		TermsAgreementTexts::set( TermsAgreementTexts::AGREEMENT_SENTENCE, $default );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_agreement_sentence' ) );
	}

	public function test_multilingual_plugins_are_told_about_every_text(): void {
		$config = simplexml_load_file( dirname( __DIR__, 3 ) . '/wpml-config.xml' );
		$names  = [];
		foreach ( $config->{'admin-texts'}->key as $key ) {
			$names[] = (string) $key['name'];
		}

		foreach ( TermsAgreementTexts::get_ids() as $text_id ) {
			TermsAgreementTexts::set( $text_id, 'Edited' );
		}
		$this->assertCount( count( TermsAgreementTexts::get_ids() ), $names );
		foreach ( $names as $name ) {
			$this->assertSame( 'Edited', get_option( $name ), $name );
		}
	}
}
