<?php
/**
 * AgreementCheckboxSetting - whether shoppers must tick a checkbox to agree to the subscription terms.
 *
 * When it is off, placing the order is the agreement.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\TermsAgreement
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\TermsAgreement;

defined( 'ABSPATH' ) || exit;

/**
 * The agreement checkbox option.
 */
final class AgreementCheckboxSetting {

	private const OPTION = 'woocommerce_subscriptions_lite_agreement_checkbox';

	/**
	 * Whether checkout asks shoppers to tick the checkbox. Off by default.
	 */
	public static function is_enabled(): bool {
		return wc_string_to_bool( (string) get_option( self::OPTION, 'no' ) );
	}

	/**
	 * Turn the checkbox on or off.
	 *
	 * @param bool $is_enabled Whether checkout asks shoppers to tick the checkbox.
	 */
	public static function set_enabled( bool $is_enabled ): void {
		update_option( self::OPTION, wc_bool_to_string( $is_enabled ), false );
	}
}
