<?php
/**
 * Integration tests for recording what a cycle billed.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\BilledItems;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\ItemsSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use RuntimeException;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\BilledItems
 */
final class BilledItemsTest extends LiteIntegrationTestCase {

	public function test_the_first_lines_are_stored(): void {
		$contract_id = $this->seed_contract_with_item();

		$snapshot_id = $this->store_or_reuse( $contract_id, '1' );

		$snapshots = Contracts::get_snapshots( $contract_id );
		$this->assertCount( 1, $snapshots );
		$this->assertSame( $snapshot_id, $snapshots[0]->get_id() );
		$this->assertSame( SnapshotType::ITEMS, $snapshots[0]->get_type() );
		$this->assertSame( ItemsSnapshot::SCHEMA_VERSION, $snapshots[0]->get_schema_version() );
		$this->assertNull( $snapshots[0]->get_parent_id() );
		$this->assertSame( '19.99000000', $snapshots[0]->get_payload()['billing_total'] );
	}

	public function test_equal_lines_reuse_the_newest_snapshot_even_when_no_cycle_links_to_it(): void {
		$contract_id = $this->seed_contract_with_item();
		$snapshot_id = $this->store_or_reuse( $contract_id, '1' );
		$this->store_terms( $contract_id, $this->make_plan() );

		$this->assertSame( $snapshot_id, $this->store_or_reuse( $contract_id, '1.0000' ) );
		$this->assertCount( 1, $this->get_items_snapshots( $contract_id ) );
	}

	public function test_lines_that_change_and_change_back_give_three_snapshots(): void {
		$contract_id = $this->seed_contract_with_item();

		$ids = [
			$this->store_or_reuse( $contract_id, '1' ),
			$this->store_or_reuse( $contract_id, '2' ),
			$this->store_or_reuse( $contract_id, '1' ),
		];

		$this->assertCount( 3, array_unique( $ids ) );
		$this->assertCount( 3, $this->get_items_snapshots( $contract_id ) );
	}

	public function test_a_failed_read_throws_and_stores_nothing(): void {
		$contract_id = $this->seed_contract_with_item();
		$contract    = $this->get_contract( $contract_id );
		$lock        = $this->hold_lock( $contract_id );
		$this->fail_next_query( '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS ), '/' ) . ' /' );

		try {
			BilledItems::store_or_reuse( $lock, $contract, (array) $contract->get_items() );
			$this->fail( 'A failed read throws.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( [], $this->get_items_snapshots( $contract_id ) );
		}
	}

	/**
	 * Record the contract's lines with `$quantity` as billed.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $quantity    Billed quantity.
	 * @return int Snapshot id.
	 */
	private function store_or_reuse( int $contract_id, string $quantity ): int {
		$contract = $this->get_contract( $contract_id );
		$items    = (array) $contract->get_items();

		$items[0]['quantity'] = $quantity;

		$lock        = $this->hold_lock( $contract_id );
		$snapshot_id = BilledItems::store_or_reuse( $lock, $contract, $items );
		$lock->release();

		return $snapshot_id;
	}

	/**
	 * The contract's items snapshots, newest first.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<int, \Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView>
	 */
	private function get_items_snapshots( int $contract_id ): array {
		return Contracts::get_snapshots( $contract_id, [ 'type' => SnapshotType::ITEMS ] );
	}

	/**
	 * A contract with one item.
	 *
	 * @return int Contract id.
	 */
	private function seed_contract_with_item(): int {
		return $this->seed_contract(
			[
				'items' => [
					[
						'item_name' => 'Coffee',
						'item_type' => 'line_item',
						'quantity'  => '1',
						'subtotal'  => '19.99',
						'total'     => '19.99',
					],
				],
			]
		);
	}
}
