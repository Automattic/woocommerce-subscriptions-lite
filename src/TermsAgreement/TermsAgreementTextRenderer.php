<?php
/**
 * TermsAgreementTextRenderer - gives a terms agreement text ready to print.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\TermsAgreement
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\TermsAgreement;

use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints;

defined( 'ABSPATH' ) || exit;

/**
 * Fills in the placeholders of the texts in {@see TermsAgreementTexts}.
 */
final class TermsAgreementTextRenderer {

	/**
	 * Get a text as safe inline HTML, with its placeholders filled in. The caller adds the
	 * markup around it. A word in square brackets that is not a placeholder stays as written.
	 *
	 * @param string $text_id            One of the {@see TermsAgreementTexts} constants.
	 * @param string $order_button_label Plain label of the button the shopper uses. Without it,
	 *                                   `[order_button]` stays as written.
	 */
	public static function get_html( string $text_id, string $order_button_label = '' ): string {
		$text = TermsAgreementTexts::get( $text_id );
		if ( TermsAgreementTexts::CANCELLATION_INSTRUCTIONS !== $text_id ) {
			$instructions = TermsAgreementTexts::get( TermsAgreementTexts::CANCELLATION_INSTRUCTIONS );
			$text         = str_replace( '[cancellation_instructions]', $instructions, $text );
		}

		$values = self::get_link_values();
		if ( '' !== $order_button_label ) {
			$values['[order_button]'] = esc_html( $order_button_label );
		}

		// The policy links go first: the button label is not searched for placeholders.
		return wp_kses_post( strtr( wc_replace_policy_page_link_placeholders( $text ), $values ) );
	}

	/**
	 * Get the placeholders that link to the shopper's account and the store's email address, with
	 * their HTML. WooCommerce fills in the ones for its policy pages.
	 *
	 * @return array<string,string> HTML by placeholder.
	 */
	private static function get_link_values(): array {
		$my_account = esc_html__( 'your account', 'woocommerce-subscriptions-lite' );
		if ( wc_get_page_id( 'myaccount' ) > 0 ) {
			$my_account = sprintf( '<a href="%s">%s</a>', esc_url( wc_get_account_endpoint_url( Endpoints::LIST_ENDPOINT ) ), $my_account );
		}

		// The address WC_Emails::get_from_address() returns, without loading every email class.
		$store_email = sanitize_email( (string) get_option( 'woocommerce_email_from_address' ) );
		if ( '' !== $store_email ) {
			$store_email = sprintf( '<a href="%s">%s</a>', esc_url( 'mailto:' . $store_email ), esc_html( $store_email ) );
		}

		return [
			'[my_account]'  => $my_account,
			'[store_email]' => $store_email,
		];
	}
}
