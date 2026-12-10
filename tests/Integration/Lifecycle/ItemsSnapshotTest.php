<?php
/**
 * Integration tests for the lines and totals a cycle billed.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\ItemsSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\ItemsSnapshot
 */
final class ItemsSnapshotTest extends LiteIntegrationTestCase {

	/**
	 * Contract item rows as checkout passes them.
	 */
	private const ITEMS = [
		[
			'item_name'    => 'Coffee',
			'item_type'    => 'line_item',
			'product_id'   => 11,
			'variation_id' => 0,
			'quantity'     => '2',
			'subtotal'     => '20',
			'total'        => '18',
			'taxes'        => [
				'total'    => [
					3 => '1.8',
					7 => '0.9',
				],
				'subtotal' => [
					3 => '2',
					7 => '1',
				],
			],
		],
		[
			'item_name'    => 'Filter',
			'item_type'    => 'line_item',
			'product_id'   => 12,
			'variation_id' => 34,
			'quantity'     => '1',
			'subtotal'     => '4.99',
			'total'        => '4.99',
			'taxes'        => null,
		],
	];

	/**
	 * Contract totals as checkout passes them.
	 */
	private const TOTALS = [
		'billing_total'  => '30.69',
		'discount_total' => '2',
		'shipping_total' => '5',
		'tax_total'      => '2.7',
	];

	public function test_a_created_contract_and_the_same_contract_read_again_match(): void {
		$created = Contracts::create( $this->get_contract_args( self::ITEMS, self::TOTALS ) );
		$this->assertNotNull( $created );
		$created['lock']->release();
		$created_view = $created['contract'];
		$read_view    = $this->get_contract( $created_view->get_id() );

		$from_created = ItemsSnapshot::from_contract( $created_view, (array) $created_view->get_items() );
		$from_read    = ItemsSnapshot::from_contract( $read_view, (array) $read_view->get_items() );

		$this->assertSame( $from_created->to_payload(), $from_read->to_payload() );
		$this->assertTrue( $from_created->matches( $this->store_payload( $from_read->to_payload() ) ) );
		$this->assertTrue( $from_read->matches( $this->store_payload( $from_created->to_payload() ) ) );
	}

	public function test_the_payload_has_the_lines_and_totals_in_the_stored_scale(): void {
		$payload = $this->make_snapshot( self::ITEMS, self::TOTALS )->to_payload();

		$this->assertSame( [ 'items', 'billing_total', 'discount_total', 'shipping_total', 'tax_total' ], array_keys( $payload ) );
		$this->assertSame( '30.69000000', $payload['billing_total'] );
		$this->assertSame( '2.00000000', $payload['discount_total'] );
		$this->assertSame( '5.00000000', $payload['shipping_total'] );
		$this->assertSame( '2.70000000', $payload['tax_total'] );
		$this->assertIsArray( $payload['items'] );
		$this->assertSame(
			[
				'item_name'    => 'Filter',
				'item_type'    => 'line_item',
				'product_id'   => 12,
				'variation_id' => 34,
				'quantity'     => '1.0000',
				'subtotal'     => '4.99000000',
				'total'        => '4.99000000',
				'taxes'        => [],
			],
			$payload['items'][1]
		);
	}

