<?php
/**
 * CartSubscriptions - which items of a cart are subscriptions.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use RuntimeException;
use WC_Cart;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * The one rule that cart pricing, the Store API and both checkouts share: an item is a
 * subscription while its plan exists with billable terms.
 */
final class CartSubscriptions {

	/**
	 * Get the plan of a cart item ({@see ProductPlanResolver::get_plan()}), or null for a
	 * one-time cart item.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @throws RuntimeException When the plan cannot be read.
	 */
	public static function get_item_plan( array $cart_item ): ?PlanView {
		$plan_id = isset( $cart_item[ CartPlanHooks::SELLING_PLAN_ID_KEY ] ) ? (int) $cart_item[ CartPlanHooks::SELLING_PLAN_ID_KEY ] : 0;

		return $plan_id > 0 ? ( new ProductPlanResolver() )->get_plan( $plan_id ) : null;
	}

	/**
	 * Whether the cart contains a subscription. An item whose plan cannot be read does not count:
	 * checkout is refused for it ({@see CartPlanHooks::check_cart_items()}).
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function has_subscriptions( WC_Cart $cart ): bool {
		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			try {
				$plan = self::get_item_plan( $cart_item );
			} catch ( RuntimeException $e ) {
				PlanReadFailureLog::log( (string) $cart_item_key, sprintf( 'CartSubscriptions: failed to read the plan of cart item %s', $cart_item_key ), $e );
				continue;
			}
			if ( $plan instanceof PlanView ) {
				return true;
			}
		}

		return false;
	}
}
