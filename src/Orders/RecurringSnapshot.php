<?php
/**
 * RecurringSnapshot - what an order's subscription renews for, and the schema it is stored in.
 *
 * Checkout works out the recurring amounts from the cart and saves them on the order, because the
 * subscription is created when the order is paid and the cart may be gone by then. An order
 * without them (made without a cart) renews for its own plan lines and shipping.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Orders
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Orders;

use WC_Order;
use WC_Order_Item_Product;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringCart;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals;

defined( 'ABSPATH' ) || exit;

/**
 * Recurring totals and items of an order.
 */
final class RecurringSnapshot {

	/**
	 * Version of the payload fields this class writes, and the only one it reads.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Order meta key holding {@see self::to_array()}.
	 */
	public const ORDER_META_KEY = '_wcsl_recurring_snapshot';

	/**
	 * Amount fields of an item.
	 */
	private const ITEM_AMOUNTS = [ 'subtotal', 'total', 'taxes' ];

	/**
	 * What each renewal charges.
	 *
	 * @var RecurringTotals
	 */
	private $totals;

	/**
	 * Item rows in the engine's contract item shape.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $items;

	/**
	 * Hold totals and the items they add up.
	 *
	 * @param RecurringTotals                  $totals What each renewal charges.
	 * @param array<int, array<string, mixed>> $items  Item rows.
	 */
	private function __construct( RecurringTotals $totals, array $items ) {
		$this->totals = $totals;
		$this->items  = $items;
	}

	/**
	 * What an order's subscription renews for: the amounts checkout saved, else the order's own
	 * plan lines and shipping. An order without a plan line has no items and renews for nothing,
	 * whatever is saved on it.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function from_order( WC_Order $order ): self {
		$lines = OrderUtil::get_items_with_plan( $order );
		if ( [] !== $lines && $order->meta_exists( self::ORDER_META_KEY ) ) {
			$saved = self::from_array( $order->get_meta( self::ORDER_META_KEY ) );
			if ( null !== $saved ) {
				return $saved;
			}
			wc_get_logger()->warning(
				sprintf( 'RecurringSnapshot: the recurring amounts saved on order %d cannot be read; its own lines and shipping are used.', $order->get_id() ),
				[ 'source' => Package::EXTENSION_SLUG ]
			);
		}

		return new self( RecurringTotals::from_order( $order ), OrderUtil::get_contract_items( $lines ) );
	}

	/**
	 * The amounts to save on an order placed from a cart. Each item keeps the name, ids and
	 * quantity of its order line and takes its amounts from the recurring cart.
	 *
	 * @param RecurringCart $recurring_cart The recurring cart.
	 * @param WC_Order      $order          The order, with its lines.
	 * @return self|null Null when the order's plan lines and the cart's items do not pair up.
	 */
	public static function from_recurring_cart( RecurringCart $recurring_cart, WC_Order $order ): ?self {
		$lines      = OrderUtil::get_items_with_plan( $order );
		$cart_items = array_values(
			array_filter(
				$recurring_cart->get_cart()->get_cart(),
				static function ( array $cart_item ): bool {
					return CartItemPlan::get_plan_id( $cart_item ) > 0;
				}
			)
		);
		if ( [] === $lines || count( $lines ) !== count( $cart_items ) ) {
			return null;
		}

		$items = OrderUtil::get_contract_items( $lines );
		foreach ( $cart_items as $index => $cart_item ) {
			if ( ! self::is_line_of( $lines[ $index ], $cart_item ) ) {
				return null;
			}
			$items[ $index ] = array_replace( $items[ $index ], self::get_amounts( $cart_item ) );
		}

		return new self( $recurring_cart->get_totals(), $items );
	}

	/**
	 * Read what {@see self::to_array()} stored; null when it is unreadable: another version, or a
	 * field that is missing or not in the form it is written in.
	 *
	 * @param mixed $saved Stored value.
	 */
	private static function from_array( $saved ): ?self {
		$payload = is_array( $saved ) && self::SCHEMA_VERSION === ( $saved['schema_version'] ?? null ) ? $saved['payload'] ?? null : null;
		if ( ! is_array( $payload ) ) {
			return null;
		}

		$totals = RecurringTotals::from_array( $payload );
		$items  = $payload['items'] ?? null;
		if ( null === $totals || ! is_array( $items ) || [] === $items ) {
			return null;
		}
		foreach ( $items as $item ) {
			if ( ! self::is_item( $item ) ) {
				return null;
			}
		}

		return new self( $totals, array_values( $items ) );
	}

	/**
	 * Whether a stored value is an item row as this class writes it.
	 *
	 * @param mixed $item Stored value.
	 */
	private static function is_item( $item ): bool {
		if ( ! is_array( $item ) || ! is_string( $item['item_name'] ?? null ) || ! is_string( $item['item_type'] ?? null ) ) {
			return false;
		}
		if ( ! is_int( $item['product_id'] ?? null ) || ! is_int( $item['variation_id'] ?? null ) || ! is_array( $item['taxes'] ?? null ) ) {
			return false;
		}
		foreach ( [ 'quantity', 'subtotal', 'total' ] as $field ) {
			if ( ! is_string( $item[ $field ] ?? null ) || ! is_numeric( $item[ $field ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an order line was made from a cart item: the same product, variation and quantity.
	 *
	 * @param WC_Order_Item_Product $line      Order line.
	 * @param array<string, mixed>  $cart_item Cart item row.
	 */
	private static function is_line_of( WC_Order_Item_Product $line, array $cart_item ): bool {
		$product    = $cart_item['data'];
		$product_id = $line->get_variation_id() > 0 ? $line->get_variation_id() : $line->get_product_id();

		return $product->get_id() === $product_id && (float) $line->get_quantity() === (float) $cart_item['quantity'];
	}

	/**
	 * A cart item's amounts, passed through an order line so they get the form checkout gives them.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @return array<string, mixed>
	 */
	private static function get_amounts( array $cart_item ): array {
		$line = new WC_Order_Item_Product();
		$line->set_props(
			[
				'subtotal' => $cart_item['line_subtotal'],
				'total'    => $cart_item['line_total'],
				'taxes'    => $cart_item['line_tax_data'],
			]
		);
		$items = OrderUtil::get_contract_items( [ $line ] );

		return array_intersect_key( $items[0], array_flip( self::ITEM_AMOUNTS ) );
	}

	/**
	 * What each renewal charges.
	 */
	public function get_totals(): RecurringTotals {
		return $this->totals;
	}

	/**
	 * Item rows in the engine's contract item shape.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_items(): array {
		return $this->items;
	}

	/**
	 * The payload and its version.
	 *
	 * @return array{schema_version: int, payload: array<string, mixed>}
	 */
	public function to_array(): array {
		return [
			'schema_version' => self::SCHEMA_VERSION,
			'payload'        => $this->totals->to_array() + [ 'items' => $this->items ],
		];
	}
}
