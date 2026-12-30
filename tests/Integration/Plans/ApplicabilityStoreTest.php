<?php
/**
 * Integration tests for the applicability store.
 *
 * Meta I/O runs against the real postmeta table: round trips per mode, the
 * plan-row reconciliation (stale rows removed, externally duplicated rows
 * collapsed), and the all-or-nothing write validation - a rejected write must
 * leave zero meta behind.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Plans;

use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use InvalidArgumentException;
use WC_Product_External;
use WC_Product_Simple;
use WC_Product_Variable;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore
 */
final class ApplicabilityStoreTest extends LiteIntegrationTestCase {

	/**
	 * Create a saved simple product.
	 */
	private function simple_product_id(): int {
		$product = new WC_Product_Simple();
		$product->set_name( 'Coffee beans' );
		$product->set_regular_price( '24.00' );

		return (int) $product->save();
	}

	/**
	 * Persist a Lite-owned plan and return its id.
	 */
	private function plan_id(): int {
		return (int) $this->make_plan()->get_id();
	}

	/**
	 * Read the raw plan-id meta rows as ints.
	 *
	 * @param int $product_id Product id.
	 * @return array<int, int>
	 */
	private function plan_id_rows( int $product_id ): array {
		$rows = get_post_meta( $product_id, ApplicabilityStore::META_PLAN_IDS, false );

		$ids = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$ids[] = is_scalar( $row ) ? (int) $row : 0;
		}

