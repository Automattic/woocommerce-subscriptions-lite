<?php
/**
 * Integration tests for the product plan resolver.
 *
 * Resolution runs END TO END: real products and variations, applicability in
 * real postmeta through the Lite store, and plans read back through the
 * engine's plan facade.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Plans;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\PlanStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\PlanRepository;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanOrder;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use RuntimeException;
use WC_Product_External;
use WC_Product_Simple;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver
 */
final class ProductPlanResolverTest extends LiteIntegrationTestCase {

	/**
	 * Create a saved simple product.
	 */
	private function make_product(): int {
		$product = new WC_Product_Simple();
		$product->set_name( 'Coffee beans' );
		$product->set_regular_price( '24.00' );

		return (int) $product->save();
	}

	/**
	 * Map resolved plans to their ids.
	 *
	 * @param array<int, PlanView> $plans Resolved plans.
	 * @return array<int, int>
	 */
	private static function plan_ids( array $plans ): array {
		return array_map(
			static function ( PlanView $plan ): int {
				return $plan->get_id();
			},
			$plans
		);
	}

	public function test_unknown_product_resolves_to_no_plans(): void {
		$this->assertSame( [], ( new ProductPlanResolver() )->get_plans_for_product( 999999 ) );
	}

	public function test_disable_mode_resolves_to_no_plans(): void {
		$product_id = $this->make_product();
		$this->make_plan();

		// Fresh products default to disable; write it explicitly for the round trip.
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_DISABLE ) );

		$this->assertSame( [], ( new ProductPlanResolver() )->get_plans_for_product( $product_id ) );
	}

	public function test_inherit_all_resolves_every_active_lite_plan(): void {
		$product_id = $this->make_product();

		$first_id  = $this->make_plan( 'month' )->get_id();
		$second_id = $this->make_plan( 'week' )->get_id();

		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$plans = ( new ProductPlanResolver() )->get_plans_for_product( $product_id );

		$this->assertSame( [ $first_id, $second_id ], self::plan_ids( $plans ) );
	}

	public function test_inherit_select_resolves_only_attached_active_plans(): void {
		$product_id = $this->make_product();

		$attached_id = $this->make_plan()->get_id();
		$this->make_plan( 'week' ); // Unattached.
		$archived = $this->make_plan( 'year' );

		// Attach both while active, then archive one - archived attachments
		// stay in meta but drop out of resolution.
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id, $archived->get_id() ] )
		);
		$this->set_plan_status( $archived->get_id(), PlanStatus::ARCHIVED );

		$plans = ( new ProductPlanResolver() )->get_plans_for_product( $product_id );

		$this->assertSame( [ $attached_id ], self::plan_ids( $plans ) );
	}

	public function test_inherit_select_with_an_empty_selection_resolves_to_no_plans(): void {
		$product_id = $this->make_product();
		$this->make_plan();

		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [] )
		);

		$this->assertSame( [], ( new ProductPlanResolver() )->get_plans_for_product( $product_id ) );
	}

	public function test_archived_and_foreign_slug_plans_are_excluded(): void {
		$product_id = $this->make_product();

		$active_id = $this->make_plan()->get_id();
		$this->make_plan( 'week', 1, null, [ 'status' => PlanStatus::ARCHIVED ] );
		$this->make_plan( 'year', 1, null, [ 'extension_slug' => 'other-extension' ] );

		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$plans = ( new ProductPlanResolver() )->get_plans_for_product( $product_id );

		$this->assertSame( [ $active_id ], self::plan_ids( $plans ) );
	}

	public function test_variation_id_resolves_to_the_parent_applicability(): void {
		$plan_id = $this->make_plan()->get_id();

		[ $parent_id, $variation_id ] = $this->make_variable_product();

		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$plans = ( new ProductPlanResolver() )->get_plans_for_product( $variation_id );

		$this->assertSame( [ $plan_id ], self::plan_ids( $plans ) );
	}

	public function test_plans_come_back_in_lite_plan_order(): void {
		$product_id = $this->make_product();

		$last_id  = $this->make_plan( 'month' )->get_id();
		$first_id = $this->make_plan( 'week' )->get_id();
		( new PlanOrder() )->set( [ $first_id, $last_id ] );

		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$plans = ( new ProductPlanResolver() )->get_plans_for_product( $product_id );

		$this->assertSame( [ $first_id, $last_id ], self::plan_ids( $plans ) );
	}

	public function test_a_plan_without_usable_billing_is_skipped(): void {
		$product_id = $this->make_product();

		$usable_id = $this->make_plan()->get_id();
		$this->make_unvalidated_plan( 'month', 1, null, [ 'billing_policy' => null ] );
		$this->make_unvalidated_plan(
			'month',
			1,
			null,
			[
				'billing_policy' => [
					'period'   => 'fortnight',
					'interval' => 1,
				],
			]
		);

		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$this->assertSame( [ $usable_id ], self::plan_ids( ( new ProductPlanResolver() )->get_plans_for_product( $product_id ) ) );
	}

	public function test_is_plan_applicable_to_product_tracks_resolution(): void {
		$product_id = $this->make_product();
		$applicable = $this->make_plan()->get_id();
		$other      = $this->make_plan( 'week' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $applicable ] )
		);

		$resolver = new ProductPlanResolver();
		$this->assertTrue( $resolver->is_plan_applicable_to_product( $applicable, $product_id ) );
		$this->assertFalse( $resolver->is_plan_applicable_to_product( $other, $product_id ), 'A plan not attached to the product does not apply.' );
		$this->assertFalse( $resolver->is_plan_applicable_to_product( $applicable, 999999 ), 'No plan applies to an unknown product.' );
	}

	public function test_needs_plan_is_true_only_for_a_subscription_only_product(): void {
		$product_id = $this->make_product();
		$plan_id    = $this->make_plan()->get_id();
		$store      = new ApplicabilityStore();
		$resolver   = new ProductPlanResolver();

		$this->assertFalse( $resolver->needs_plan( $product_id ), 'No applicability stored.' );
		$this->assertFalse( $resolver->needs_plan( 999999 ), 'Unknown product.' );

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], true ) );
		$this->assertFalse( $resolver->needs_plan( $product_id ), 'Sold both ways.' );

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_DISABLE, [], false ) );
		$this->assertFalse( $resolver->needs_plan( $product_id ), 'Plans are disabled for the product.' );

		$store->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], false ) );
		$this->assertTrue( $resolver->needs_plan( $product_id ), 'Subscription-only.' );

		$this->set_plan_status( $plan_id, PlanStatus::ARCHIVED );
		$this->assertTrue( $resolver->needs_plan( $product_id ), 'Still not sold one-time when no plan is left.' );
	}

	public function test_needs_plan_reads_the_parent_of_a_variation(): void {
		$this->make_plan();
		[ $parent_id, $variation_id ] = $this->make_variable_product();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], false ) );

		$resolver = new ProductPlanResolver();

		$this->assertTrue( $resolver->needs_plan( $parent_id ) );
		$this->assertTrue( $resolver->needs_plan( $variation_id ) );
	}

	public function test_needs_plan_is_false_for_a_product_type_without_a_plan_picker(): void {
		$this->make_plan();
		$product_id = $this->make_product();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], false ) );

		// The applicability meta stays when the merchant changes the product type.
		( new WC_Product_External( $product_id ) )->save();

		$this->assertSame( 'external', wc_get_product( $product_id )->get_type() );
		$this->assertFalse( ( new ProductPlanResolver() )->needs_plan( $product_id ) );
		$this->assertSame( [], ( new ProductPlanResolver() )->get_plans_for_product( $product_id ) );
	}

	public function test_get_plan_resolves_a_billable_lite_plan_in_any_status(): void {
		$resolver = new ProductPlanResolver();
		$active   = $this->make_plan();
		$archived = $this->make_plan( 'week', 1, null, [ 'status' => PlanStatus::ARCHIVED ] );

		$resolved = $resolver->get_plan( $active->get_id() );
		$this->assertInstanceOf( PlanView::class, $resolved );
		$this->assertSame( $active->get_id(), $resolved->get_id() );

		$resolved = $resolver->get_plan( $archived->get_id() );
		$this->assertInstanceOf( PlanView::class, $resolved, 'An archived plan still resolves for the lines that carry it.' );
		$this->assertSame( $archived->get_id(), $resolved->get_id() );
	}

	public function test_get_plan_is_null_for_a_plan_a_cart_item_cannot_carry(): void {
		$resolver = new ProductPlanResolver();

		$deleted_id = $this->make_plan()->get_id();
		( new PlanRepository() )->delete( $deleted_id, Package::EXTENSION_SLUG );
		$foreign_id    = $this->make_plan( 'year', 1, null, [ 'extension_slug' => 'other-extension' ] )->get_id();
		$unbillable    = $this->make_unvalidated_plan(
			'month',
			1,
			null,
			[
				'billing_policy' => [
					'period'   => 'month',
					'interval' => 0,
				],
			]
		);
		$unbillable_id = $unbillable->get_id();

		$this->assertNull( $resolver->get_plan( $deleted_id ), 'A deleted plan does not resolve.' );
		$this->assertNull( $resolver->get_plan( $foreign_id ), 'Another extension\'s plan does not resolve.' );
		$this->assertNull( $resolver->get_plan( $unbillable_id ), 'A plan with no usable cadence does not resolve.' );
		$this->assertNull( $resolver->get_plan( 0 ), 'A non-positive id does not resolve.' );
	}

	public function test_products_that_pick_the_same_plans_share_one_plans_read(): void {
		$this->make_plan();
		$first  = $this->make_product();
		$second = $this->make_product();
		$store  = new ApplicabilityStore();
		$store->set( $first, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$store->set( $second, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], true ) );
		$reads = 0;
		$this->count_plan_reads( $reads );

		$resolver = new ProductPlanResolver();
		$resolver->get_plans_for_product( $first );
		$resolver->get_plans_for_product( $first );
		( new ProductPlanResolver() )->get_plans_for_product( $second );

		$this->assertSame( 1, $reads );
	}

	public function test_another_site_reads_its_own_plans(): void {
		global $blog_id;
		$this->make_plan();
		$product_id = $this->make_product();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$reads = 0;
		$this->count_plan_reads( $reads );
		$resolver = new ProductPlanResolver();
		$resolver->get_plans_for_product( $product_id );

		$site_before = $blog_id;
		$blog_id     = $site_before + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for switch_to_blog() on a single-site test install.
		try {
			$resolver->get_plans_for_product( $product_id );
		} finally {
			$blog_id = $site_before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertSame( 2, $reads );
	}

	public function test_a_failed_plans_read_throws_and_is_not_kept(): void {
		$plan_id    = $this->make_plan()->get_id();
		$product_id = $this->make_product();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$resolver = new ProductPlanResolver();

		$this->fail_next_query( self::plan_read() );
		try {
			$resolver->get_plans_for_product( $product_id );
			$this->fail( 'A failed read throws.' );
		} catch ( RuntimeException $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}

		$this->assertSame( [ $plan_id ], self::plan_ids( $resolver->get_plans_for_product( $product_id ) ), 'The next call reads again.' );
	}

	public function test_reset_forgets_the_kept_plan_lists(): void {
		$kept_id     = $this->make_plan()->get_id();
		$archived_id = $this->make_plan( 'week' )->get_id();
		$product_id  = $this->make_product();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$resolver = new ProductPlanResolver();
		$resolver->get_plans_for_product( $product_id );

		$this->set_plan_status( $archived_id, PlanStatus::ARCHIVED );
		$this->assertSame( [ $kept_id, $archived_id ], self::plan_ids( $resolver->get_plans_for_product( $product_id ) ), 'Kept for the request.' );

		ProductPlanResolver::reset();
		$this->assertSame( [ $kept_id ], self::plan_ids( $resolver->get_plans_for_product( $product_id ) ) );
	}

	/**
	 * A saved simple product with plan settings.
	 *
	 * @param string          $mode           Applicability mode.
	 * @param array<int, int> $plan_ids       Selected plan ids for the select mode.
	 * @param bool            $allow_one_time Whether the product also sells one-time.
	 */
	private function make_product_on( string $mode, array $plan_ids = [], bool $allow_one_time = false ): int {
		$product_id = $this->make_product();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( $mode, $plan_ids, $allow_one_time ) );

		return $product_id;
	}

	public function test_the_default_plan_is_the_only_plan_of_a_simple_product_sold_only_on_plans(): void {
		$plan_id  = $this->make_plan()->get_id();
		$selected = $this->make_product_on( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ] );
		$all      = $this->make_product_on( ProductApplicability::MODE_INHERIT_ALL );
		$resolver = new ProductPlanResolver();

		$this->assertSame( $plan_id, $resolver->get_default_plan( $selected )->get_id() );
		$this->assertSame( $plan_id, $resolver->get_default_plan( $all )->get_id() );
	}

	public function test_several_plans_give_no_default_plan(): void {
		$this->make_plan();
		$this->make_plan( 'week' );

		$this->assertNull( ( new ProductPlanResolver() )->get_default_plan( $this->make_product_on( ProductApplicability::MODE_INHERIT_ALL ) ) );
	}

	public function test_the_default_plan_counts_only_the_plans_the_product_lists(): void {
		$usable_id  = $this->make_plan()->get_id();
		$unbillable = $this->make_unvalidated_plan( 'month', 1, null, [ 'billing_policy' => null ] );
		$product_id = $this->make_product_on( ProductApplicability::MODE_INHERIT_SELECT, [ $usable_id, $unbillable->get_id() ] );

		$this->assertSame( $usable_id, ( new ProductPlanResolver() )->get_default_plan( $product_id )->get_id() );
	}

	public function test_a_product_not_sold_only_on_plans_or_without_a_plan_has_no_default_plan(): void {
		$plan_id      = $this->make_plan()->get_id();
		$no_plan_left = $this->make_product_on( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ] );
		$resolver     = new ProductPlanResolver();

		$this->assertNull( $resolver->get_default_plan( $this->make_product_on( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], true ) ), 'Sold both ways.' );
		$this->assertNull( $resolver->get_default_plan( $this->make_product_on( ProductApplicability::MODE_DISABLE ) ), 'Plans disabled.' );
		$this->assertNull( $resolver->get_default_plan( 999999 ), 'Unknown product.' );

		$this->set_plan_status( $plan_id, PlanStatus::ARCHIVED );
		ProductPlanResolver::reset(); // A later request.
		$this->assertNull( $resolver->get_default_plan( $no_plan_left ), 'No plan left.' );
	}

	public function test_a_variable_product_and_its_variation_have_no_default_plan(): void {
		$this->make_plan();
		[ $parent_id, $variation_id ] = $this->make_variable_product();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$resolver = new ProductPlanResolver();

		$this->assertNull( $resolver->get_default_plan( $parent_id ) );
		$this->assertNull( $resolver->get_default_plan( $variation_id ) );
	}

	public function test_a_failed_plans_read_for_the_default_plan_throws(): void {
		$this->make_plan();
		$product_id = $this->make_product_on( ProductApplicability::MODE_INHERIT_ALL );

		$this->fail_next_query( self::plan_read() );
		$this->expectException( RuntimeException::class );
		( new ProductPlanResolver() )->get_default_plan( $product_id );
	}
}
