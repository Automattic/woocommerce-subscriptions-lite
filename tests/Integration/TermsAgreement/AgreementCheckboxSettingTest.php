<?php
/**
 * Integration tests for the agreement checkbox setting.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement;

use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementCheckboxSetting;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementCheckboxSetting
 */
final class AgreementCheckboxSettingTest extends LiteIntegrationTestCase {

	private const OPTION = 'woocommerce_subscriptions_lite_agreement_checkbox';

	public function test_it_is_off_until_a_merchant_turns_it_on(): void {
		delete_option( self::OPTION );

		$this->assertFalse( AgreementCheckboxSetting::is_enabled() );
	}

	public function test_it_is_stored_as_yes_or_no_and_not_autoloaded(): void {
		AgreementCheckboxSetting::set_enabled( true );

		$this->assertSame( 'yes', get_option( self::OPTION ) );
		$this->assertTrue( AgreementCheckboxSetting::is_enabled() );
		$this->assertArrayNotHasKey( self::OPTION, wp_load_alloptions( true ) );

		AgreementCheckboxSetting::set_enabled( false );

		$this->assertSame( 'no', get_option( self::OPTION ) );
		$this->assertFalse( AgreementCheckboxSetting::is_enabled() );
	}
}
