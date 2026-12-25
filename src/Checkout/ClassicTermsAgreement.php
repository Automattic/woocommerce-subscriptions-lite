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

	/**
	 * Register the hooks.
	 */
	public static function register(): void {
		$instance = new self();

		add_action( 'woocommerce_before_checkout_form', [ $instance, 'enqueue_script' ] );
		add_action( 'woocommerce_review_order_before_submit', [ $instance, 'print_terms_agreement' ] );
	}

	/**
	 * Load the script that keeps the button's label in the sentence up to date. It loads for a
	 * cart without a subscription too: the cart can change without a page load.
	 */
	public function enqueue_script(): void {
		$asset_path = Package::get_path() . '/build/scripts/classic-checkout.asset.php';
		$asset      = is_readable( $asset_path ) ? (array) require $asset_path : [];

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Package::get_url() . '/build/scripts/classic-checkout.js',
			array_merge( $asset['dependencies'] ?? [], [ 'jquery' ] ),
			$asset['version'] ?? Package::get_version(),
			true
		);
	}

	/**
	 * Print the texts when the cart contains a subscription.
	 */
	public function print_terms_agreement(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! CartSubscriptions::has_subscriptions( $cart ) ) {
			return;
		}

		// The label WooCommerce gives the button, in woocommerce_checkout_payment().
		// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's string and filter.
		$order_button_label = (string) apply_filters( 'woocommerce_order_button_text', __( 'Place order', 'woocommerce' ) );
		$order_button_html  = '<span class="wc-subscriptions-lite-order-button-label">' . esc_html( $order_button_label ) . '</span>';

		echo '<div class="wc-subscriptions-lite-terms-agreement">';
		foreach ( [ TermsAgreementTexts::DISCLOSURE, TermsAgreementTexts::AGREEMENT_SENTENCE ] as $text_id ) {
			$html = str_replace( '[order_button]', $order_button_html, TermsAgreementTextRenderer::get_html( $text_id ) );
			echo '<p>' . wp_kses_post( $html ) . '</p>';
		}
		echo '</div>';
	}
}
