<?php
/**
 * Integration tests for EngineDataProvider against the real engine.
 *
 * Contracts are seeded through the production checkout path (order -> Lite's
 * checkout mapping -> engine contracts facade) and read back through the provider over the real facade - no seams,
 * no doubles. Restores the coverage retired with the stub-based suite.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\EngineDataProvider;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\EngineDataProvider
 */
final class EngineDataProviderTest extends LiteIntegrationTestCase {

	/**
	 * System under test.
	 *
	 * @var EngineDataProvider
	 */
	private $provider;

	public function set_up(): void {
		parent::set_up();
		$this->provider = new EngineDataProvider();
	}

	public function test_list_rows_carry_the_canonical_row_shape(): void {
		$customer_id = $this->create_customer();
		$this->create_contract( $customer_id );

		$rows = $this->provider->get_contracts_for_customer( $customer_id );

		$this->assertCount( 1, $rows );
		$this->assertSame(
			[ 'id', 'status', 'billing_total', 'currency', 'billing_period', 'billing_interval', 'next_payment_gmt', 'payment_method' ],
			array_keys( $rows[0] )
		);
		$this->assertSame( 'active', $rows[0]['status'] );
		$this->assertSame( 'USD', $rows[0]['currency'] );
	}

	public function test_detail_extends_the_row_with_dates_totals_items_and_addresses(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id );

		$detail = $this->provider->get_contract( $contract_id, $customer_id );

