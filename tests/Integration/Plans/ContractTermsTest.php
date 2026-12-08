<?php
/**
 * Integration tests for the plan terms a contract keeps.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Plans;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms
 */
final class ContractTermsTest extends LiteIntegrationTestCase {

	public function test_stored_terms_are_linked_and_read_back(): void {
		$plan        = $this->make_plan( 'week', 2 );
		$contract_id = $this->seed_contract();
		$lock        = $this->hold_lock( $contract_id );
		$stored      = ContractTerms::store( $lock, PlanSnapshot::from_plan( $plan ) );
		$lock->release();

		$this->assertInstanceOf( ContractView::class, $stored );
		foreach ( [ $stored, $this->get_contract( $contract_id ) ] as $contract ) {
			$snapshot = ContractTerms::get_snapshot_for( $contract );
			$this->assertInstanceOf( PlanSnapshot::class, $snapshot );
			$this->assertSame( $plan->get_id(), $snapshot->get_selling_plan_id() );
			$this->assertEquals( BillingTerms::from_plan( $plan ), ContractTerms::get_billing_terms_for( $contract ) );
		}

		$view = $this->get_contract( $contract_id )->get_plan_snapshot();
		$this->assertInstanceOf( SnapshotView::class, $view );
		$this->assertSame( SnapshotType::PLAN, $view->get_type() );
		$this->assertSame( $plan->get_id(), $view->get_parent_id() );
		$this->assertSame( PlanSnapshot::SCHEMA_VERSION, $view->get_schema_version() );
	}

	public function test_new_terms_replace_the_linked_ones_and_keep_the_old_snapshot(): void {
		$contract_id = $this->seed_contract();
		$this->store_terms( $contract_id, $this->make_plan( 'week' ) );
		$this->store_terms( $contract_id, $this->make_plan( 'month', 3 ) );

		$terms = ContractTerms::get_billing_terms_for( $this->get_contract( $contract_id ) );

		$this->assertInstanceOf( BillingTerms::class, $terms );
		$this->assertSame( 'month', $terms->get_period() );
		$this->assertSame( 3, $terms->get_interval() );
		$this->assertCount( 2, Contracts::get_snapshots( $contract_id, [ 'type' => SnapshotType::PLAN ] ) );
	}

	public function test_storing_terms_on_a_deleted_contract_returns_null(): void {
		global $wpdb;

		$plan        = $this->make_plan();
		$contract_id = $this->seed_contract();
		$lock        = $this->hold_lock( $contract_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), [ 'id' => $contract_id ] );

