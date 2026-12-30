<?php
/**
 * ClassicRecurringTotals - the recurring totals on the classic checkout.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Cart\ClassicRecurringTotals as CartRecurringTotals;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the cart's recurring totals in the order review.
 */
final class ClassicRecurringTotals {

	/**
	 * Wire the hooks of the checkout page. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$totals = new CartRecurringTotals();
		add_action( 'woocommerce_review_order_before_order_total', [ $totals, 'start_total_label' ], PHP_INT_MAX );
		add_action( 'woocommerce_review_order_after_order_total', [ $totals, 'end_total_label' ], PHP_INT_MIN );
		add_action( 'woocommerce_review_order_after_order_total', [ $totals, 'print_rows' ] );
	}
}
