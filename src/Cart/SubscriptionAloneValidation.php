<?php
/**
 * SubscriptionAloneValidation - refuses checkout for a cart that holds a subscription and anything
 * else.
 *
 * A cart with a product on a plan may hold only that product on that plan, in any quantity. The
 * shopper can still add products, and nothing is removed for them: they choose what to remove.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use WC_Cart;
use WC_Product;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Checks that a subscription is alone in the cart.
 */
final class SubscriptionAloneValidation {

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_check_cart_items', [ $instance, 'refuse_classic_checkout' ] );
		add_action( 'woocommerce_store_api_cart_errors', [ $instance, 'refuse_store_api_checkout' ], 10, 2 );
	}

	/**
	 * Refuse classic checkout.
	 */
	public function refuse_classic_checkout(): void {
		$cart  = WC()->cart;
		$error = $cart instanceof WC_Cart ? $this->get_cart_error( $cart ) : null;
		if ( null !== $error && ! wc_has_notice( $error->get_error_message(), 'error' ) ) {
			wc_add_notice( $error->get_error_message(), 'error' );
		}
	}

	/**
	 * Refuse Store API (block) checkout. The Store API stops here on an error, so it never reaches
	 * {@see self::refuse_classic_checkout()} with the same one.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $errors Errors to add to.
	 * @param mixed $cart   Cart.
	 */
	public function refuse_store_api_checkout( $errors, $cart = null ): void {
		if ( ! $errors instanceof WP_Error || ! $cart instanceof WC_Cart ) {
			return;
		}
		$error = $this->get_cart_error( $cart );
		if ( null !== $error ) {
			$errors->merge_from( $error );
		}
	}

	/**
	 * Whether a cart holds a subscription and nothing else: one product on one plan, in any quantity.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function is_subscription_alone( WC_Cart $cart ): bool {
		[ $subscription, $purchase_count ] = self::get_purchases( $cart );

		return null !== $subscription && 1 === $purchase_count;
	}

	/**
	 * What a cart holds: the product of its first subscription, or null, and how many different
	 * purchases it has. A product on a plan, on another plan and one-time are different purchases.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return array{0: WC_Product|null, 1: int}
	 */
	private static function get_purchases( WC_Cart $cart ): array {
		$subscription = null;
		$purchases    = [];
		foreach ( $cart->get_cart() as $cart_item ) {
			$plan_id = CartItemPlan::get_plan_id( $cart_item );
			if ( null === $subscription && $plan_id > 0 ) {
				$subscription = $cart_item['data'];
			}
			$purchases[ $cart_item['data']->get_id() . ':' . $plan_id ] = true;
		}

		return [ $subscription, count( $purchases ) ];
	}

	/**
	 * Why a cart cannot be checked out: it holds a subscription and another product, or the same
	 * product on another plan or one-time. Null when it can. One product on one plan can take
	 * several lines, for example with different add-on text.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	private function get_cart_error( WC_Cart $cart ): ?WP_Error {
		[ $subscription, $purchase_count ] = self::get_purchases( $cart );
		if ( null === $subscription || $purchase_count < 2 ) {
			return null;
		}

		/* translators: %s: product name */
		$message = __( '"%s" is in your cart as a subscription and must be bought on its own. To continue, remove products until your cart has one subscription product, or none.', 'woocommerce-subscriptions-lite' );

		return new WP_Error( 'woocommerce_subscriptions_lite_subscription_not_alone', sprintf( $message, CartMessages::get_product_name( $subscription ) ) );
	}
}
