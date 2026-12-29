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
 * text still replaces it in the browser. {@see \Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\Integration}
 * does the same for the block checkout.
 */
final class OrderButtonText {

	/**
	 * Register the hooks. The filter runs last: the merchant's text wins over the store's own label.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_order_button_text', [ new self(), 'get_order_button_text' ], PHP_INT_MAX );
	}

	/**
	 * Get the button's text: the merchant's for a cart with a subscription, when there is one.
	 *
	 * @param mixed $text Text of the button.
	 * @return mixed
	 */
	public function get_order_button_text( $text ) {
		$merchant_text = TermsAgreementTexts::get( TermsAgreementTexts::ORDER_BUTTON_TEXT );
		$cart          = WC()->cart;
		if ( '' === $merchant_text || ! $cart instanceof WC_Cart || ! CartItemPlan::has_item_with_plan( $cart ) ) {
			return $text;
		}

		return $merchant_text;
	}
}
