<?php
/**
 * OrderButtonText - the merchant's text on the order button of the classic checkout.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the button's text when the cart contains a subscription. A payment method with its own
 * text still replaces it in the browser. {@see Blocks\TermsAgreementBlock} gives the
 * text to the block checkout.
 */
final class OrderButtonText {

	/**
	 * Register the hooks. The filter runs last: the merchant's text wins over the store's own label.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_order_button_text', [ new self(), 'get_order_button_text' ], PHP_INT_MAX );
	}

	/**
	 * Get the button's text: the merchant's, when there is one for this cart.
	 *
	 * @param mixed $text Text of the button.
	 * @return mixed
	 */
	public function get_order_button_text( $text ) {
		$merchant_text = self::get_merchant_text();

		return '' === $merchant_text ? $text : $merchant_text;
	}

	/**
	 * Get the merchant's text for the current cart; empty when the button keeps the store's label.
	 */
	public static function get_merchant_text(): string {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! CartItemPlan::has_item_with_plan( $cart ) ) {
			return '';
		}

		return TermsAgreementTexts::get( TermsAgreementTexts::ORDER_BUTTON_TEXT );
	}
}