		$this->assertIsArray( $detail );
		foreach ( [ 'start_gmt', 'end_gmt', 'last_payment_gmt', 'discount_total', 'shipping_total', 'tax_total', 'items', 'addresses' ] as $key ) {
			$this->assertArrayHasKey( $key, $detail );
		}
		$this->assertSame( $contract_id, $detail['id'] );
	}

	public function test_items_are_normalized_to_the_canonical_shape(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract(
			$customer_id,
			[
				'product_name' => 'Weekly Veg Box',
				'price'        => '19.99',
				'quantity'     => 2,
			]
		);

		$detail = $this->provider->get_contract( $contract_id, $customer_id );

		$this->assertCount( 1, $detail['items'] );
		$item = $detail['items'][0];
		$this->assertSame( [ 'name', 'quantity', 'subtotal', 'total' ], array_keys( $item ) );
		$this->assertSame( 'Weekly Veg Box', $item['name'] );
		$this->assertSame( 2.0, $item['quantity'] );
		// Decimal columns read back with full storage precision; the ViewModel's
		// money formatter owns display rounding.
		$this->assertSame( 39.98, (float) $item['subtotal'] );
	}

	public function test_addresses_are_reduced_to_wc_field_arrays(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id );

		$addresses = $this->provider->get_contract( $contract_id, $customer_id )['addresses'];

		$this->assertArrayHasKey( 'billing', $addresses );
		$this->assertArrayHasKey( 'shipping', $addresses );
		$this->assertSame( 'Ada', $addresses['billing']['first_name'] );
		$this->assertSame( 'ada@example.com', $addresses['billing']['email'] );
		$this->assertSame( '1 Engine Court', $addresses['shipping']['address_1'] );
		$this->assertArrayNotHasKey( 'email', $addresses['shipping'], 'Shipping carries no email.' );
		$this->assertArrayNotHasKey( 'company', $addresses['billing'], 'Empty fields are dropped.' );
	}

	public function test_related_orders_carry_the_canonical_order_shape_and_window(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id );
		$this->create_renewal_order( $contract_id, $customer_id, [ 'date_created' => '2026-03-01 00:00:00' ] );
		$this->create_renewal_order( $contract_id, $customer_id, [ 'date_created' => '2026-04-01 00:00:00' ] );
		$this->create_renewal_order( $contract_id, $customer_id, [ 'date_created' => '2026-05-01 00:00:00' ] );

		// The origin order is linked by the checkout factory, so it counts as a
		// related order alongside the three renewals - exactly as in production.
		$all = $this->provider->get_related_orders( $contract_id, 10 );
		$this->assertCount( 4, $all['orders'] );
		$this->assertFalse( $all['has_more'] );
		$this->assertSame(
			[ 'number', 'date_gmt', 'status', 'status_label', 'total', 'view_url' ],
			array_keys( $all['orders'][0] )
		);

		$window = $this->provider->get_related_orders( $contract_id, 2, 1 );
		$this->assertCount( 2, $window['orders'], 'limit/offset window through to the read.' );
		$this->assertTrue( $window['has_more'] );
	}

	public function test_list_cadence_is_read_from_each_contracts_saved_terms(): void {
		$customer_id = $this->create_customer();
		$this->create_contract(
			$customer_id,
			[
				'period'   => 'year',
				'interval' => 1,
			]
		);
		$this->create_contract(
			$customer_id,
			[
				'period'   => 'week',
				'interval' => 2,
			]
		);

		$rows    = $this->provider->get_contracts_for_customer( $customer_id );
		$cadence = array_map(
			static function ( array $row ): string {
				return $row['billing_interval'] . ' ' . $row['billing_period'];
			},
			$rows
		);

		sort( $cadence );
		$this->assertSame( [ '1 year', '2 week' ], $cadence );
	}

	/**
	 * @testWith ["edited"]
	 *           ["archived"]
	 *           ["deleted"]
	 *
	 * @param string $change What happened to the plan.
	 */
	public function test_the_saved_cadence_is_kept_after_the_plan_changes( string $change ): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract(
			$customer_id,
			[
				'period'   => 'week',
				'interval' => 2,
			]
		);
		$this->change_plan( (int) $this->get_contract( $contract_id )->get_selling_plan_id(), $change );
		$this->fail_every_query( self::plan_read() );

		$detail = $this->provider->get_contract( $contract_id, $customer_id );
		$rows   = $this->provider->get_contracts_for_customer( $customer_id );

		$this->assertSame( 'week', $detail['billing_period'] );
		$this->assertSame( 2, $detail['billing_interval'] );
		$this->assertSame( 'week', $rows[0]['billing_period'] );
		$this->assertSame( 2, $rows[0]['billing_interval'] );
	}

	public function test_cadence_is_empty_without_saved_terms(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id );
		$this->remove_terms( $contract_id );

		$detail = $this->provider->get_contract( $contract_id, $customer_id );
		$rows   = $this->provider->get_contracts_for_customer( $customer_id );

		$this->assertSame( '', $detail['billing_period'] );
		$this->assertSame( 0, $detail['billing_interval'] );
		$this->assertSame( '', $rows[0]['billing_period'] );
		$this->assertSame( 0, $rows[0]['billing_interval'] );
	}

	public function test_the_list_runs_as_many_queries_for_three_contracts_as_for_one(): void {
		global $wpdb;

		$customer_id = $this->create_customer();
		$this->create_contract( $customer_id );
		$before = $wpdb->num_queries;
		$this->assertCount( 1, $this->provider->get_contracts_for_customer( $customer_id ) );
		$for_one = $wpdb->num_queries - $before;
		$this->create_contract( $customer_id );
		$this->create_contract( $customer_id );

		$before = $wpdb->num_queries;
		$this->assertCount( 3, $this->provider->get_contracts_for_customer( $customer_id ) );

		$this->assertSame( $for_one, $wpdb->num_queries - $before );
	}

	public function test_a_payable_order_for_someone_else_has_no_payment_link(): void {
		$customer_id = $this->create_customer();
		$id          = $this->create_contract( $customer_id, [ 'status' => ContractStatus::PAST_DUE ] );
		$this->create_renewal_order(
			$id,
			$this->create_customer(),
			[
				'status'       => 'failed',
				'cycle_status' => CycleStatus::FAILED,
			]
		);
		$detail = ( new EngineDataProvider() )->get_contract( $id, $customer_id );
		$this->assertTrue( $detail['needs_immediate_cancellation'] );
		$this->assertTrue( $detail['has_unpaid_renewal'] );
		$this->assertSame( '', $detail['unpaid_order_pay_url'] );
	}

	public function test_drafts_are_hidden_from_the_customer(): void {
		$customer_id = $this->create_customer();
		$active_id   = $this->create_contract( $customer_id );
		$draft       = $this->create_released_contract(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'customer_id'    => $customer_id,
				'status'         => 'draft',
			]
		);
		$draft_id    = $draft->get_id();

		$rows = $this->provider->get_contracts_for_customer( $customer_id );

		$this->assertSame( [ $active_id ], array_column( $rows, 'id' ) );
		$this->assertNull( $this->provider->get_contract( $draft_id, $customer_id ) );
		$this->assertNotNull( $this->provider->get_contract( $active_id, $customer_id ) );
	}

	public function test_a_draft_inside_the_page_window_does_not_shorten_the_page(): void {
		$customer_id = $this->create_customer();
		$older_id    = $this->create_contract( $customer_id );
		$this->create_released_contract(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'customer_id'    => $customer_id,
			]
		);
		$newer_id = $this->create_contract( $customer_id );

		// The portal's next-page probe asks for one row more than it shows.
		$this->assertSame( [ $newer_id, $older_id ], array_column( $this->provider->get_contracts_for_customer( $customer_id, 2, 0 ), 'id' ) );
		$this->assertSame( [ $older_id ], array_column( $this->provider->get_contracts_for_customer( $customer_id, 1, 1 ), 'id' ) );
	}

	public function test_get_contract_is_ownership_asymmetric(): void {
		$customer_id = $this->create_customer();
		$stranger_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id );

		$this->assertNull( $this->provider->get_contract( $contract_id, $stranger_id ), 'Foreign-owned reads null.' );
		$this->assertNull( $this->provider->get_contract( 999999, $customer_id ), 'Unknown id reads null.' );
		$this->assertIsArray( $this->provider->get_contract( $contract_id, $customer_id ) );
	}

	public function test_list_windows_with_limit_and_offset(): void {
		$customer_id = $this->create_customer();
		$this->create_contract( $customer_id );
		$this->create_contract( $customer_id );
		$this->create_contract( $customer_id );

		$this->assertCount( 3, $this->provider->get_contracts_for_customer( $customer_id ) );
		$this->assertCount( 2, $this->provider->get_contracts_for_customer( $customer_id, 2, 0 ) );
		$this->assertCount( 1, $this->provider->get_contracts_for_customer( $customer_id, 2, 2 ) );
	}

	public function test_contracts_of_another_extension_are_left_out_of_the_list(): void {
		$customer_id = $this->create_customer();
		$lite_id     = $this->create_contract( $customer_id );
		$this->seed_foreign_contract( $customer_id );

		$this->assertSame( [ $lite_id ], array_column( $this->provider->get_contracts_for_customer( $customer_id ), 'id' ) );
	}

	public function test_a_customer_with_only_foreign_contracts_gets_an_empty_list(): void {
		$customer_id = $this->create_customer();
		$this->seed_foreign_contract( $customer_id );
		$this->seed_foreign_contract( $customer_id, [ 'status' => ContractStatus::SUSPENDED ] );

		$this->assertSame( [], $this->provider->get_contracts_for_customer( $customer_id ) );
	}

	public function test_mixed_paging_windows_count_only_lite_contracts(): void {
		$customer_id = $this->create_customer();
		$oldest_id   = $this->create_contract( $customer_id );
		$this->seed_foreign_contract( $customer_id );
		$middle_id = $this->create_contract( $customer_id );
		$this->seed_foreign_contract( $customer_id );
		$newest_id = $this->create_contract( $customer_id );
		$this->seed_foreign_contract( $customer_id );

		$this->assertSame( [ $newest_id, $middle_id ], array_column( $this->provider->get_contracts_for_customer( $customer_id, 2, 0 ), 'id' ) );
		$this->assertSame( [ $oldest_id ], array_column( $this->provider->get_contracts_for_customer( $customer_id, 2, 2 ), 'id' ) );
		$this->assertSame( [], $this->provider->get_contracts_for_customer( $customer_id, 2, 3 ) );
	}

	public function test_get_contract_reads_a_foreign_contract_of_the_same_customer_as_not_found(): void {
		$customer_id = $this->create_customer();
		$foreign_id  = $this->seed_foreign_contract( $customer_id );

		$this->assertNull( $this->provider->get_contract( $foreign_id, $customer_id ) );
	}
}
