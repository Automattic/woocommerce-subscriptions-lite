<?php
/**
 * ItemsSnapshot - the item rows and totals a cycle bills, and the schema they are stored in.
 *
 * Values are normalised to the engine's stored scales, so the same lines compare equal whether
 * they come from an order, a contract just created, a contract read again or a stored snapshot.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsLite\Orders\OrderUtil;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\Integers;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * The lines and totals of a cycle.
 */
final class ItemsSnapshot {

	/**
	 * Version of the payload fields this class writes.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Decimals the engine stores for amounts.
	 */
	private const MONEY_DECIMALS = 8;

	/**
	 * Decimals the engine stores for quantities.
	 */
	private const QUANTITY_DECIMALS = 4;

	/**
	 * Normalised payload.
	 *
	 * @var array<string, mixed>
	 */
	private $payload;

	/**
	 * Normalise a payload.
	 *
	 * @param array<array-key, mixed> $payload Payload.
	 */
	private function __construct( array $payload ) {
		$this->payload = [
			'items'          => is_array( $payload['items'] ?? null ) ? array_map( [ self::class, 'normalize_item' ], $payload['items'] ) : null,
			'billing_total'  => self::normalize_decimal( $payload['billing_total'] ?? null, self::MONEY_DECIMALS ),
			'discount_total' => self::normalize_decimal( $payload['discount_total'] ?? null, self::MONEY_DECIMALS ),
			'shipping_total' => self::normalize_decimal( $payload['shipping_total'] ?? null, self::MONEY_DECIMALS ),
			'tax_total'      => self::normalize_decimal( $payload['tax_total'] ?? null, self::MONEY_DECIMALS ),
		];
	}

	/**
	 * The contract's item rows and current totals.
	 *
	 * @param ContractView $contract Contract (read with its items).
	 */
	public static function from_contract( ContractView $contract ): self {
		return new self(
			[
				'items'          => $contract->get_items() ?? [],
				'billing_total'  => $contract->get_billing_total(),
				'discount_total' => $contract->get_discount_total(),
				'shipping_total' => $contract->get_shipping_total(),
				'tax_total'      => $contract->get_tax_total(),
			]
		);
	}

	/**
	 * What an order bills for its subscription: its plan lines and recurring totals.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function from_order( WC_Order $order ): self {
		return new self( [ 'items' => OrderUtil::get_contract_items( OrderUtil::get_items_with_plan( $order ) ) ] + RecurringTotals::from_order( $order )->to_array() );
	}

	/**
	 * Whether a stored snapshot holds the same lines and totals. Another version never does.
	 *
	 * @param SnapshotView $view Snapshot of type `items`.
	 */
	public function matches( SnapshotView $view ): bool {
		if ( self::SCHEMA_VERSION !== $view->get_schema_version() ) {
			return false;
		}

		$stored = new self( $view->get_payload() );

		return $this->payload === $stored->payload;
	}

	/**
	 * The lines and totals as stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_payload(): array {
		return $this->payload;
	}

	/**
	 * One item row with the known fields, in a fixed order.
	 *
	 * @param mixed $item Item row.
	 * @return array<string, mixed>|null Null when it is not a row.
	 */
	private static function normalize_item( $item ): ?array {
		if ( ! is_array( $item ) ) {
			return null;
		}

		return [
			'item_name'    => $item['item_name'] ?? null,
			'item_type'    => $item['item_type'] ?? null,
			'product_id'   => Integers::parse( $item['product_id'] ?? null ) ?? 0,
			'variation_id' => Integers::parse( $item['variation_id'] ?? null ) ?? 0,
			'quantity'     => self::normalize_decimal( $item['quantity'] ?? null, self::QUANTITY_DECIMALS ),
			'subtotal'     => self::normalize_decimal( $item['subtotal'] ?? null, self::MONEY_DECIMALS ),
			'total'        => self::normalize_decimal( $item['total'] ?? null, self::MONEY_DECIMALS ),
			'taxes'        => self::normalize_taxes( $item['taxes'] ?? [] ),
		];
	}

	/**
	 * Tax amounts sorted by key at each level: JSON storage may reorder them.
	 *
	 * @param mixed $taxes A level of the taxes, or an amount.
	 * @return array<array-key, mixed>|string|null
	 */
	private static function normalize_taxes( $taxes ) {
		if ( ! is_array( $taxes ) ) {
			return self::normalize_decimal( $taxes, self::MONEY_DECIMALS );
		}

		ksort( $taxes, SORT_STRING );

		return array_map( [ self::class, 'normalize_taxes' ], $taxes );
	}

	/**
	 * A number with a fixed scale; null when it is not a number, so a missing value never equals 0.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $decimals Scale.
	 */
	private static function normalize_decimal( $value, int $decimals ): ?string {
		return is_numeric( $value ) ? wc_format_decimal( (float) $value, $decimals ) : null;
	}
}
