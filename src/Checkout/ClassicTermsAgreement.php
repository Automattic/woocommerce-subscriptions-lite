<?php
/**
 * ClassicTermsAgreement - the subscription terms in the classic checkout.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartSubscriptions;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the disclosure and the agreement sentence above the order button. WooCommerce prints
 * this part of the checkout again when the cart changes.
 */
final class ClassicTermsAgreement {

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-classic-checkout';

	private const TEMPLATE = 'checkout/terms-agreement.php';

	/**
	 * Register the hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_review_order_before_submit', [ new self(), 'print_terms_agreement' ] );
	}

	/**
	 * Print the texts when the cart contains a subscription.
	 */
	public function print_terms_agreement(): void {
		// For a cart without a subscription too: the cart can change without a page load.
		self::enqueue_script();

		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! CartSubscriptions::has_subscriptions( $cart ) ) {
			return;
		}

		// The label WooCommerce gives the button, in woocommerce_checkout_payment().
		// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's string and filter.
		$order_button_label = (string) apply_filters( 'woocommerce_order_button_text', __( 'Place order', 'woocommerce' ) );

		wc_get_template(
			self::TEMPLATE,
			[
				'disclosure'         => self::get_html( TermsAgreementTexts::DISCLOSURE, $order_button_label ),
				'agreement_sentence' => self::get_html( TermsAgreementTexts::AGREEMENT_SENTENCE, $order_button_label ),
			],
			'',
			Package::get_path() . '/templates/'
		);
	}

	/**
	 * Get a text with the button's label in an element that the script updates.
	 *
	 * @param string $text_id            One of the {@see TermsAgreementTexts} constants.
	 * @param string $order_button_label Label of the order button.
	 */
	private static function get_html( string $text_id, string $order_button_label ): string {
		$order_button_html = '<span class="wc-subscriptions-lite-order-button-label">' . esc_html( $order_button_label ) . '</span>';

		return str_replace( '[order_button]', $order_button_html, TermsAgreementTextRenderer::get_html( $text_id ) );
	}

	/**
	 * Load the script that keeps the button's label in the texts up to date.
	 */
	private static function enqueue_script(): void {
		$asset = Package::get_build_asset( 'scripts/classic-checkout' );

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Package::get_url() . '/build/scripts/classic-checkout.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);
	}
}
