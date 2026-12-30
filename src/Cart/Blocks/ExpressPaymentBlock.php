<?php
/**
 * ExpressPaymentBlock - hides WooCommerce's express payment area in the Cart and Checkout blocks
 * for a cart with a subscription.
 *
 * The express agreement has to sit beside an express payment button, and the express payment
 * area of the blocks has no spot for it: it holds the gateways' buttons and WooCommerce's own
 * heading and divider, and nothing else can be placed in or directly after it. So for a cart
 * with a subscription the area is left out of the page, before the gateways' buttons load. A
 * gateway that draws the agreement with its own buttons, from
 * {@see \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\ExpressPaymentTerms}, can show the
 * area again through the `woocommerce_subscriptions_lite_hide_express_payment_block` filter.
 *
 * The decision is made when the page is rendered. A subscription removed in the Cart block
 * brings the area back on the next page load, not before.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks;

use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;

defined( 'ABSPATH' ) || exit;

/**
 * Leaves the express payment area out of the Cart and Checkout blocks for a subscription cart.
 */
final class ExpressPaymentBlock {

	/**
	 * Wire the hooks. Called once from the Lite bootstrap. The Cart and Checkout blocks render
	 * their inner blocks into their own output, so the parent's filter sees the express area.
	 */
	public static function register(): void {
		$instance = new self();
		// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's render_block_{name} hook, named after the block.
		add_filter( 'render_block_woocommerce/cart', [ $instance, 'remove_express_payment_area' ] );
		add_filter( 'render_block_woocommerce/checkout', [ $instance, 'remove_express_payment_area' ] );
		// phpcs:enable
	}

	/**
	 * Whether the express payment area is hidden for a cart: one with a subscription, unless the
	 * filter says otherwise.
	 *
	 * @param WC_Cart $cart The cart.
	 */
	public static function is_hidden_for( WC_Cart $cart ): bool {
		if ( ! CartItemPlan::has_item_with_plan( $cart ) ) {
			return false;
		}

		/**
		 * Whether the express payment area of the Cart and Checkout blocks is hidden for a cart
		 * with a subscription. Lite hides it because the express agreement cannot sit beside the
		 * buttons there. A gateway that draws the agreement with its own buttons can return false.
		 *
		 * @since 0.1.0
		 *
		 * @param bool    $hide Whether to hide the area. Default true.
		 * @param WC_Cart $cart The cart, which has a subscription.
		 */
		return (bool) apply_filters( 'woocommerce_subscriptions_lite_hide_express_payment_block', true, $cart );
	}

	/**
	 * Take the express payment area out of a rendered Cart or Checkout block when the area is
	 * hidden for the current cart. The area is an empty element the blocks' script fills in,
	 * both in a saved page and in WooCommerce's fallback layout.
	 *
	 * The argument is untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $content Rendered block.
	 * @return mixed
	 */
	public function remove_express_payment_area( $content ) {
		$cart = WC()->cart;
		if ( ! is_string( $content ) || ! $cart instanceof WC_Cart || ! self::is_hidden_for( $cart ) ) {
			return $content;
		}

		return (string) preg_replace( '~<div[^>]*\sdata-block-name="woocommerce/(?:cart|checkout)-express-payment-block"[^>]*>\s*</div>~', '', $content );
	}
}
