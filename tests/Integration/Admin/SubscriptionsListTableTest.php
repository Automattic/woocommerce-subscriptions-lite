<?php
/**
 * Integration tests for the Orders-like subscriptions list table.
 *
 * Contracts are seeded through the real checkout path and the list is driven the
 * way the screen drives it - request args in, facade reads out - so pagination,
 * status views, sorting and search are exercised against real engine queries.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Admin\SubscriptionsListTable;
use Automattic\WooCommerce\SubscriptionsLite\Admin\SubscriptionList;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\SubscriptionsListTable
 */
final class SubscriptionsListTableTest extends LiteIntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		set_current_screen( 'subscriptions_page_wc-subscriptions-lite' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_GET     = [];
		$_REQUEST = [];
	}

	public function tear_down(): void {
		wp_dequeue_script( 'wc-subscriptions-lite-management' );
		wp_dequeue_style( 'wc-subscriptions-lite-management' );
		$_GET     = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	public function test_management_loads_shared_runtime_without_settings_or_product_scripts(): void {
		PageController::enqueue_assets();

		$handle = 'wc-subscriptions-lite-management';
		$shared = 'wc-subscriptions-lite-dataviews';
		$this->assertTrue( wp_script_is( $handle, 'enqueued' ) );
		$this->assertStringEndsWith( '/admin-management.js', wp_scripts()->registered[ $handle ]->src );
		$this->assertStringEndsWith( '/style-admin-management.css', wp_styles()->registered[ $handle ]->src );
		$this->assertContains( $shared, wp_styles()->registered[ $handle ]->deps );
		$this->assertContains( $shared, wp_scripts()->registered[ $handle ]->deps );
		$this->assertContains( 'wc-subscriptions-lite-runtime', wp_scripts()->registered[ $shared ]->deps );
		$this->assertContains( 'react', wp_scripts()->registered[ $shared ]->deps );
		$this->assertNotContains( 'wp-notices', wp_scripts()->registered[ $handle ]->deps );
		$this->assertFalse( wp_script_is( 'wc-subscriptions-lite-admin-react', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wc-subscriptions-lite-admin-php', 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'wc-subscriptions-lite-admin-php', 'enqueued' ) );
	}

	public function test_real_pagination_reports_the_true_total(): void {
		$customer = $this->create_customer();
		$total    = PageController::PER_PAGE + 1; // One row onto a second page.
		for ( $i = 0; $i < $total; $i++ ) {
			$this->create_contract( $customer );
		}

		$this->set_request( [ 'paged' => '2' ] );
		$table = $this->prepared_table();

		$this->assertSame( $total, (int) $table->get_pagination_arg( 'total_items' ) );
		$this->assertSame( 2, (int) $table->get_pagination_arg( 'total_pages' ) );
		$this->assertCount( 1, $table->items, 'The second page holds the single overflow row.' );
	}

	public function test_status_views_carry_per_status_counts(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer );                              // Active.
		$this->create_contract( $customer );                              // Active.
		SubscriptionLifecycle::act( $this->create_contract( $customer ), 'suspend', [], true );
		$this->create_contract( $customer, [ 'status' => 'cancelled' ] ); // Cancelled.

		$views = $this->call_get_views( $this->prepared_table() );

		$this->assertStringContainsString( '(4)', $views['all'] );
		$this->assertStringContainsString( '(2)', $views['active'] );
		$this->assertStringContainsString( '(1)', $views['suspended'] );
		$this->assertStringContainsString( '(1)', $views['cancelled'] );
		$this->assertStringContainsString( '(0)', $views['expired'] );
	}

	public function test_status_view_filters_the_list(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer );                            // Active.
		$this->create_contract( $customer, [ 'status' => 'on-hold' ] ); // On hold.

		$this->set_request( [ 'status' => 'on-hold' ] );
		$table = $this->prepared_table();

		$this->assertCount( 1, $table->items );
		$this->assertSame( 'on-hold', $table->items[0]->get_status() );
	}

	public function test_sorting_by_total_orders_rows(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer, [ 'price' => '5.00' ] );
		$this->create_contract( $customer, [ 'price' => '50.00' ] );

		$this->set_request(
			[
				'orderby' => 'total',
				'order'   => 'asc',
			]
		);
		$table = $this->prepared_table();

		$this->assertCount( 2, $table->items );
		$this->assertLessThan(
			(float) $table->items[1]->get_billing_total(),
			(float) $table->items[0]->get_billing_total(),
			'Ascending sort by total puts the cheaper subscription first.'
		);
	}

	public function test_status_column_flags_a_locked_row_in_progress(): void {
		$customer = $this->create_customer();
		$locked   = $this->create_contract( $customer );
		$this->create_contract( $customer );
		$lock = $this->hold_lock( $locked, 'engine_due_dispatch' );

		try {
			$table = $this->prepared_table();
		} finally {
			$lock->release();
		}

		$this->assertCount( 2, $table->items );
		foreach ( $table->items as $item ) {
			$cell = $table->column_status( $item );
			if ( $locked === (int) $item->get_id() ) {
				$this->assertStringContainsString( 'In progress (renewal)', $cell );
			} else {
				$this->assertStringNotContainsString( 'In progress', $cell );
			}
		}
	}

	public function test_search_matches_contract_id(): void {
		$customer = $this->create_customer();
		$wanted   = $this->create_contract( $customer );
		$this->create_contract( $customer );

		$this->set_request( [ 's' => (string) $wanted ] );
		$table = $this->prepared_table();

		$this->assertCount( 1, $table->items );
		$this->assertSame( $wanted, (int) $table->items[0]->get_id() );
	}

	public function test_search_matches_customer_email(): void {
		$found_customer = $this->create_customer( [ 'user_email' => 'searchme@example.com' ] );
		$other_customer = $this->create_customer( [ 'user_email' => 'someone-else@example.com' ] );
		$wanted         = $this->create_contract( $found_customer );
		$this->create_contract( $other_customer );

		$this->set_request( [ 's' => 'searchme' ] );
		$table = $this->prepared_table();

		$this->assertCount( 1, $table->items );
		$this->assertSame( $wanted, (int) $table->items[0]->get_id() );
	}

	public function test_management_page_mounts_one_application_with_accessible_loading_feedback(): void {
		$html = $this->render_list_page();
		$this->assertSame( 1, substr_count( $html, 'id="wc-subscriptions-lite-management"' ) );
		$this->assertStringContainsString( 'role="status"', $html );
		$this->assertStringContainsString( '<noscript>', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_an_empty_view_still_offers_product_and_payment_filters(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer ); // Active only.

		$this->set_request( [ 'status' => 'expired' ] ); // Zero expired rows, no search term.
		ob_start();
		SubscriptionList::filter_fields();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="gateway"', $html );
		$this->assertStringContainsString( 'name="product"', $html );
	}

	public function test_columns_follow_the_design_order_without_an_actions_column(): void {
		$this->assertSame(
			[ 'cb', 'id', 'customer', 'items', 'gateway', 'start', 'last', 'status', 'next_payment', 'total' ],
			array_keys( ( new SubscriptionsListTable() )->get_columns() )
		);
	}

	public function test_items_column_shows_the_product_name(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer ); // One line item.

		$table = $this->prepared_table();

		$this->assertCount( 1, $table->items );
		$this->assertStringContainsString( 'Monthly Coffee Box', $table->column_items( $table->items[0] ) );
	}

	public function test_active_row_renders_native_row_actions_not_an_actions_column(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer ); // Active -> renewable + cancellable.

		ob_start();
		$this->prepared_table()->display();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'row-actions', $html );
		$this->assertStringNotContainsString( 'manage=renew', $html );
		$this->assertStringContainsString( 'manage=cancel', $html );
		$this->assertStringContainsString( 'column-items', $html );
		// The dedicated Actions column is gone (actions are hover row-actions now).
		$this->assertStringNotContainsString( 'column-actions', $html );
	}

	/**
	 * Set the request superglobals the list table reads.
	 *
	 * @param array<string, string> $args Query args.
	 */
	private function set_request( array $args ): void {
		$_GET     = $args;
		$_REQUEST = $args;
	}

	/**
	 * A list table with items prepared for the current request.
	 */
	private function prepared_table(): SubscriptionsListTable {
		$table = new SubscriptionsListTable();
		$table->prepare_items();

		return $table;
	}

	/**
	 * Read the protected get_views() output.
	 *
	 * @param SubscriptionsListTable $table Prepared table.
	 * @return array<string, string>
	 */
	private function call_get_views( SubscriptionsListTable $table ): array {
		$views = ( function () {
			return $this->get_views();
		} )->call( $table );

		return is_array( $views ) ? $views : [];
	}

	/**
	 * Render the full list page through the page controller.
	 */
	private function render_list_page(): string {
		ob_start();
		PageController::render_page();
		return (string) ob_get_clean();
	}

	public function test_a_failed_list_read_is_logged_and_the_screen_offers_recovery(): void {
		$this->create_contract( $this->create_customer() );
		$this->capture_log();
		$this->fail_next_query( '/SELECT .*FROM .*wc_subscription_contracts.*ORDER BY/is' );
		$table = $this->prepared_table();
		$this->assertTrue( $table->has_load_error() );
		$this->assertSame( [], $table->items );
		$this->assertSame( [], $this->call_get_views( $table ) );
		$this->assertTrue( $this->has_logged( 'subscriptions list could not be loaded' ) );
		$this->assertSame( [ Package::EXTENSION_SLUG ], $this->logged_sources_of( 'subscriptions list could not be loaded' ) );
	}
}
