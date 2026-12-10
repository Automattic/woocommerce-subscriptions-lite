<?php
/**
 * OrderUtil - what an order holds, in terms of Lite plans.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Orders
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Orders;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Checks on the lines of an order.
 */
final class OrderUtil {

	/**
	 * Whether the order has a line carrying a Lite plan.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function has_item_with_plan( WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && (int) $item->get_meta( CartPlanHooks::SELLING_PLAN_ID_KEY ) > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the order has a product that is now sold only on a plan. Reads the products as they
	 * are today, not the order's terms.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function has_product_that_needs_plan( WC_Order $order ): bool {
		$resolver = new ProductPlanResolver();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && $resolver->needs_plan( $item->get_product_id() ) ) {
				return true;
			}
		}

		return false;
	}
}
