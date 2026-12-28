<?php
/**
 * CartItemPlan - the plan a cart item is on, and the terms saved on it.
 *
 * The plan id and the terms ({@see PlanSnapshot}) are cart item data, so they survive the session.
 * Both cart and checkout code read and update them here.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use RuntimeException;
use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and updates the plan data of cart items.
 */
final class CartItemPlan {

	/**
	 * The plan id's key in the add-to-cart request and on cart item data.
	 */
	public const SELLING_PLAN_ID_KEY = '_wcsl_selling_plan_id';

	/**
	 * Id of the plan a cart item was added on; 0 for a one-time cart item.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	public static function get_plan_id( array $cart_item ): int {
		return absint( $cart_item[ self::SELLING_PLAN_ID_KEY ] ?? 0 );
	}

	/**
	 * Whether a cart has an item on a plan.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function has_item_with_plan( WC_Cart $cart ): bool {
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( self::get_plan_id( $cart_item ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The current terms of a cart item's plan, which can differ from the ones saved on the cart
	 * item. Null for a one-time cart item and for a plan that no longer exists.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @throws RuntimeException When the plan cannot be read. The failure is already logged.
	 */
	public static function get_current_terms( array $cart_item ): ?PlanSnapshot {
		$plan_id = self::get_plan_id( $cart_item );
		if ( $plan_id <= 0 ) {
			return null;
		}
		try {
			$plan = ( new ProductPlanResolver() )->get_plan( $plan_id );
		} catch ( RuntimeException $e ) {
			$cart_item_key = (string) ( $cart_item['key'] ?? '' );
			PlanReadFailureLog::log( $cart_item_key, sprintf( 'CartItemPlan: failed to read the plan of cart item %s', $cart_item_key ), $e );
			throw $e;
		}

		return null !== $plan ? PlanSnapshot::from_plan( $plan ) : null;
	}

	/**
	 * Save the plan's current terms on a cart item. A plan that no longer exists leaves the cart
	 * item as it is. The caller recalculates the totals.
	 *
	 * @param WC_Cart $cart          Cart.
	 * @param string  $cart_item_key Cart item key.
	 * @return bool Whether the terms changed.
	 * @throws RuntimeException When the plan cannot be read.
	 */
	public static function update_terms( WC_Cart $cart, string $cart_item_key ): bool {
		$cart_item = $cart->cart_contents[ $cart_item_key ] ?? [];
		$current   = self::get_current_terms( $cart_item );
		$saved     = PlanSnapshot::from_cart_item( $cart_item );
		if ( null === $current || ( null !== $saved && $saved->get_terms_hash() === $current->get_terms_hash() ) ) {
			return false;
		}

		$cart->cart_contents[ $cart_item_key ][ PlanSnapshot::CART_ITEM_DATA_KEY ] = $current->to_array();

		return true;
	}
}