		return $ids;
	}

	public function test_fresh_product_returns_defaults(): void {
		$store         = new ApplicabilityStore();
		$applicability = $store->get( $this->simple_product_id() );

		$this->assertSame( ProductApplicability::MODE_DISABLE, $applicability->get_mode() );
		$this->assertSame( [], $applicability->get_plan_ids() );
		$this->assertTrue( $applicability->allows_one_time() );
	}

	public function test_disable_round_trips(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_DISABLE, [], false ) );
		$fetched = $store->get( $product_id );

		$this->assertSame( ProductApplicability::MODE_DISABLE, $fetched->get_mode() );
		$this->assertSame( [], $fetched->get_plan_ids() );
		$this->assertFalse( $fetched->allows_one_time() );
	}

	public function test_inherit_all_round_trips(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$fetched = $store->get( $product_id );

		$this->assertSame( ProductApplicability::MODE_INHERIT_ALL, $fetched->get_mode() );
		$this->assertSame( [], $fetched->get_plan_ids() );
		$this->assertTrue( $fetched->allows_one_time() );
	}

	public function test_inherit_select_round_trips(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();
		$first_id   = $this->plan_id();
		$second_id  = $this->plan_id();

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $first_id, $second_id ], false ) );
		$fetched = $store->get( $product_id );

		$this->assertSame( ProductApplicability::MODE_INHERIT_SELECT, $fetched->get_mode() );
		$this->assertSame( [ $first_id, $second_id ], $fetched->get_plan_ids() );
		$this->assertFalse( $fetched->allows_one_time() );
	}

	public function test_switching_select_to_all_clears_plan_rows(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $this->plan_id(), $this->plan_id() ] ) );
		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$this->assertSame( [], $this->plan_id_rows( $product_id ) );
		$this->assertSame( ProductApplicability::MODE_INHERIT_ALL, $store->get( $product_id )->get_mode() );
	}

	public function test_plan_ids_are_stored_one_row_each(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();
		$plan_ids   = [ $this->plan_id(), $this->plan_id(), $this->plan_id() ];

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, $plan_ids ) );

		$this->assertSame( $plan_ids, $this->plan_id_rows( $product_id ) );
	}

	public function test_reconcile_removes_stale_rows_and_adds_missing_ones(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();
		$stale_id   = $this->plan_id();
		$kept_id    = $this->plan_id();
		$added_id   = $this->plan_id();

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $stale_id, $kept_id ] ) );
		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $kept_id, $added_id ] ) );

		$this->assertEqualsCanonicalizing( [ $kept_id, $added_id ], $this->plan_id_rows( $product_id ) );
		$this->assertEqualsCanonicalizing( [ $kept_id, $added_id ], $store->get( $product_id )->get_plan_ids() );
	}

	public function test_reconcile_collapses_externally_duplicated_rows(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();
		$plan_id    = $this->plan_id();

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ] ) );
		add_post_meta( $product_id, ApplicabilityStore::META_PLAN_IDS, $plan_id );

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ] ) );

		$this->assertSame( [ $plan_id ], $this->plan_id_rows( $product_id ) );
	}

	public function test_set_rejects_unknown_product(): void {
		$this->expectException( InvalidArgumentException::class );

		( new ApplicabilityStore() )->set( 999999, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
	}

	public function test_set_rejects_a_variation_id(): void {
		[ $parent_id, $variation_id ] = $this->make_variable_product();

		$store = new ApplicabilityStore();

		try {
			$store->set( $variation_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
			$this->fail( 'Expected InvalidArgumentException for a variation id.' );
		} catch ( InvalidArgumentException $e ) {
			// Nothing was written - the parent still reads as default.
			$this->assertSame( ProductApplicability::MODE_DISABLE, $store->get( $parent_id )->get_mode() );
		}
	}

	public function test_set_rejects_product_types_that_cannot_carry_applicability(): void {
		$product = new WC_Product_External();
		$product->set_name( 'Affiliate gadget' );
		$product_id = (int) $product->save();

		$store = new ApplicabilityStore();

		try {
			$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
			$this->fail( 'Expected InvalidArgumentException for an external product.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertSame( [], get_post_meta( $product_id, ApplicabilityStore::META_APPLY_MODE, false ) );
		}
	}

	public function test_set_rejects_nonexistent_plan_id_and_writes_nothing(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();

		try {
			$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ 999999 ] ) );
			$this->fail( 'Expected InvalidArgumentException for a nonexistent plan id.' );
		} catch ( InvalidArgumentException $e ) {
			$fetched = $store->get( $product_id );
			$this->assertSame( ProductApplicability::MODE_DISABLE, $fetched->get_mode() );
			$this->assertSame( [], $fetched->get_plan_ids() );
		}
	}

	public function test_set_rejects_plan_owned_by_another_slug_and_writes_nothing(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();
		$foreign_id = (int) $this->make_plan( 'month', 1, null, [ 'extension_slug' => 'another-extension' ] )->get_id();

		try {
			$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $foreign_id ] ) );
			$this->fail( 'Expected InvalidArgumentException for a foreign-slug plan id.' );
		} catch ( InvalidArgumentException $e ) {
			$fetched = $store->get( $product_id );
			$this->assertSame( ProductApplicability::MODE_DISABLE, $fetched->get_mode() );
			$this->assertSame( [], $fetched->get_plan_ids() );
		}
	}

	public function test_set_rejects_mixed_valid_and_invalid_plan_selection_and_writes_nothing(): void {
		$store       = new ApplicabilityStore();
		$product_id  = $this->simple_product_id();
		$own_plan_id = $this->plan_id();
		$foreign_id  = (int) $this->make_plan( 'month', 1, null, [ 'extension_slug' => 'another-extension' ] )->get_id();

		try {
			$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $own_plan_id, $foreign_id, 999999 ] ) );
			$this->fail( 'Expected InvalidArgumentException for a selection mixing valid, foreign, and unknown plan ids.' );
		} catch ( InvalidArgumentException $e ) {
			// All-or-nothing: the valid id was not written either.
			$fetched = $store->get( $product_id );
			$this->assertSame( ProductApplicability::MODE_DISABLE, $fetched->get_mode() );
			$this->assertSame( [], $fetched->get_plan_ids() );
			$this->assertSame( [], get_post_meta( $product_id, ApplicabilityStore::META_APPLY_MODE, false ) );
			$this->assertSame( [], get_post_meta( $product_id, ApplicabilityStore::META_PLAN_IDS, false ) );
		}
	}

	public function test_set_rejects_a_deleted_plan_id(): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();
		$deleted_id = $this->plan_id();
		$this->delete_plan( $deleted_id );

		try {
			$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $deleted_id ] ) );
			$this->fail( 'Expected InvalidArgumentException for a deleted plan id.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertSame( ProductApplicability::MODE_DISABLE, $store->get( $product_id )->get_mode() );
			// All-or-nothing at the DB level: no mode or plan-id rows behind the facade.
			$this->assertSame( [], get_post_meta( $product_id, ApplicabilityStore::META_APPLY_MODE, false ) );
			$this->assertSame( [], get_post_meta( $product_id, ApplicabilityStore::META_PLAN_IDS, false ) );
		}
	}

	public function test_a_product_without_applicability_is_not_on_plans(): void {
		$this->simple_product_id();

		$this->assertFalse( ( new ApplicabilityStore() )->has_product_on_plans() );
	}

	public function test_a_product_with_plans_disabled_is_not_on_plans(): void {
		$store = new ApplicabilityStore();
		$store->set( $this->simple_product_id(), new ProductApplicability( ProductApplicability::MODE_DISABLE ) );

		$this->assertFalse( $store->has_product_on_plans() );
	}

	public function test_a_published_simple_product_in_inherit_all_is_on_plans(): void {
		$store = new ApplicabilityStore();
		$store->set( $this->simple_product_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$this->assertTrue( $store->has_product_on_plans() );
	}

	public function test_a_published_variable_parent_in_inherit_select_is_on_plans(): void {
		$store   = new ApplicabilityStore();
		$product = new WC_Product_Variable();
		$product->set_name( 'Coffee box' );
		$product_id = (int) $product->save();
		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $this->plan_id() ] ) );

		$this->assertTrue( $store->has_product_on_plans() );
	}

	/**
	 * Product statuses other than published.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_unpublished_statuses(): array {
		return [
			'draft'   => [ 'draft' ],
			'pending' => [ 'pending' ],
			'private' => [ 'private' ],
			'trash'   => [ 'trash' ],
		];
	}

	/**
	 * @dataProvider provide_unpublished_statuses
	 *
	 * @param string $status Product post status.
	 */
	public function test_an_unpublished_product_on_plans_does_not_count( string $status ): void {
		$store      = new ApplicabilityStore();
		$product_id = $this->simple_product_id();
		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		wp_update_post(
			[
				'ID'          => $product_id,
				'post_status' => $status,
			]
		);

		$this->assertFalse( $store->has_product_on_plans() );
	}

	public function test_inherit_select_with_no_plans_still_counts(): void {
		$store = new ApplicabilityStore();
		$store->set( $this->simple_product_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [] ) );

		$this->assertTrue( $store->has_product_on_plans(), 'The mode decides; the warning may show early, never late.' );
	}

	public function test_inherit_select_with_only_deleted_plans_still_counts(): void {
		$store   = new ApplicabilityStore();
		$plan_id = $this->plan_id();
		$store->set( $this->simple_product_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ] ) );
		$this->delete_plan( $plan_id );

		$this->assertTrue( $store->has_product_on_plans(), 'The mode decides; the warning may show early, never late.' );
	}

	public function test_subscription_only_products_on_a_plan_are_listed(): void {
		$store    = new ApplicabilityStore();
		$plan_id  = $this->plan_id();
		$other_id = $this->plan_id();

		$on_plan = $this->simple_product_id();
		$store->set( $on_plan, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $other_id, $plan_id ], false ) );
		$also_one_time = $this->simple_product_id();
		$store->set( $also_one_time, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], true ) );
		$on_other_plan = $this->simple_product_id();
		$store->set( $on_other_plan, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $other_id ], false ) );
		$draft = $this->simple_product_id();
		$store->set( $draft, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], false ) );
		wp_update_post(
			[
				'ID'          => $draft,
				'post_status' => 'draft',
			]
		);
		$external = $this->simple_product_id();
		$store->set( $external, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], false ) );
		( new WC_Product_External( $external ) )->save();
		$on_all_plans = $this->simple_product_id();
		$store->set( $on_all_plans, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], false ) );
		$variable = new WC_Product_Variable();
		$variable->set_name( 'Coffee box' );
		$variable_id = (int) $variable->save();
		$store->set( $variable_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], false ) );

		$this->assertSame( [ $on_plan, $variable_id ], $store->get_subscription_only_product_ids_on_plan( $plan_id, false ) );
		$this->assertSame( [ $on_plan, $on_all_plans, $variable_id ], $store->get_subscription_only_product_ids_on_plan( $plan_id, true ), 'Products on all plans are added on request.' );
	}
}
