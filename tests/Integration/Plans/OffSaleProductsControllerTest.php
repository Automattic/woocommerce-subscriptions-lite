<?php
/**
 * Integration tests for the Lite off-sale products REST route, dispatched through
 * the real REST server.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Plans;

use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product_Simple;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Plans\OffSaleProductsController
 * @group plans-rest
 */
final class OffSaleProductsControllerTest extends LiteIntegrationTestCase {

	private const ROUTE = '/wc/v3/subscriptions-lite/plans/(?P<id>[\d]+)/off-sale-products';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		rest_get_server();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create a published simple product with the given applicability.
	 *
	 * @param string          $name           Product name.
	 * @param string          $mode           Applicability mode.
	 * @param array<int, int> $plan_ids       Attached plan ids for 'inherit_select'.
	 * @param bool            $allow_one_time Whether the product also sells one-time.
	 */
	private function make_product( string $name, string $mode, array $plan_ids = [], bool $allow_one_time = false ): int {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( '10.00' );
		$product_id = (int) $product->save();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( $mode, $plan_ids, $allow_one_time ) );

		return $product_id;
	}

	/**
	 * GET the off-sale products of a plan.
	 *
	 * @param int $plan_id Plan id.
	 */
	private function get_off_sale( int $plan_id ): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/subscriptions-lite/plans/' . $plan_id . '/off-sale-products' ) );
	}

	public function test_the_route_is_registered(): void {
		$this->assertArrayHasKey( self::ROUTE, rest_get_server()->get_routes() );
	}

	public function test_an_anonymous_request_is_refused(): void {
		$id = $this->make_plan()->get_id();
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->get_off_sale( $id )->get_status() );
	}

	public function test_a_user_without_the_capability_is_refused(): void {
		$id = $this->make_plan()->get_id();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );

		$this->assertSame( 403, $this->get_off_sale( $id )->get_status() );
	}

	public function test_lists_the_first_five_products_by_name_and_counts_them_all(): void {
		$plan_id = $this->make_plan()->get_id();
		$ids     = [];
		foreach ( [ 'Gamma', 'Alpha', 'Eta', 'Delta', 'Beta', 'Zeta', 'Epsilon' ] as $name ) {
			$ids[ $name ] = $this->make_product( $name, ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ] );
		}
		$this->make_product( 'Also one-time', ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], true );

		$response = $this->get_off_sale( $plan_id );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 7, $data['total'], 'A product that also sells one-time is not counted.' );
		$this->assertSame( [ 'Alpha', 'Beta', 'Delta', 'Epsilon', 'Eta' ], array_column( $data['products'], 'name' ) );
		$this->assertSame( $ids['Alpha'], $data['products'][0]['id'] );
		$this->assertSame( get_edit_post_link( $ids['Alpha'], 'raw' ), $data['products'][0]['edit_link'] );
		$this->assertStringContainsString( 'post=' . $ids['Alpha'], $data['products'][0]['edit_link'] );
	}

	public function test_a_product_on_all_plans_is_listed_only_for_the_last_lite_plan(): void {
		$plan_id = $this->make_plan()->get_id();
		$this->make_product( 'Coffee', ProductApplicability::MODE_INHERIT_ALL );

		$this->assertSame( 1, $this->get_off_sale( $plan_id )->get_data()['total'] );

		$this->make_plan( 'week' );
		$this->assertSame(
			[
				'products' => [],
				'total'    => 0,
			],
			$this->get_off_sale( $plan_id )->get_data()
		);
	}

	public function test_an_unknown_or_foreign_plan_lists_nothing(): void {
		$foreign_id = $this->make_plan( 'month', 1, null, [ 'extension_slug' => 'other-extension' ] )->get_id();
		$this->make_product( 'Coffee', ProductApplicability::MODE_INHERIT_ALL );
		$empty = [
			'products' => [],
			'total'    => 0,
		];

		$this->assertSame( $empty, $this->get_off_sale( 999999 )->get_data() );
		$this->assertSame( $empty, $this->get_off_sale( $foreign_id )->get_data() );
	}

	public function test_a_failed_plan_read_answers_500(): void {
		$plan_id = $this->make_plan()->get_id();
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );
		$response = $this->get_off_sale( $plan_id );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_lite_plans_read_failed', $response->get_data()['code'] );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}
}
