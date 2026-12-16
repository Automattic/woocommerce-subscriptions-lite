<?php
/**
 * Integration tests for the saved plan terms.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Plans;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Order_Item_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot
 */
final class PlanSnapshotTest extends LiteIntegrationTestCase {

	public function test_a_round_trip_through_an_order_line_keeps_types_and_nulls(): void {
		$plan     = $this->make_discounted_plan();
		$expected = PlanSnapshot::from_plan( $plan )->to_array();
		$snapshot = PlanSnapshot::from_order_item( $this->save_line_meta( $expected ) );

		$this->assertInstanceOf( PlanSnapshot::class, $snapshot );
		$this->assertSame( $expected, $snapshot->to_array() );
		$this->assert_terms_of( $plan, $snapshot );
	}

	public function test_a_round_trip_through_an_engine_snapshot_keeps_types_and_nulls(): void {
		$plan     = $this->make_discounted_plan();
		$expected = PlanSnapshot::from_plan( $plan );
		$snapshot = PlanSnapshot::from_view( $this->store_snapshot( $expected->to_payload() ) );

		// JSON storage may reorder keys, so the types are checked one by one.
		$billing_policy = $snapshot->to_payload()['billing_policy'];
		$this->assertEquals( $expected->to_array(), $snapshot->to_array() );
		$this->assertIsArray( $billing_policy );
		$this->assertSame( 2, $billing_policy['interval'] );
		$this->assertArrayHasKey( 'max_cycles', $billing_policy );
		$this->assertNull( $billing_policy['max_cycles'] );
		$this->assertSame(
			[
				'type'  => PricingTerms::TYPE_PERCENTAGE,
				'value' => 12.5,
			],
			$snapshot->get_pricing_terms()->get_discount()
		);
		$this->assert_terms_of( $plan, $snapshot );
	}

	public function test_a_plan_without_pricing_has_empty_pricing_terms(): void {
		$snapshot = PlanSnapshot::from_plan( $this->make_plan() );

		$this->assertNull( $snapshot->to_payload()['pricing_policy'] );
		$this->assertNull( $snapshot->get_pricing_terms()->get_discount() );
		$this->assertInstanceOf( BillingTerms::class, $snapshot->get_billing_terms() );
	}

	public function test_a_line_without_the_meta_has_no_terms(): void {
		$this->assertNull( PlanSnapshot::from_order_item( new WC_Order_Item_Product() ) );
	}

