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
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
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
		update_option( 'wcsl_pause_enabled', 'yes' );
		update_option( 'wcsl_skip_enabled', 'no' );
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
	 * @param string|null $next_payment_gmt Next payment; a customer or merchant hold clears it.
	 */
	private function seed_owned_contract( string $status = ContractStatus::ACTIVE, ?string $next_payment_gmt = '2099-02-01 00:00:00' ): int {
		// A real billed cycle and billing snapshot supply the paid boundary and cadence.
		$this->support_engine_charges( 'cod' );
		$id = $this->create_contract( $this->owner_id, [ 'date_paid' => '2099-01-01 00:00:00', 'payment_method' => 'cod' ] );
		Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'status' => $status, 'next_payment_gmt' => $next_payment_gmt ] );
		return $id;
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

	public function test_the_owner_schedules_pause_and_gets_the_active_summary(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'pause', [ 'cycles' => 1 ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'id'     => $contract_id,
				'status' => ContractStatus::ACTIVE,
			],
			$this->get_response_data( $response )
		);
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_an_action_through_the_endpoint_writes_the_contract_and_its_meta(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'pause', [ 'cycles' => 1 ] );

		$this->assertSame( 200, $response->get_status() );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $stored->get_status() );
		$this->assertSame( '2099-02-01 00:00:00', $stored->get_next_payment_gmt() );
		$this->assertSame( '2099-02-01 00:00:00', SubscriptionLifecycle::state( $contract_id )['pause_at'], 'The pause is scheduled for the paid boundary.' );
		$this->assert_lock_released( $contract_id );
	}

	public function test_the_owner_resumes_and_pays_a_paused_subscription(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract( 'paused', null );
		$total = $this->get_contract( $contract_id )->get_billing_total();
		$locked = false;
		add_action(
			'woocommerce_subscriptions_lite_event',
			static function ( $type, $contract ) use ( $contract_id, &$locked ) {
				if ( 'agreement' === $type && $contract_id === $contract->get_id() ) {
					$locked = null !== HeldLocks::get( $contract_id );
				}
			},
			10,
			2
		);
		$response = $this->post_action( $contract_id, 'resume', [ 'confirmed' => true, 'checked' => true ] );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_response_data( $response )['status'] );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( 1, $this->charge_count() );
		$this->assertTrue( $locked );
		$entries = $this->get_history( $contract_id, 'agreement' );
		$this->assertCount( 1, $entries );
		$terms = $entries[0]->get_payload()['agreement'];
		$this->assertSame( 'rest', $terms['surface'] );
		$this->assertSame( $total, $terms['after'] );
		$this->assert_lock_released( $contract_id );
	}

	public function test_customer_resume_requires_consent_when_the_checkbox_is_enabled(): void {
		wp_set_current_user( $this->owner_id );
		$id = $this->seed_owned_contract( 'paused', null );
		update_option( 'wcsl_agreement_checkbox', 'yes' );
		$response = $this->post_action( $id, 'resume', [ 'confirmed' => true, 'checked' => false ] );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'paused', $this->get_contract( $id )->get_status() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( [], $this->get_history( $id, 'agreement' ) );
		$this->assert_lock_released( $id );
	}

	public function test_customer_resume_rejects_a_price_change_after_preparing_the_agreement(): void {
		wp_set_current_user( $this->owner_id );
		$id = $this->seed_owned_contract( 'paused', null );
		// Simulate another request saving a new price between quoting and applying the action.
		$edit = static function ( $value ) use ( $id, &$edit ) {
			remove_filter( 'pre_option_wcsl_agreement_checkbox', $edit );
			Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'billing_total' => '42.00' ] );
			return $value;
		};
		add_filter( 'pre_option_wcsl_agreement_checkbox', $edit );
		$response = $this->post_action( $id, 'resume', [ 'confirmed' => true, 'checked' => true ] );
		$this->assertEquals( 42, $this->get_contract( $id )->get_billing_total() );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'paused', $this->get_contract( $id )->get_status() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( [], $this->get_history( $id, 'agreement' ) );
		$this->assert_lock_released( $id );
	}

	public function test_a_merchant_resuming_must_choose_a_date_or_an_immediate_charge(): void {
		wp_set_current_user( $this->create_store_manager() );
		$contract_id = $this->seed_owned_contract( 'paused', null );
		$response = $this->post_action( $contract_id, 'resume', [ 'confirmed' => true ] );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( 'paused', $this->get_contract( $contract_id )->get_status() );

		$scheduled = '2099-06-01 00:00:00';
		$response = $this->post_action( $contract_id, 'resume', [ 'confirmed' => true, 'resume_gmt' => $scheduled ] );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( $scheduled, SubscriptionLifecycle::state( $contract_id )['resume_at'] );
	}

	public function test_cancel_without_confirmation_performs_no_write(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();
		$response = $this->post_action( $contract_id, 'cancel' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_cancel_at_period_end_winds_the_contract_down(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'cancel', [ 'confirmed' => true ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $this->get_response_data( $response )['status'] );
	}

	public function test_cancel_now_cancels_the_contract(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract( 'past-due', null );

		$response = $this->post_action( $contract_id, 'cancel', [ 'confirmed' => true, 'immediate' => true ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_response_data( $response )['status'] );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_an_anonymous_request_is_unauthorized(): void {
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'pause', [ 'cycles' => 1 ] );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_foreign_contract_is_not_found(): void {
		wp_set_current_user( $this->other_id );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'pause', [ 'cycles' => 1 ] );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$discovery = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::BASE . '/' . $contract_id . '/action' ) );
		$this->assertSame( 404, $discovery->get_status(), 'Discovery does not reveal a foreign contract.' );
	}

	public function test_a_store_manager_runs_an_action(): void {
		wp_set_current_user( $this->create_store_manager() );
		$contract_id = $this->seed_owned_contract();

		$response = $this->post_action( $contract_id, 'suspend', [ 'confirmed' => true ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'suspended', $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_draft_is_not_found_for_its_owner(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract( ContractStatus::DRAFT, null );

		$response = $this->post_action( $contract_id, 'cancel', [ 'confirmed' => true, 'immediate' => true ] );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( ContractStatus::DRAFT, $this->get_contract( $contract_id )->get_status() );
		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::BASE . '/' . $contract_id ) );
		$this->assertSame( 404, $read->get_status(), 'The read hides the draft too.' );
	}

	public function test_the_owner_discovers_the_actions_of_their_contract(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();

		$this->assertSame( [ 'pause', 'cancel' ], $this->discover_actions( $contract_id ) );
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
			'reactivate an active contract'  => [ ContractStatus::ACTIVE, '2099-02-01 00:00:00', 'reactivate' ],
			'pause a cancelled contract'      => [ ContractStatus::CANCELLED, null, 'pause' ],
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
			'active'      => [ ContractStatus::ACTIVE, '2099-02-01 00:00:00', [ 'pause', 'skip', 'suspend', 'cancel' ] ],
			'paused'      => [ 'paused', null, [ 'resume', 'cancel' ] ],
			'suspended'   => [ 'suspended', null, [ 'resume', 'cancel' ] ],
			'expired'     => [ ContractStatus::EXPIRED, null, [] ],
		];
	}

	public function test_a_failed_renewal_is_not_offered_reactivate_and_a_reactivate_post_is_refused(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract( 'past-due', null );
		$this->create_renewal_order(
			$contract_id,
			$this->owner_id,
			[
				'status'       => 'failed',
				'cycle_status' => CycleStatus::FAILED,
			]
		);

		$this->assertSame( [ 'cancel' ], $this->discover_actions( $contract_id ) );

		$response = $this->post_action( $contract_id, 'reactivate', [] );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'past-due', $this->get_contract( $contract_id )->get_status() );
	}

	public function test_discovery_describes_the_cancel_args(): void {
		wp_set_current_user( $this->create_store_manager() );
		$contract_id = $this->seed_owned_contract();

		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::BASE . '/' . $contract_id . '/action' ) );

		$this->assertSame( 200, $response->get_status() );
		$actions = array_column( $this->get_response_data( $response )['actions'], null, 'action' );
		$this->assertSame( Package::EXTENSION_SLUG, $actions['cancel']['extension_slug'] );
		$args = (array) $actions['cancel']['args'];
		$this->assertSame( 'boolean', $args['confirmed']['type'] );
		$this->assertSame( 'boolean', $args['immediate']['type'] );
	}

	public function test_a_storage_failure_is_a_server_error(): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract();
		$meta_table  = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META );
		$break       = static function ( string $query ) use ( $meta_table ): string {
			return 1 === preg_match( "/^INSERT INTO `?{$meta_table}`? /", $query ) ? 'SELECT broken syntax (' : $query;
		};
		add_filter( 'query', $break );

		try {
			$response = $this->post_action( $contract_id, 'pause', [ 'cycles' => 1 ] );
		} finally {
			remove_filter( 'query', $break );
		}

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

	/**
	 * @dataProvider provide_locked_actions
	 *
	 * @param string               $status      Stored status.
	 * @param string|null          $next_payment Stored next payment.
	 * @param string               $action      Action slug.
	 * @param array<string, mixed> $action_args Action args.
	 */
	public function test_an_action_while_another_operation_holds_the_lock_is_a_lite_conflict( string $status, ?string $next_payment, string $action, array $action_args ): void {
		wp_set_current_user( $this->owner_id );
		$contract_id = $this->seed_owned_contract( $status, $next_payment );
		$this->hold_lock( $contract_id, 'renewal' );

		$response = $this->post_action( $contract_id, $action, $action_args );

		$this->assertSame( 409, $response->get_status() );
		$data = $this->get_response_data( $response );
		$this->assertSame( 'woocommerce_subscriptions_lite_contract_locked', $data['code'] );
		$this->assertSame( sprintf( 'Another change to subscription #%d is in progress (renewal).', $contract_id ), $data['message'] );
		$this->assertSame( [ 'status' => 409 ], $data['data'] ?? null, 'Only the status: no lock details, no additional_data.' );
		$this->assertArrayNotHasKey( 'additional_data', $data );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( $status, $stored->get_status(), 'Nothing was written.' );
		$this->assertSame( $next_payment, $stored->get_next_payment_gmt() );
	}

	/**
	 * Actions a customer can run, by the status that allows them.
	 *
	 * @return array<string, array{0: string, 1: string|null, 2: string, 3: array<string, mixed>}>
	 */
	public function provide_locked_actions(): array {
		return [
			'pause'           => [ ContractStatus::ACTIVE, '2099-02-01 00:00:00', 'pause', [ 'cycles' => 1 ] ],
			'resume'          => [ 'paused', null, 'resume', [ 'confirmed' => true, 'checked' => true ] ],
			'cancel now'      => [ 'past-due', null, 'cancel', [ 'confirmed' => true ] ],
			'cancel at end'   => [ ContractStatus::ACTIVE, '2099-02-01 00:00:00', 'cancel', [ 'confirmed' => true ] ],
		];
	}
}