	/**
	 * @dataProvider equal_items
	 *
	 * @param array<string, mixed> $changes Fields of the first item written another way.
	 */
	public function test_the_same_value_written_another_way_matches( array $changes ): void {
		$items    = self::ITEMS;
		$items[0] = array_merge( $items[0], $changes );

		$stored = $this->store_payload( [ 'items' => $items ] + self::TOTALS );

		$this->assertTrue( $this->make_snapshot( self::ITEMS, self::TOTALS )->matches( $stored ) );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function equal_items(): array {
		return [
			'quantity with decimals' => [ [ 'quantity' => '2.0000' ] ],
			'no variation'           => [ [ 'variation_id' => null ] ],
			'reordered taxes'        => [
				[
					'taxes' => [
						'subtotal' => [
							7 => '1.00',
							3 => '2.00',
						],
						'total'    => [
							7 => '0.90',
							3 => '1.80',
						],
					],
				],
			],
		];
	}

	/**
	 * @dataProvider changed_items
	 *
	 * @param array<string, mixed> $changes Changed fields of the first item.
	 */
	public function test_a_changed_item_field_does_not_match( array $changes ): void {
		$items    = self::ITEMS;
		$items[0] = array_merge( $items[0], $changes );

		$stored = $this->store_payload( $this->make_snapshot( self::ITEMS, self::TOTALS )->to_payload() );

		$this->assertFalse( $this->make_snapshot( $items, self::TOTALS )->matches( $stored ) );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function changed_items(): array {
		return [
			'item_name'           => [ [ 'item_name' => 'Tea' ] ],
			'item_type'           => [ [ 'item_type' => 'other' ] ],
			'product_id'          => [ [ 'product_id' => 13 ] ],
			'variation_id'        => [ [ 'variation_id' => 14 ] ],
			'quantity'            => [ [ 'quantity' => '3' ] ],
			'fractional quantity' => [ [ 'quantity' => '2.5' ] ],
			'subtotal'            => [ [ 'subtotal' => '21' ] ],
			'total'               => [ [ 'total' => '18.01' ] ],
			'taxes'               => [ [ 'taxes' => [ 'total' => [ 3 => '1.8' ] ] ] ],
			'no taxes'            => [ [ 'taxes' => null ] ],
		];
	}

	/**
	 * @dataProvider total_fields
	 *
	 * @param string $field Total.
	 */
	public function test_a_changed_total_does_not_match( string $field ): void {
		$stored = $this->store_payload( $this->make_snapshot( self::ITEMS, self::TOTALS )->to_payload() );

		$changed = $this->make_snapshot( self::ITEMS, array_merge( self::TOTALS, [ $field => '99' ] ) );

		$this->assertFalse( $changed->matches( $stored ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function total_fields(): array {
		return [
			'billing_total'  => [ 'billing_total' ],
			'discount_total' => [ 'discount_total' ],
			'shipping_total' => [ 'shipping_total' ],
			'tax_total'      => [ 'tax_total' ],
		];
	}

	public function test_added_removed_and_reordered_rows_do_not_match(): void {
		$stored = $this->store_payload( $this->make_snapshot( self::ITEMS, self::TOTALS )->to_payload() );

		$this->assertFalse( $this->make_snapshot( array_merge( self::ITEMS, [ self::ITEMS[0] ] ), self::TOTALS )->matches( $stored ), 'Added.' );
		$this->assertFalse( $this->make_snapshot( [ self::ITEMS[0] ], self::TOTALS )->matches( $stored ), 'Removed.' );
		$this->assertFalse( $this->make_snapshot( array_reverse( self::ITEMS ), self::TOTALS )->matches( $stored ), 'Reordered.' );
	}

	public function test_another_version_does_not_match(): void {
		$snapshot = $this->make_snapshot( self::ITEMS, self::TOTALS );

		$this->assertFalse( $snapshot->matches( $this->store_payload( $snapshot->to_payload(), ItemsSnapshot::SCHEMA_VERSION + 1 ) ) );
	}

	/**
	 * @dataProvider malformed_payloads
	 *
	 * @param array<string, mixed> $payload Stored payload.
	 */
	public function test_a_malformed_payload_does_not_match( array $payload ): void {
		$free = array_fill_keys( array_keys( self::TOTALS ), '0' );

		$this->assertFalse( $this->make_snapshot( [], $free )->matches( $this->store_payload( $payload ) ) );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function malformed_payloads(): array {
		$free = array_fill_keys( array_keys( self::TOTALS ), '0' );

		return [
			'empty'                => [ [] ],
			'no totals'            => [ [ 'items' => [] ] ],
			'no items'             => [ $free ],
			'items not a list'     => [ [ 'items' => 'Coffee' ] + $free ],
			'a row not an array'   => [ [ 'items' => [ 'Coffee' ] ] + $free ],
			'a total not a number' => [ [ 'items' => [] ] + array_merge( $free, [ 'tax_total' => [ '0' ] ] ) ],
		];
	}

	/**
	 * The snapshot of a new contract with these lines and totals, as read from storage.
	 *
	 * @param array<int, array<string, mixed>> $items  Item rows.
	 * @param array<string, string>            $totals Totals.
	 */
	private function make_snapshot( array $items, array $totals ): ItemsSnapshot {
		$contract = $this->create_released_contract( $this->get_contract_args( $items, $totals ) );

		return ItemsSnapshot::from_contract( $contract, (array) $contract->get_items() );
	}

	/**
	 * Contract fields with these lines and totals.
	 *
	 * @param array<int, array<string, mixed>> $items  Item rows.
	 * @param array<string, string>            $totals Totals.
	 * @return array<string, mixed>
	 */
	private function get_contract_args( array $items, array $totals ): array {
		return [
			'extension_slug' => Package::EXTENSION_SLUG,
			'currency'       => 'USD',
			'start_gmt'      => '2026-01-01 00:00:00',
			'items'          => $items,
		] + $totals;
	}

	/**
	 * Store `$payload` as an items snapshot of a new contract and read it again.
	 *
	 * @param array<string, mixed> $payload        Payload.
	 * @param int                  $schema_version Payload version.
	 */
	private function store_payload( array $payload, int $schema_version = ItemsSnapshot::SCHEMA_VERSION ): SnapshotView {
		$contract_id = $this->seed_contract();
		$lock        = $this->hold_lock( $contract_id );
		Contracts::add_snapshot(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'type'           => SnapshotType::ITEMS,
				'schema_version' => $schema_version,
				'payload'        => $payload,
			],
			$lock
		);
		$lock->release();

		return Contracts::get_snapshots( $contract_id )[0];
	}
}