	/**
	 * @dataProvider unreadable_line_meta
	 *
	 * @param mixed $saved Line meta value.
	 */
	public function test_unreadable_line_meta_has_no_terms( $saved ): void {
		$this->assertNull( PlanSnapshot::from_order_item( $this->save_line_meta( $saved ) ) );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function unreadable_line_meta(): array {
		$payload = [ 'selling_plan_id' => 5 ];

		return [
			'not an array'         => [ '5' ],
			'no version'           => [ [ 'payload' => $payload ] ],
			'version of 0'         => [
				[
					'schema_version' => 0,
					'payload'        => $payload,
				],
			],
			'version not an int'   => [
				[
					'schema_version' => '1',
					'payload'        => $payload,
				],
			],
			'no payload'           => [ [ 'schema_version' => 1 ] ],
			'payload not an array' => [
				[
					'schema_version' => 1,
					'payload'        => 'month',
				],
			],
			'no plan id'           => [
				[
					'schema_version' => 1,
					'payload'        => [ 'name' => 'Monthly' ],
				],
			],
			'plan id of 0'         => [
				[
					'schema_version' => 1,
					'payload'        => [ 'selling_plan_id' => 0 ],
				],
			],
		];
	}

	public function test_a_newer_version_is_read_for_the_fields_it_shares(): void {
		$plan    = $this->make_discounted_plan();
		$payload = PlanSnapshot::from_plan( $plan )->to_payload();
		$version = PlanSnapshot::SCHEMA_VERSION + 1;
		$this->capture_log();

		$snapshot = PlanSnapshot::from_view( $this->store_snapshot( $payload + [ 'gift_wrap' => true ], $version ) );

		$this->assertTrue( $snapshot->is_newer_version() );
		$this->assert_terms_of( $plan, $snapshot );
		$copy = $snapshot->to_array();
		$this->assertSame( $version, $copy['schema_version'], 'Copied terms keep their version.' );
		$this->assertTrue( $copy['payload']['gift_wrap'], 'Copied terms keep the fields this version does not read.' );
		$this->assertSame( [], $this->logged_messages );
	}

	public function test_a_newer_version_is_copied_unchanged_even_where_this_version_cannot_read_it(): void {
		$payload = [
			'selling_plan_id' => 'plan-7',
			'billing_policy'  => [ 'interval' => 1 ],
			'pricing_policy'  => 'ref:42',
		];

		$snapshot = PlanSnapshot::from_view( $this->store_snapshot( $payload, PlanSnapshot::SCHEMA_VERSION + 1 ) );

		$this->assertSame( 0, $snapshot->get_selling_plan_id() );
		$this->assertSame( $payload, $snapshot->to_payload() );
	}

	public function test_the_current_version_is_not_newer(): void {
		$this->assertFalse( PlanSnapshot::from_plan( $this->make_plan() )->is_newer_version() );
	}

	public function test_a_payload_with_missing_or_wrongly_typed_fields_reads_as_empty(): void {
		$snapshot = PlanSnapshot::from_view(
			$this->store_snapshot(
				[
					'name'           => [ 'Monthly' ],
					'pricing_policy' => 'none',
				]
			)
		);

		$this->assertSame( 0, $snapshot->get_selling_plan_id() );
		$this->assertNull( $snapshot->get_billing_terms() );
		$this->assertNull( $snapshot->get_pricing_terms()->get_discount() );
	}

	/**
	 * A fortnightly plan with a trial, no cycle limit and 12.5% off.
	 */
	private function make_discounted_plan(): PlanView {
		return $this->make_plan(
			'week',
			2,
			null,
			[
				'name'           => 'Fortnightly "Café"',
				'billing_policy' => [
					'period'         => 'week',
					'interval'       => 2,
					'max_cycles'     => null,
					'trial_duration' => [
						'length' => 7,
						'unit'   => 'day',
					],
				],
				'pricing_policy' => [
					'discount' => [
						'type'  => PricingTerms::TYPE_PERCENTAGE,
						'value' => 12.5,
					],
				],
			]
		);
	}

	/**
	 * Assert the snapshot reads as the terms of `$plan`.
	 *
	 * @param PlanView     $plan     Plan.
	 * @param PlanSnapshot $snapshot Saved terms.
	 */
	private function assert_terms_of( PlanView $plan, PlanSnapshot $snapshot ): void {
		$this->assertSame( $plan->get_id(), $snapshot->get_selling_plan_id() );
		$this->assertSame( $plan->get_name(), $snapshot->to_payload()['name'] );
		$this->assertEquals( BillingTerms::from_plan( $plan ), $snapshot->get_billing_terms() );
		$this->assertEquals( PricingTerms::from_plan( $plan ), $snapshot->get_pricing_terms() );
	}

	/**
	 * Save `$value` as a line's plan snapshot meta and read the line again.
	 *
	 * @param mixed $value Meta value.
	 */
	private function save_line_meta( $value ): WC_Order_Item_Product {
		$order = $this->create_subscription_order( 1 );
		$items = $order->get_items();
		$item  = reset( $items );
		$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
		$item->update_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, $value );
		$item->save();

		return new WC_Order_Item_Product( $item->get_id() );
	}

	/**
	 * Store `$payload` as a plan snapshot of a new contract and read it again.
	 *
	 * @param array<string, mixed> $payload        Payload.
	 * @param int                  $schema_version Payload version.
	 */
	private function store_snapshot( array $payload, int $schema_version = PlanSnapshot::SCHEMA_VERSION ): SnapshotView {
		return $this->add_snapshot_with_lock(
			$this->seed_contract(),
			[
				'schema_version' => $schema_version,
				'payload'        => $payload,
			]
		);
	}
}
