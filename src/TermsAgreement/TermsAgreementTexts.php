<?php
/**
 * TermsAgreementTexts - the texts about subscription terms that a merchant can edit.
 *
 * Each text is one option, stored only when it differs from the default. A text that is not
 * stored follows the default, in the store's language. {@see TermsAgreementTextRenderer} fills in
 * the placeholders. `wpml-config.xml` lists the options for multilingual plugins.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\TermsAgreement
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\TermsAgreement;

defined( 'ABSPATH' ) || exit;

/**
 * Editable texts about the subscription terms.
 */
final class TermsAgreementTexts {

	public const CANCELLATION_INSTRUCTIONS = 'cancellation_instructions';

	public const DISCLOSURE = 'disclosure';

	public const AGREEMENT_SENTENCE = 'agreement_sentence';

	public const AGREEMENT_CHECKBOX_LABEL = 'agreement_checkbox_label';

	/**
	 * Text of the order button. Plain text, and empty by default: the button keeps the store's label.
	 */
	public const ORDER_BUTTON_TEXT = 'order_button_text';

	public const RENEWAL_LINE = 'renewal_line';

	private const OPTION_PREFIX = 'woocommerce_subscriptions_lite_';

	/**
	 * Get the ids of the texts.
	 *
	 * @return string[]
	 */
	public static function get_ids(): array {
		return [ self::CANCELLATION_INSTRUCTIONS, self::DISCLOSURE, self::AGREEMENT_SENTENCE, self::AGREEMENT_CHECKBOX_LABEL, self::ORDER_BUTTON_TEXT, self::RENEWAL_LINE ];
	}

	/**
	 * Get the default texts in the store's language, also while an admin uses another one.
	 *
	 * @return array<string,string> Default by text id.
	 */
	public static function get_defaults(): array {
		// Not wc_switch_to_site_locale(): it does not tell whether it switched, so restoring could undo an outer switch.
		$is_switched = switch_to_locale( get_locale() );

		$defaults = [
			/* translators: Keep [my_account] as it is. It becomes a link with the text "your account". */
			self::CANCELLATION_INSTRUCTIONS => __( 'You can cancel any time from [my_account].', 'woocommerce-subscriptions-lite' ),
			/* translators: Keep [cancellation_instructions] as it is. It becomes the sentence that says how to cancel. */
			self::DISCLOSURE                => __( 'Your cart contains an automatically renewing subscription. You\'ll be charged the recurring amount shown automatically until the subscription ends or you cancel. [cancellation_instructions]', 'woocommerce-subscriptions-lite' ),
			/* translators: Keep [order_button] as it is. It becomes the label of the button that places the order. */
			self::AGREEMENT_SENTENCE        => __( 'By selecting [order_button], you expressly agree to these charges.', 'woocommerce-subscriptions-lite' ),
			self::AGREEMENT_CHECKBOX_LABEL  => __( 'I agree to be charged the recurring amount shown automatically until I cancel.', 'woocommerce-subscriptions-lite' ),
			self::ORDER_BUTTON_TEXT         => '',
			self::RENEWAL_LINE              => __( 'Renews automatically. Cancel anytime.', 'woocommerce-subscriptions-lite' ),
		];

		if ( $is_switched ) {
			restore_previous_locale();
		}

		return $defaults;
	}

	/**
	 * Get the text in use, with its placeholders as written.
	 *
	 * @param string $text_id One of the class constants.
	 */
	public static function get( string $text_id ): string {
		$stored = get_option( self::OPTION_PREFIX . $text_id, '' );

		return is_string( $stored ) && '' !== trim( $stored ) ? $stored : self::get_defaults()[ $text_id ];
	}

	/**
	 * Save a text without its unsafe HTML. An empty text, or the default, returns to the default.
	 *
	 * @param string $text_id One of the class constants.
	 * @param string $text    New text.
	 */
	public static function set( string $text_id, string $text ): void {
		$text    = self::clean( $text_id, $text );
		$default = self::clean( $text_id, self::get_defaults()[ $text_id ] );

		if ( '' === $text || $default === $text ) {
			delete_option( self::OPTION_PREFIX . $text_id );
			return;
		}

		update_option( self::OPTION_PREFIX . $text_id, $text, false );
	}

	/**
	 * Remove unsafe HTML and the space around a text; from the order button's text, all HTML.
	 *
	 * @param string $text_id One of the class constants.
	 * @param string $text    Text.
	 */
	private static function clean( string $text_id, string $text ): string {
		if ( self::ORDER_BUTTON_TEXT === $text_id ) {
			// Not sanitize_text_field(): it removes "%20" from "%20 off" and stores a lone "<" as "&lt;".
			return wp_specialchars_decode( wp_strip_all_tags( wp_pre_kses_less_than( $text ), true ), ENT_QUOTES );
		}

		return trim( wp_kses_post( $text ) );
	}
}
