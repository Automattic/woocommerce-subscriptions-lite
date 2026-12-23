<?php
/**
 * Integration tests for the customer actions, dispatched through the engine's contract action
 * endpoint: the round-trips with their `{ id, status }` summary, the auth and ownership matrix
 * (401, asymmetric 404, drafts hidden, store managers allowed), availability by status (409) and
 * discovery (store managers).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use WP_REST_Request;
use WP_REST_Response;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\CustomerActions
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\CustomerActionRules
 */
final class CustomerActionsTest extends LiteIntegrationTestCase {

	private const BASE = '/wc/v3/subscriptions-engine/contracts';

	/**
	 * The owning customer.
	 *
	 * @var int
	 */
	private $owner_id;

	/**
	 * Another customer.
	 *
	 * @var int
	 */
	private $other_id;

	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();

		// A fresh server per test fires `rest_api_init` again, so the engine's routes are present.
		$wp_rest_server = null;
		rest_get_server();

		$this->owner_id = $this->create_customer();
		$this->other_id = $this->create_customer();
	}

	public function tear_down(): void {
		global $wp_rest_server;

		$wp_rest_server = null;
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create a store manager.
	 */
	private function create_store_manager(): int {
		$user_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		$this->assertIsInt( $user_id );

		return $user_id;
	}

	/**
	 * Seed a contract for the owner.
	 *
	 * @param string      $status           Contract status.
	 * @param string|null $next_payment_gmt Next scheduled payment.
	 */
	private function seed_owned_contract( string $status = ContractStatus::ACTIVE, ?string $next_payment_gmt = '2099-02-01 00:00:00' ): int {
		return $this->seed_contract(
			[
				'customer_id'      => $this->owner_id,
				'status'           => $status,
				'next_payment_gmt' => $next_payment_gmt,
			]
		);
	}

	/**
	 * POST an action as the portal store does.
	 *
	 * @param int                       $contract_id Contract id.
	 * @param string                    $action      Action slug.
	 * @param array<string, mixed>|null $action_args Action args, omitted from the body when null.
	 */
	private function post_action( int $contract_id, string $action, ?array $action_args = null ): WP_REST_Response {
		$body = [
			'action'         => $action,
			'extension_slug' => Package::EXTENSION_SLUG,
		];
		if ( null !== $action_args ) {
			$body['action_args'] = $action_args;
		}

		$request = new WP_REST_Request( 'POST', self::BASE . '/' . $contract_id . '/action' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The action slugs discovery lists for the contract.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<int, string>
	 */
	private function discover_actions( int $contract_id ): array {
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::BASE . '/' . $contract_id . '/action' ) );
		$this->assertSame( 200, $response->get_status() );

		return array_column( $this->get_response_data( $response )['actions'], 'action' );
	}

	/**
	 * The response body as an array.
	 *
	 * @param WP_REST_Response $response The dispatched response.
	 * @return array<int|string, mixed>
	 */
	private function get_response_data( WP_REST_Response $response ): array {
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return $data;
	}

	public function test_subscribers_cannot_hold_or_reactivate(): void {
		wp_set_current_user( $this->owner_id );
		foreach ( [ ContractStatus::ACTIVE, ContractStatus::SUSPENDED, ContractStatus::PAST_DUE ] as $status ) {
			$id = $this->seed_owned_contract( $status, null );
			foreach ( [ 'hold', 'reactivate' ] as $action ) {
				$response = $this->post_action( $id, $action );
				$this->assertSame( 404, $response->get_status() );
				$this->assertSame( $status, $this->get_contract( $id )->get_status() );
			}
		}
	}

	public function test_default_cancel_is_immediate_when_stopped(): void {
		wp_set_current_user( $this->owner_id );
		foreach ( [ ContractStatus::SUSPENDED, ContractStatus::PAST_DUE ] as $status ) {
			// The billed checkout cycle is not a renewal awaiting settlement.
			$id       = $this->create_contract( $this->owner_id, [ 'status' => $status ] );
			$response = $this->post_action( $id, 'cancel' );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $id )->get_status() );
		}
	}

	public function test_cancel_without_action_args_cancels_at_the_period_end(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'cancel' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $this->get_response_data( $response )['status'] );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $this->get_contract( $contract_id )->get_status() );
	}

	/**
	 * @testWith ["past-due"]
	 *           ["active"]
	 *
	 * @param string $status Subscription status before the payment.
	 */
	public function test_customer_cancellation_waits_for_an_interrupted_paid_renewal( string $status ): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->create_contract(
			$this->owner_id,
			[
				'status'    => $status,
				'date_paid' => '2099-01-01 00:00:00',
			]
		);
		$order       = $this->create_renewal_order(
			$contract_id,
			$this->owner_id,
			[
				'status'       => OrderStatus::PENDING,
				'cycle_status' => CycleStatus::PENDING,
			]
		);
		$paid        = did_action( 'woocommerce_subscriptions_lite_renewal_paid' );
		$table       = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$this->fail_next_query( '/^UPDATE `' . preg_quote( $table, '/' ) . '`.*last_payment_gmt/' );
		$order->payment_complete();

		$cycle = Cycles::get_latest( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $cycle->get_status() );
		$this->assertSame( $paid, did_action( 'woocommerce_subscriptions_lite_renewal_paid' ) );
		$response = $this->post_action( $contract_id, 'cancel' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( $status, $this->get_contract( $contract_id )->get_status() );

		do_action( 'woocommerce_subscriptions_lite_settle_order', $order->get_id(), true );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( $paid + 1, did_action( 'woocommerce_subscriptions_lite_renewal_paid' ) );

		$response = $this->post_action( $contract_id, 'cancel' );
		$this->assertSame( 200, $response->get_status() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $contract->get_status() );
		$this->assertSame( $cycle->get_ends_at_gmt(), $contract->get_end_gmt() );
	}

	public function test_customer_cannot_end_a_paid_period_early_with_a_stale_request(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id  = $this->create_contract( $this->owner_id );
		$order        = $this->create_renewal_order(
			$contract_id,
			$this->owner_id,
			[
				'status'       => OrderStatus::PENDING,
				'cycle_status' => CycleStatus::PENDING,
			]
		);
		$previous_due = $this->get_contract( $contract_id )->get_next_payment_gmt();

		// The renewal settles after the customer opened the immediate cancellation dialog.
		$order->payment_complete();
		$paid_until = $this->get_contract( $contract_id )->get_next_payment_gmt();
		$this->assertNotNull( $paid_until );
		$this->assertNotSame( $previous_due, $paid_until );

		$response = $this->post_action( $contract_id, 'cancel', [ 'at_period_end' => false ] );

		$this->assertSame( 200, $response->get_status() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $contract->get_status() );
		$this->assertSame( $paid_until, $contract->get_end_gmt() );
	}

	/**
	 * @testWith ["pending-cancellation", 409]
	 *           ["draft", 404]
	 *
	 * @param string $status   Status another operation sets before the lock.
	 * @param int    $expected Expected HTTP status.
	 */
	public function test_customer_cancellation_rechecks_availability_after_taking_the_lock( string $status, int $expected ): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();
		$table       = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$change      = function ( $query ) use ( $contract_id, $table, $status, &$change ) {
			if ( is_string( $query ) && 0 === strpos( $query, "UPDATE {$table} SET lock_token = " ) ) {
				remove_filter( 'query', $change );
				$this->force_contract_status( $contract_id, $status );
			}
			return $query;
		};
		add_filter( 'query', $change );

		try {
			$response = $this->post_action( $contract_id, 'cancel' );
		} finally {
			remove_filter( 'query', $change );
		}

		$this->assertSame( $expected, $response->get_status() );
		$this->assertSame( $status, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( [], $this->get_history_types( $contract_id ) );
		$this->assert_lock_released( $contract_id );
	}

	public function test_an_anonymous_request_is_unauthorized(): void {
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'cancel' );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_foreign_contract_is_not_found(): void {
		wp_set_current_user( $this->other_id );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'cancel' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$discovery = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::BASE . '/' . $contract_id . '/action' ) );
		$this->assertSame( 404, $discovery->get_status(), 'Discovery does not reveal a foreign contract.' );
	}

	public function test_a_store_manager_runs_an_action(): void {
		wp_set_current_user( $this->create_store_manager() );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'cancel' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_draft_is_not_found_for_its_owner(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract( ContractStatus::DRAFT, null );

		$response = $this->post_action( $contract_id, 'cancel' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( ContractStatus::DRAFT, $this->get_contract( $contract_id )->get_status() );
		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::BASE . '/' . $contract_id ) );
		$this->assertSame( 404, $read->get_status(), 'The read hides the draft too.' );
	}

	public function test_the_owner_discovers_the_actions_of_their_contract(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();

		$this->assertSame( [ 'cancel' ], $this->discover_actions( $contract_id ) );
	}

	/**
	 * @dataProvider provide_unavailable_actions
	 *
	 * @param string      $status           Stored status.
	 * @param string|null $next_payment_gmt Stored next payment.
	 * @param string      $action           Action slug.
	 */
	public function test_an_action_the_status_does_not_allow_is_a_conflict( string $status, ?string $next_payment_gmt, string $action ): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract( $status, $next_payment_gmt );

		$response = $this->post_action( $contract_id, $action, [] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_action_not_available', $this->get_response_data( $response )['code'] );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( $status, $stored->get_status() );
		$this->assertSame( $next_payment_gmt, $stored->get_next_payment_gmt(), 'The rejected action writes nothing.' );
	}

	/**
	 * Status, schedule and action combinations the customer may not run.
	 *
	 * @return array<string, array{0: string, 1: string|null, 2: string}>
	 */
	public function provide_unavailable_actions(): array {
		return [
			'cancel a cancelled contract'    => [ ContractStatus::CANCELLED, null, 'cancel' ],
			'cancel an expired contract'     => [ ContractStatus::EXPIRED, null, 'cancel' ],
			'cancel a winding-down contract' => [ ContractStatus::PENDING_CANCELLATION, null, 'cancel' ],
		];
	}

	/**
	 * @dataProvider provide_discovery_by_status
	 *
	 * @param string             $status           Stored status.
	 * @param string|null        $next_payment_gmt Stored next payment.
	 * @param array<int, string> $expected         Listed action slugs.
	 */
	public function test_discovery_lists_the_actions_the_status_allows( string $status, ?string $next_payment_gmt, array $expected ): void {
		wp_set_current_user( $this->create_store_manager() );
		$contract_id = $this->seed_owned_contract( $status, $next_payment_gmt );

		$this->assertSame( $expected, $this->discover_actions( $contract_id ) );
	}

	/**
	 * Expected discovery per status and schedule.
	 *
	 * @return array<string, array{0: string, 1: string|null, 2: array<int, string>}>
	 */
	public function provide_discovery_by_status(): array {
		return [
			'active'    => [ ContractStatus::ACTIVE, '2099-02-01 00:00:00', [ 'cancel' ] ],
			'suspended' => [ ContractStatus::SUSPENDED, null, [ 'cancel' ] ],
			'past due'  => [ ContractStatus::PAST_DUE, null, [ 'cancel' ] ],
			'cancelled' => [ ContractStatus::CANCELLED, null, [] ],
		];
	}

	public function test_discovery_offers_no_cancellation_timing_argument(): void {
		wp_set_current_user( $this->create_store_manager() );
		$contract_id = $this->seed_owned_contract();

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::BASE . '/' . $contract_id . '/action' ) );

		$this->assertSame( 200, $response->get_status() );
		$actions = array_column( $this->get_response_data( $response )['actions'], null, 'action' );
		$this->assertSame( Package::EXTENSION_SLUG, $actions['cancel']['extension_slug'] );
		$this->assertSame( [], (array) $actions['cancel']['args'] );
	}

	public function test_a_storage_failure_is_a_server_error(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();
		$this->fail_next_query( '/^UPDATE `' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . '`.*status/' );
		$response = $this->post_action( $contract_id, 'cancel' );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * @testWith ["read_subscription_contract"]
	 *           ["manage_subscription_contract"]
	 *
	 * @param string $capability Engine contract capability.
	 */
	public function test_drafts_are_hidden_from_customers_only_on_lite_contracts( string $capability ): void {
		$lite_draft    = $this->get_contract( $this->seed_owned_contract( ContractStatus::DRAFT, null ) );
		$foreign_draft = $this->get_contract(
			$this->seed_foreign_contract(
				$this->owner_id,
				[
					'status'           => ContractStatus::DRAFT,
					'next_payment_gmt' => null,
				]
			)
		);

		$this->assertFalse( user_can( $this->owner_id, $capability, $lite_draft ), 'The owner cannot see a Lite draft.' );
		$this->assertTrue( user_can( $this->create_store_manager(), $capability, $lite_draft ), 'A store manager can.' );
		$this->assertTrue( user_can( $this->owner_id, $capability, $foreign_draft ), 'Another extension decides about its own drafts.' );
		$this->assertTrue( user_can( $this->owner_id, $capability, $this->get_contract( $this->seed_foreign_contract( $this->owner_id ) ) ), 'Another extension\'s active contract stays its customer\'s.' );
		$this->assertTrue( user_can( $this->owner_id, $capability, $this->get_contract( $this->seed_owned_contract() ) ), 'An active Lite contract is the owner\'s.' );
	}

	public function test_the_draft_rule_leaves_other_capabilities_alone(): void {
		$lite_draft = $this->get_contract( $this->seed_owned_contract( ContractStatus::DRAFT, null ) );

		$this->assertTrue( user_can( $this->owner_id, 'read', $lite_draft ) );
	}

	public function test_cancellation_while_another_operation_holds_the_lock_is_a_lite_conflict(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();
		$this->hold_lock( $contract_id, 'renewal' );

		$response = $this->post_action( $contract_id, 'cancel' );

		$this->assertSame( 409, $response->get_status() );
		$data = $this->get_response_data( $response );
		$this->assertSame( 'woocommerce_subscriptions_lite_contract_locked', $data['code'] );
		$this->assertSame( sprintf( 'Another change to subscription #%d is in progress (renewal).', $contract_id ), $data['message'] );
		$this->assertSame( [ 'status' => 409 ], $data['data'] ?? null, 'Only the status: no lock details, no additional_data.' );
		$this->assertArrayNotHasKey( 'additional_data', $data );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $stored->get_status(), 'Nothing was written.' );
		$this->assertSame( '2099-02-01 00:00:00', $stored->get_next_payment_gmt() );
	}
}
