<?php
/**
 * Integration tests for the editable subscription texts.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Texts;

use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\Texts\SubscriptionTexts;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Texts\SubscriptionTexts
 */
final class SubscriptionTextsTest extends LiteIntegrationTestCase {

	private const DISCLOSURE_OPTION = 'woocommerce_subscriptions_lite_disclosure';

	public function test_unedited_texts_are_the_defaults(): void {
		$this->assertSame( 'You can cancel any time from [my_account].', SubscriptionTexts::get( SubscriptionTexts::CANCELLATION_INSTRUCTIONS ) );
		$this->assertSame(
			"Your cart contains an automatically renewing subscription. You'll be charged the recurring amount shown automatically until the subscription ends or you cancel. [cancellation_instructions]",
			SubscriptionTexts::get( SubscriptionTexts::DISCLOSURE )
		);
		$this->assertSame( 'By selecting [order_button], you expressly agree to these charges.', SubscriptionTexts::get( SubscriptionTexts::AGREEMENT_SENTENCE ) );
		$this->assertSame( SubscriptionTexts::get_ids(), array_keys( SubscriptionTexts::get_defaults() ) );
	}

	public function test_an_edited_text_is_stored_in_its_own_option(): void {
		SubscriptionTexts::set( SubscriptionTexts::DISCLOSURE, "  It renews. <a href=\"https://example.com/refunds\">Refunds</a>\n" );

		$expected = 'It renews. <a href="https://example.com/refunds">Refunds</a>';
		$this->assertSame( $expected, SubscriptionTexts::get( SubscriptionTexts::DISCLOSURE ) );
		$this->assertSame( $expected, get_option( self::DISCLOSURE_OPTION ) );
		$this->assertSame( SubscriptionTexts::get_defaults()[ SubscriptionTexts::AGREEMENT_SENTENCE ], SubscriptionTexts::get( SubscriptionTexts::AGREEMENT_SENTENCE ) );
	}

	public function test_unsafe_html_is_removed_on_save(): void {
		SubscriptionTexts::set( SubscriptionTexts::DISCLOSURE, 'It <strong onclick="alert(1)">renews</strong>.' );

		$this->assertSame( 'It <strong>renews</strong>.', get_option( self::DISCLOSURE_OPTION ) );
	}

	/**
	 * @dataProvider provide_texts_that_restore_the_default
	 *
	 * @param string|null $text Text to save, or null for the default.
	 */
	public function test_an_empty_or_default_text_is_not_stored( ?string $text ): void {
		$default = SubscriptionTexts::get_defaults()[ SubscriptionTexts::DISCLOSURE ];
		SubscriptionTexts::set( SubscriptionTexts::DISCLOSURE, 'Edited' );

		SubscriptionTexts::set( SubscriptionTexts::DISCLOSURE, $text ?? $default );

		$this->assertFalse( get_option( self::DISCLOSURE_OPTION ) );
		$this->assertSame( $default, SubscriptionTexts::get( SubscriptionTexts::DISCLOSURE ) );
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

		SubscriptionTexts::set( SubscriptionTexts::DISCLOSURE, $default );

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

		$default = SubscriptionTexts::get_defaults()[ SubscriptionTexts::AGREEMENT_SENTENCE ];

		$this->assertStringStartsWith( 'en_US: ', $default );
		$this->assertSame( 'de_DE', determine_locale(), 'The language of the admin is restored.' );

		SubscriptionTexts::set( SubscriptionTexts::AGREEMENT_SENTENCE, $default );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_agreement_sentence' ) );
	}

	public function test_multilingual_plugins_are_told_about_every_text(): void {
		$config = simplexml_load_file( dirname( __DIR__, 3 ) . '/wpml-config.xml' );
		$names  = [];
		foreach ( $config->{'admin-texts'}->key as $key ) {
			$names[] = (string) $key['name'];
		}

		foreach ( SubscriptionTexts::get_ids() as $text_id ) {
			SubscriptionTexts::set( $text_id, 'Edited' );
		}
		$this->assertCount( count( SubscriptionTexts::get_ids() ), $names );
		foreach ( $names as $name ) {
			$this->assertSame( 'Edited', get_option( $name ), $name );
		}
	}
}
