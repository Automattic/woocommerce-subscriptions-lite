<?php
/**
 * OrderUtil - what an order holds, in terms of Lite plans.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Orders
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Orders;

use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Checks on the lines of an order.
 */
final class OrderUtil {

	/**
	 * Whether the order has a line carrying a Lite plan's terms.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function has_item_with_plan( WC_Order $order ): bool {
		return [] !== self::get_items_with_plan( $order );
	}

	/**
	 * The order's lines carrying a Lite plan's terms: the lines a subscription bills.
	 *
	 * @param WC_Order $order The order.
	 * @return array<int, WC_Order_Item_Product>
	 */
	public static function get_items_with_plan( WC_Order $order ): array {
		$items = [];
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Order lines as item rows in the engine's contract item shape.
	 *
	 * @param array<int, WC_Order_Item_Product> $items Order lines.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_contract_items( array $items ): array {
		$rows = [];
		foreach ( $items as $item ) {
			$rows[] = [
				'item_name'    => $item->get_name(),
				'item_type'    => 'line_item',
				'product_id'   => $item->get_product_id(),
				'variation_id' => $item->get_variation_id(),
				'quantity'     => (string) $item->get_quantity(),
				'subtotal'     => (string) $item->get_subtotal(),
				'total'        => (string) $item->get_total(),
				'taxes'        => $item->get_taxes(),
			];
		}

		return $rows;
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