		$this->assertNull( ContractTerms::store( $lock, PlanSnapshot::from_plan( $plan ) ) );
	}

	public function test_a_contract_without_linked_terms_has_none(): void {
		$plan     = $this->make_plan();
		$contract = $this->get_contract( $this->seed_contract( [ 'selling_plan_id' => $plan->get_id() ] ) );

		$this->assertNull( ContractTerms::get_snapshot_for( $contract ) );
		$this->assertNull( ContractTerms::get_billing_terms_for( $contract ) );
	}

	public function test_a_contract_whose_snapshot_row_is_missing_has_no_terms(): void {
		global $wpdb;

		$contract_id = $this->seed_contract();
		$this->store_terms( $contract_id, $this->make_plan() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS ), [ 'contract_id' => $contract_id ] );

		$contract = $this->get_contract( $contract_id );

		$this->assertNull( ContractTerms::get_snapshot_for( $contract ) );
		$this->assertNull( ContractTerms::get_billing_terms_for( $contract ) );
	}

	public function test_terms_that_cannot_be_billed_are_no_billing_terms(): void {
		$contract_id = $this->seed_contract();
		$this->store_terms( $contract_id, $this->make_unvalidated_plan( 'fortnight' ) );

		$contract = $this->get_contract( $contract_id );

		$this->assertInstanceOf( PlanSnapshot::class, ContractTerms::get_snapshot_for( $contract ) );
		$this->assertNull( ContractTerms::get_billing_terms_for( $contract ) );
	}

	public function test_a_contract_of_another_extension_has_no_terms(): void {
		$contract_id = $this->seed_foreign_contract( 1 );
		$lock        = $this->hold_lock( $contract_id, 'test', self::FOREIGN_EXTENSION_SLUG );
		$snapshot    = Contracts::add_snapshot(
			$contract_id,
			[
				'extension_slug' => self::FOREIGN_EXTENSION_SLUG,
				'type'           => SnapshotType::PLAN,
				'schema_version' => 1,
				'payload'        => PlanSnapshot::from_plan( $this->make_plan() )->to_payload(),
			],
			$lock
		);
		Contracts::update(
			$contract_id,
			[
				'extension_slug'   => self::FOREIGN_EXTENSION_SLUG,
				'plan_snapshot_id' => $snapshot->get_id(),
			],
			$lock
		);
		$lock->release();

		$contract = $this->get_contract( $contract_id );

		$this->assertInstanceOf( SnapshotView::class, $contract->get_plan_snapshot() );
		$this->assertNull( ContractTerms::get_snapshot_for( $contract ) );
		$this->assertNull( ContractTerms::get_billing_terms_for( $contract ) );
	}

	public function test_billing_terms_follow_the_stored_billing_day_through_february_and_back(): void {
		$contract_id = $this->seed_contract();
		$this->store_terms( $contract_id, $this->make_plan( 'month', 1 ) );
		$lock = $this->hold_lock( $contract_id );
		BillingDay::store( $lock, 31 );
		$lock->release();

		$terms = ContractTerms::get_billing_terms_for( $this->get_contract( $contract_id ) );
		$this->assertInstanceOf( BillingTerms::class, $terms );

		$due    = new DateTimeImmutable( '2026-02-28 10:00:00', new DateTimeZone( 'UTC' ) );
		$period = $terms->get_period_to_bill( $due, $due );
		$end    = $period[1]->get_moment();
		$next   = $terms->get_next_due_after( $end, $end );

		$this->assertSame( '2026-03-31 10:00:00', $end->format( 'Y-m-d H:i:s' ), 'From 28 Feb back to the 31st.' );
		$this->assertSame( '2026-04-30 10:00:00', $next->get_moment()->format( 'Y-m-d H:i:s' ) );
	}

	public function test_billing_terms_without_a_valid_stored_day_keep_the_day_they_roll_from(): void {
		$contract_id = $this->seed_contract();
		$this->store_terms( $contract_id, $this->make_plan( 'month', 1 ) );
		Contracts::update_meta( $contract_id, Package::EXTENSION_SLUG, BillingDay::META_KEY, 'last' );

		$terms = ContractTerms::get_billing_terms_for( $this->get_contract( $contract_id ) );
		$this->assertInstanceOf( BillingTerms::class, $terms );

		$due    = new DateTimeImmutable( '2026-02-28 10:00:00', new DateTimeZone( 'UTC' ) );
		$period = $terms->get_period_to_bill( $due, $due );

		$this->assertSame( '2026-03-28 10:00:00', $period[1]->get_moment()->format( 'Y-m-d H:i:s' ) );
	}

	public function test_the_terms_of_listed_contracts_need_no_query(): void {
		global $wpdb;

		$customer_id = $this->create_customer();
		foreach ( [ 'week', 'month', 'year' ] as $period ) {
			$this->store_terms( $this->seed_contract( [ 'customer_id' => $customer_id ] ), $this->make_plan( $period ) );
		}
		$contracts      = Contracts::list_for_customer( $customer_id );
		$queries_before = $wpdb->num_queries;

		$periods = [];
		foreach ( $contracts as $contract ) {
			$snapshot = ContractTerms::get_snapshot_for( $contract );
			$terms    = null === $snapshot ? null : $snapshot->get_billing_terms();
			$this->assertInstanceOf( BillingTerms::class, $terms );
			$periods[] = $terms->get_period();
		}

		$this->assertEqualsCanonicalizing( [ 'week', 'month', 'year' ], $periods );
		$this->assertSame( $queries_before, $wpdb->num_queries );
	}
}
