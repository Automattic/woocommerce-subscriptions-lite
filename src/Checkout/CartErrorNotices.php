<?php
/**
 * CartErrorNotices - says on the classic checkout page why a cart with a subscription cannot be
 * checked out.
 *
 * When the cart has an error, WooCommerce replaces the checkout form with a general message and
 * drops the notices that give the reason.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the cart's error notices on the classic checkout page.
 */
final class CartErrorNotices {

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		add_action( 'woocommerce_cart_has_errors', [ new self(), 'print_notices' ] );
	}

	/**
	 * Print the notices, when the cart has an item on a plan.
	 */
	public function print_notices(): void {
		$cart = WC()->cart;
		if ( $cart instanceof WC_Cart && CartItemPlan::has_item_with_plan( $cart ) ) {
			wc_print_notices();
		}
	}
}
