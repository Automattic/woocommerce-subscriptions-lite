<?php
/**
 * Integration tests for the recurring amounts read from an order.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Orders;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Orders\RecurringSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Orders\RecurringSnapshot
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals
 */
final class RecurringSnapshotTest extends LiteIntegrationTestCase {

	/**
	 * A readable snapshot that renews for $33.00.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_saved(): array {
		return [
			'schema_version' => 1,
			'payload'        => [
				'billing_total'  => '33.00',
				'discount_total' => '2.00',
				'shipping_total' => '3.000000',
				'tax_total'      => '0.000000',
				'items'          => [
					[
						'item_name'    => 'Saved box',
						'item_type'    => 'line_item',
						'product_id'   => 12,
						'variation_id' => 0,
						'quantity'     => '1',
						'subtotal'     => '32',
						'total'        => '30',
						'taxes'        => [
							'total'    => [],
							'subtotal' => [],
						],
					],
				],
			],
		];
	}

	/**
	 * An unpaid order at $19.99, on a plan.
	 *
	 * @param mixed $saved Saved snapshot, or null for none.
	 */
	private function make_order( $saved ): WC_Order {
		$order = $this->create_subscription_order( $this->create_customer() );
		$this->stamp_plan( $order, $this->make_plan() );
		if ( null !== $saved ) {
			$order->update_meta_data( RecurringSnapshot::ORDER_META_KEY, $saved );
			$order->save();
		}

		return wc_get_order( $order->get_id() );
	}

	public function test_saved_amounts_are_read_back_as_written(): void {
		$snapshot = RecurringSnapshot::from_order( $this->make_order( self::get_saved() ) );

		$this->assertSame( self::get_saved(), $snapshot->to_array() );
		$this->assertSame( '33.00', $snapshot->get_totals()->get_billing_total() );
		$this->assertSame( 'Saved box', $snapshot->get_items()[0]['item_name'] );
	}

	public function test_an_order_without_saved_amounts_renews_for_its_own_lines(): void {
		$this->capture_log();
		$order    = $this->make_order( null );
		$snapshot = RecurringSnapshot::from_order( $order );

		$this->assertSame( '19.99', $snapshot->get_totals()->get_billing_total() );
		$this->assertSame( 'Monthly Coffee Box', $snapshot->get_items()[0]['item_name'] );
		$this->assertFalse( $this->has_logged( 'RecurringSnapshot' ) );

		$order->update_status( 'processing' );
		$contracts = Contracts::list_for_customer( $order->get_customer_id() );
		$this->assertCount( 1, $contracts );
		$this->assertSame( 19.99, (float) $contracts[0]->get_billing_total() );
	}

	public function test_an_edited_order_keeps_the_amounts_from_checkout(): void {
		$order = $this->make_order( self::get_saved() );
		foreach ( $order->get_items() as $item ) {
			$item->set_total( '1.00' );
			$item->save();
		}

		$this->assertSame( '33.00', RecurringSnapshot::from_order( wc_get_order( $order->get_id() ) )->get_totals()->get_billing_total() );
	}

	public function test_an_order_without_a_plan_line_renews_for_nothing_whatever_is_saved(): void {
		$order = $this->create_subscription_order( $this->create_customer() );
		$order->update_meta_data( RecurringSnapshot::ORDER_META_KEY, self::get_saved() );
		$snapshot = RecurringSnapshot::from_order( $order );

		$this->assertSame( [], $snapshot->get_items() );
		$this->assertSame( 0.0, (float) $snapshot->get_totals()->get_billing_total() );
	}

	/**
	 * Snapshots that cannot be read.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function provide_unreadable_snapshots(): array {
		$with = static function ( array $change ): array {
			return [ array_replace_recursive( self::get_saved(), $change ) ];
		};

		$without_total = self::get_saved();
		unset( $without_total['payload']['tax_total'] );
		$without_items                     = self::get_saved();
		$without_items['payload']['items'] = [];

		return [
			'not an array'              => [ 'broken' ],
			'another version'           => $with( [ 'schema_version' => 2 ] ),
			'no payload'                => [ [ 'schema_version' => 1 ] ],
			'a missing total'           => [ $without_total ],
			'a total that is a number'  => $with( [ 'payload' => [ 'billing_total' => 33 ] ] ),
			'a total that is no number' => $with( [ 'payload' => [ 'billing_total' => 'free' ] ] ),
			'no items'                  => [ $without_items ],
			'an item that is no row'    => $with( [ 'payload' => [ 'items' => [ 1 => 'box' ] ] ] ),
			'an item without a name'    => $with( [ 'payload' => [ 'items' => [ [ 'item_name' => null ] ] ] ] ),
			'an item id as a string'    => $with( [ 'payload' => [ 'items' => [ [ 'product_id' => '12' ] ] ] ] ),
			'an item with no amount'    => $with( [ 'payload' => [ 'items' => [ [ 'total' => '' ] ] ] ] ),
		];
	}

	/**
	 * @dataProvider provide_unreadable_snapshots
	 *
	 * @param mixed $saved Saved snapshot.
	 */
	public function test_unreadable_amounts_count_as_none_and_are_logged( $saved ): void {
		$order = $this->make_order( $saved );
		$this->capture_log();
		$snapshot = RecurringSnapshot::from_order( $order );

		$this->assertSame( '19.99', $snapshot->get_totals()->get_billing_total() );
		$this->assertSame( 'Monthly Coffee Box', $snapshot->get_items()[0]['item_name'] );
		$this->assertTrue( $this->has_logged( 'saved on order ' . $order->get_id() . ' cannot be read' ) );
	}
}
