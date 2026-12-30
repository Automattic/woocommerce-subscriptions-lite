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

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\StatusRegistry;
use Automattic\WooCommerce\SubscriptionsLite\Admin\Formatting;
use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Admin\SubscriptionsListTable;
use Automattic\WooCommerce\SubscriptionsLite\Package;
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
		$_GET     = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	public function test_sorted_active_pages_include_scheduled_ends_and_skip_hidden_rows(): void {
		$this->seed_contract( [ 'status' => ContractStatus::DRAFT ] );
		for ( $i = 0; $i < PageController::PER_PAGE; $i++ ) {
			$this->seed_contract();
		}
		$this->seed_contract( [ 'status' => ContractStatus::SUSPENDED ] );
		$last = $this->seed_contract( [ 'status' => ContractStatus::PENDING_CANCELLATION ] );

		$this->set_request(
			[
				'status'  => ContractStatus::ACTIVE,
				'orderby' => 'id',
				'order'   => 'asc',
				'paged'   => '2',
			]
		);
		$table = $this->prepared_table();

		$this->assertSame( PageController::PER_PAGE + 1, (int) $table->get_pagination_arg( 'total_items' ) );
		$this->assertSame( 2, (int) $table->get_pagination_arg( 'total_pages' ) );
		$this->assertCount( 1, $table->items );
		$this->assertSame( $last, $table->items[0]->get_id() );
	}

	public function test_views_share_membership_with_rows_and_pagination(): void {
		StatusRegistry::register( StatusRegistry::KIND_CONTRACT, 'extra-status' );
		try {
			$this->seed_contract( [ 'status' => 'extra-status' ] );
			$this->seed_contract( [ 'status' => ContractStatus::DRAFT ] );
			$this->seed_foreign_contract( $this->create_customer() );
			$counts = [ 'all' => 7 ];
			foreach ( SubscriptionStatuses::get_labels() as $status => $label ) {
				$this->seed_contract( [ 'status' => $status ] );
				$counts[ $status ] = ContractStatus::ACTIVE === $status ? 3 : 1;
			}

			$views = $this->call_get_views( $this->prepared_table() );
			$this->assertSame( array_keys( $counts ), array_keys( $views ) );

			foreach ( $counts as $status => $count ) {
				$this->assertStringContainsString( '(' . $count . ')', $views[ $status ] );
				$this->set_request( [ 'status' => $status ] );
				$table = $this->prepared_table();
				$this->assertCount( $count, $table->items );
				$this->assertSame( $count, (int) $table->get_pagination_arg( 'total_items' ) );
				if ( 1 === $count ) {
					$this->assertSame( $status, $table->items[0]->get_status() );
				}
			}

			foreach ( [ ContractStatus::DRAFT, 'extra-status', 'unknown' ] as $hidden ) {
				$this->set_request( [ 'status' => $hidden ] );
				$table = $this->prepared_table();
				$this->assertSame( '', $table->current_status() );
				$this->assertCount( 7, $table->items );
				foreach ( $table->items as $item ) {
					$this->assertArrayHasKey( $item->get_status(), SubscriptionStatuses::get_labels() );
				}
			}
		} finally {
			StatusRegistry::reset();
		}
	}

	public function test_active_search_can_match_only_a_scheduled_end_without_changing_global_counts(): void {
		$this->seed_contract();
		$customer = $this->create_customer( [ 'user_email' => 'ending@example.com' ] );
		$this->seed_contract(
			[
				'customer_id' => $customer,
				'status'      => ContractStatus::PENDING_CANCELLATION,
			]
		);
		$this->seed_foreign_contract( $customer, [ 'status' => ContractStatus::SUSPENDED ] );

		$this->set_request(
			[
				'status' => ContractStatus::ACTIVE,
				's'      => 'ending@example.com',
			]
		);
		$table = $this->prepared_table();
		$views = $this->call_get_views( $table );

		$this->assertCount( 1, $table->items );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $table->items[0]->get_status() );
		$this->assertSame( 1, (int) $table->get_pagination_arg( 'total_items' ) );
		$this->assertStringContainsString( '(2)', $views[ ContractStatus::ACTIVE ] );
		$this->assertStringContainsString( '(0)', $views[ ContractStatus::EXPIRED ] );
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

	public function test_search_form_does_not_nest_the_row_action_forms(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer ); // Active renders the Cancel POST form.

		$html = $this->render_page();

		$this->assertStringContainsString( 'wc-subs-lite-search-form', $html );
		$search_open  = strpos( $html, 'wc-subs-lite-search-form' );
		$search_close = strpos( $html, '</form>', (int) $search_open );
		$table_pos    = strpos( $html, 'wp-list-table' );
		$post_form    = strpos( $html, 'wc-subs-lite-action-form' );

		$this->assertNotFalse( $search_close );
		$this->assertNotFalse( $table_pos );
		$this->assertNotFalse( $post_form );
		$this->assertLessThan( $table_pos, $search_close, 'The search GET form must close before the table.' );
		$this->assertGreaterThan( $table_pos, $post_form, 'Row-action POST forms render inside the table, never inside the GET form.' );
	}

	public function test_search_form_is_hidden_on_an_empty_view_without_search(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer ); // Active only.

		$this->set_request( [ 'status' => 'expired' ] ); // Zero expired rows, no search term.
		$html = $this->render_page();

		// No empty search form on a view that has nothing to search and no active term.
		$this->assertStringNotContainsString( 'wc-subs-lite-search-form', $html );
	}

	public function test_columns_follow_the_design_order_without_an_actions_column(): void {
		$this->assertSame(
			[ 'id', 'customer', 'items', 'status', 'next_payment', 'total' ],
			array_keys( ( new SubscriptionsListTable() )->get_columns() )
		);
	}

	public function test_items_column_reports_the_line_item_count(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer ); // One line item.

		$table = $this->prepared_table();

		$this->assertCount( 1, $table->items );
		$this->assertStringContainsString( '1 item', $table->column_items( $table->items[0] ) );
	}

	public function test_active_row_renders_native_row_actions_not_an_actions_column(): void {
		$customer = $this->create_customer();
		$this->create_contract( $customer ); // Active renewal is only available on details.

		$html = $this->render_page();

		$this->assertStringContainsString( 'row-actions', $html );
		$this->assertStringNotContainsString( 'Renew now', $html );
		$this->assertStringContainsString( PageController::ACTION_CANCEL, $html );
		$this->assertStringContainsString( 'column-items', $html );
		// The dedicated Actions column is gone (actions are hover row-actions now).
		$this->assertStringNotContainsString( 'column-actions', $html );
	}

	public function test_only_lite_s_active_rows_offer_suspend(): void {
		$active = $this->seed_contract();
		$this->seed_foreign_contract( $this->create_customer() );
		foreach ( [ ContractStatus::SUSPENDED, ContractStatus::PAST_DUE, ContractStatus::PENDING_CANCELLATION, ContractStatus::CANCELLED, ContractStatus::EXPIRED ] as $status ) {
			$this->seed_contract( [ 'status' => $status ] );
		}

		$html = $this->render_page();

		$this->assertSame( 1, substr_count( $html, 'value="' . PageController::ACTION_SUSPEND . '"' ) );
		$this->assertStringContainsString( PageController::ACTION_SUSPEND . '" /><input type="hidden" name="contract_id" value="' . $active . '"', $html );
		$this->assertSame( 4, substr_count( $html, 'value="' . PageController::ACTION_CANCEL . '"' ), 'Active, Suspended, Past due and Cancels soon offer Cancel.' );
	}

	/**
	 * The markers are the ones `client/admin-php/confirm-dialog.js` looks up.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $is_detail Whether to render the details page instead of the list.
	 */
	public function test_both_views_print_the_one_dialog_the_script_needs( bool $is_detail ): void {
		$this->seed_contract();
		$contract_id = $this->seed_contract();
		if ( $is_detail ) {
			$this->set_request(
				[
					'action' => 'view',
					'id'     => (string) $contract_id,
				]
			);
			PageController::on_load();
		}

		$html = $this->render_page();

		$this->assertStringContainsString( ' data-wcsl-confirm="', $html );
		$this->assertStringContainsString( ' data-wcsl-confirm-button="Suspend subscription"', $html );
		$this->assertSame( 1, substr_count( $html, '<dialog' ) );
		$this->assertStringContainsString( '<dialog class="wc-subs-lite-confirm-dialog"', $html );
		$this->assertStringContainsString( ' data-wcsl-confirm-message></p>', $html );
		$this->assertStringContainsString( ' data-wcsl-confirm-back>Go back</button>', $html );
		$this->assertStringContainsString( ' data-wcsl-confirm-submit></button>', $html );
		$this->assertStringNotContainsString( 'window.confirm', $html );
	}

	public function test_the_page_enqueues_the_script_that_opens_the_dialog(): void {
		PageController::enqueue_assets();

		$this->assertTrue( wp_script_is( 'wc-subscriptions-lite-admin-php', 'enqueued' ) );
		$this->assertStringEndsWith( '/build/scripts/admin-php.js', wp_scripts()->registered['wc-subscriptions-lite-admin-php']->src );
		$this->assertTrue( wp_style_is( 'wc-subscriptions-lite-admin-php', 'enqueued' ) );
	}

	public function test_only_an_eligible_past_due_row_offers_renew_now(): void {
		$customer = $this->create_customer();
		$this->seed_contract( [ 'status' => ContractStatus::PAST_DUE ] );
		$this->seed_foreign_contract( $customer, [ 'status' => ContractStatus::PAST_DUE ] );
		$this->create_contract( $customer, [ 'status' => ContractStatus::PAST_DUE ] );
		$pending = $this->create_contract( $customer, [ 'status' => ContractStatus::PAST_DUE ] );
		$this->create_renewal_order(
			$pending,
			$customer,
			[
				'status'       => OrderStatus::ON_HOLD,
				'cycle_status' => CycleStatus::PROCESSING,
			]
		);
		$id = $this->create_contract( $customer, [ 'status' => ContractStatus::PAST_DUE ] );
		$this->create_renewal_order(
			$id,
			$customer,
			[
				'status'       => OrderStatus::PENDING,
				'cycle_status' => CycleStatus::PENDING,
			]
		);

		$html = $this->render_page();
		$head = Cycles::get_latest( $id );
		$this->assertSame( 1, substr_count( $html, PageController::ACTION_RENEW_NOW ) );
		$this->assertStringContainsString( 'name="expected_status" value="past-due"', $html );
		$this->assertStringContainsString( 'name="expected_cycle_id" value="' . $head->get_id() . '"', $html );
		$this->assertStringContainsString( 'name="expected_cycle_status" value="pending"', $html );
		$this->assertStringContainsString( 'name="expected_attempt" value="1"', $html );
		$this->assertStringNotContainsString( Formatting::date( '2099-01-01 00:00:00' ), $html );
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
	private function render_page(): string {
		ob_start();
		PageController::render_page();
		return (string) ob_get_clean();
	}

	public function test_a_failed_item_counts_read_is_logged_and_the_list_still_loads(): void {
		$this->create_contract( $this->create_customer() );
		$this->capture_log();

		$this->fail_next_query( '/SELECT contract_id, COUNT\(\*\)/' );
		$table = $this->prepared_table();

		$this->assertCount( 1, $table->items, 'The list still loads.' );
		$this->assertTrue( $this->has_logged( 'item counts could not be loaded' ) );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ) );
		$this->assertSame( [ Package::EXTENSION_SLUG ], $this->logged_sources_of( 'item counts could not be loaded' ), 'Logged under the Lite source.' );
	}

	public function test_a_failed_status_counts_read_is_logged_and_shows_no_views(): void {
		$this->create_contract( $this->create_customer() );
		$table = $this->prepared_table();
		$this->capture_log();

		$this->fail_next_query( '/SELECT status, COUNT\(\*\)/' );

		$this->assertSame( [], $this->call_get_views( $table ) );
		$this->assertTrue( $this->has_logged( 'status counts could not be loaded' ) );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ) );
	}
}
