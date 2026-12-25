<?php
/**
 * Integration tests for the admin row-action handlers.
 *
 * The handlers back the Renew now / Suspend / Cancel actions on the admin subscriptions
 * screens: the decision method verifies the capability, then runs the renewal, suspension
 * or cancel, returning a {@see RowActionResult}. Every branch runs the real path: the
 * current user's capability, Lite's renewal and cancel over real contracts, and the
 * WooCommerce logger (captured through its message filter). Failures are reproduced
 * through WordPress hooks. The hook registration is asserted against the real hook
 * table. Renewal requests exercise the nonce against the rendered form.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Admin\RowActionController;
use Automattic\WooCommerce\SubscriptionsLite\Admin\RowActionResult;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use RuntimeException;
use WC_Order;
use WP_HTML_Tag_Processor;
use WPDieException;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\RowActionController
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\RowActionResult
 */
final class RowActionControllerTest extends LiteIntegrationTestCase {

	/**
	 * Lite cancelled actions fired since {@see self::count_cancelled_actions()}.
	 *
	 * @var int
	 */
	private $cancelled_actions = 0;

	/**
	 * Error messages logged under Lite's source since {@see self::set_up()}, per log handler.
	 *
	 * @var array<string, array<int, string>>
	 */
	private $error_logs = [];

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->error_logs = [];
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message, $level, $context, $handler ) {
				if ( 'error' === $level && Package::EXTENSION_SLUG === ( $context['source'] ?? null ) ) {
					$this->error_logs[ spl_object_hash( $handler ) ][] = (string) $message;
				}
				return $message;
			},
			10,
			4
		);
	}

	/**
	 * The row-action failures the controller logged, as one log handler received them
	 * (the logger filters each message once per handler).
	 *
	 * @return array<int, string>
	 */
	private function get_failure_logs(): array {
		$logs = reset( $this->error_logs );

		return array_values(
			array_filter(
				false === $logs ? [] : $logs,
				static function ( string $message ): bool {
					return false !== strpos( $message, 'Admin subscription ' );
				}
			)
		);
	}

	/**
	 * Count the Lite cancelled actions fired from now on into {@see self::$cancelled_actions}.
	 */
	private function count_cancelled_actions(): void {
		$this->cancelled_actions = 0;
		add_action(
			'woocommerce_subscriptions_lite_contract_cancelled',
			function (): void {
				++$this->cancelled_actions;
			}
		);
	}

	public function test_renew_now_renews_an_active_contract_and_reports_the_order(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 1, $this->charge_count() );
		$order = wc_get_order( $this->charged_order_ids[0] );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertStringContainsString( '#' . $order->get_order_number(), $result->message(), 'The renewal order number is surfaced.' );
		$this->assert_lock_released( $contract_id );
	}

	public function test_renew_now_reports_suspended_as_not_renewable(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->create_contract(
			$this->create_customer(),
			[
				'payment_method' => 'cod',
				'status'         => ContractStatus::SUSPENDED,
			]
		);

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertSame( RowActionResult::INFO, $result->type(), 'A skipped renewal is informational, not an error.' );
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_renew_now_retries_a_past_due_renewal(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		$this->renew_now_as_admin( $contract_id );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
		$this->support_engine_charges( 'cod', 'paid' );

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 2, $this->charge_count() );
		$this->assertSame( $this->charged_order_ids[0], $this->charged_order_ids[1], 'The failed order is charged again.' );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_renew_now_reports_a_failed_charge_as_an_error(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertSame( 1, $this->charge_count() );
	}

	public function test_renew_now_reports_a_manual_renewal_order_as_awaiting_payment(): void {
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'bacs' ] );

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertSame( RowActionResult::INFO, $result->type() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_renew_now_is_forbidden_without_the_capability(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		wp_set_current_user( $this->create_customer() );

		$result = ( new RowActionController() )->handle_renew_now( [ 'contract_id' => $contract_id ] );

		$this->assertTrue( $result->is_forbidden() );
		$this->assertSame( 'You do not have permission to manage subscriptions.', $result->message() );
		$this->assertSame( 0, $this->charge_count(), 'An unauthorised request never renews.' );
		$this->assertCount( 1, Contracts::get_cycles( $contract_id ) );
	}

	public function test_renew_now_logs_the_exception_and_surfaces_a_generic_message(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		// A gateway capability lookup that throws, on the real renewal path.
		add_filter(
			'woocommerce_payment_gateway_supports',
			static function () {
				throw new RuntimeException( 'gateway lookup failed' );
			},
			20
		);

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertStringNotContainsString( 'gateway lookup failed', $result->message(), 'The internal error detail is not leaked to the merchant.' );
		$this->assertStringContainsString( 'logs', $result->message(), 'The merchant is pointed at the logs.' );
		$logs = $this->get_failure_logs();
		$this->assertCount( 1, $logs, 'The failure is logged once.' );
		$this->assertSame( sprintf( 'Admin subscription renew failed for #%d: gateway lookup failed', $contract_id ), $logs[0], 'The full exception detail is logged.' );
	}

	public function test_direct_renewal_rejects_hidden_contracts_and_both_actions_reject_foreign_contracts(): void {
		$this->support_engine_charges( 'cod' );
		$this->count_cancelled_actions();
		$customer = $this->create_customer();
		$draft    = $this->create_contract( $customer, [ 'payment_method' => 'cod' ] );
		$custom   = $this->create_contract( $customer, [ 'payment_method' => 'cod' ] );
		$foreign  = $this->seed_foreign_contract( $customer );
		$this->force_contract_status( $draft, ContractStatus::DRAFT );
		$this->store_raw_status( $custom, 'extra-status' );

		$controller = new RowActionController();
		foreach ( [ $draft, $custom, $foreign ] as $id ) {
			$status = $this->get_contract( $id )->get_status();
			$head   = Cycles::get_latest( $id );
			$result = $controller->handle_renew_now(
				[
					'contract_id'           => $id,
					'expected_status'       => ContractStatus::ACTIVE,
					'expected_cycle_id'     => null === $head ? 1 : $head->get_id(),
					'expected_cycle_status' => CycleStatus::BILLED,
					'expected_attempt'      => 1,
				]
			);
			$this->assertFalse( $result->is_success() );
			$this->assertSame( $status, $this->get_contract( $id )->get_status() );
		}
		$this->assertSame( 0, $this->charge_count() );
		$result = $controller->handle_cancel( [ 'contract_id' => $foreign ] );
		$this->assertSame( 'Subscription not found.', $result->message() );
		$result = $controller->handle_cancel( [ 'contract_id' => $custom ] );
		$this->assertFalse( $result->is_success() );
		$this->assertSame( 'extra-status', $this->get_contract( $custom )->get_status() );
		$this->assertSame( 0, $this->cancelled_actions );
	}

	public function test_merchant_can_cancel_a_draft_by_id(): void {
		$draft  = $this->seed_contract( [ 'status' => ContractStatus::DRAFT ] );
		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => $draft ] );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $draft )->get_status() );
	}

	public function test_missing_or_malformed_renewal_context_cannot_charge(): void {
		$this->support_engine_charges( 'cod' );
		$id         = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		$fields     = [
			'contract_id'           => $id,
			'expected_status'       => ContractStatus::ACTIVE,
			'expected_cycle_id'     => Cycles::get_latest( $id )->get_id(),
			'expected_cycle_status' => CycleStatus::BILLED,
			'expected_attempt'      => 1,
		];
		$controller = new RowActionController();
		foreach ( [ 'expected_status', 'expected_cycle_id', 'expected_cycle_status', 'expected_attempt' ] as $key ) {
			$params = $fields;
			unset( $params[ $key ] );
			$result = $controller->handle_renew_now( $params );
			$this->assertTrue( $result->is_invalid_input() );

			$params[ $key ] = [ $fields[ $key ] ];
			$result         = $controller->handle_renew_now( $params );
			$this->assertTrue( $result->is_invalid_input() );
		}
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_an_invalid_stored_attempt_disables_the_form_and_blocks_a_direct_renewal(): void {
		$this->support_engine_charges( 'cod' );
		$id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		Contracts::update_meta( $id, Package::EXTENSION_SLUG, '_wcsl_manual_renewal_attempt', '1x' );
		$this->assertSame( '', PageController::get_renewal_form( $this->get_contract( $id ) ) );

		$result = ( new RowActionController() )->handle_renew_now(
			[
				'contract_id'           => $id,
				'expected_status'       => ContractStatus::ACTIVE,
				'expected_cycle_id'     => Cycles::get_latest( $id )->get_id(),
				'expected_cycle_status' => CycleStatus::BILLED,
				'expected_attempt'      => 1,
			]
		);
		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertSame( 0, $this->charge_count() );
	}

	/**
	 * @testWith ["paid"]
	 *           ["none"]
	 *
	 * @param string $outcome Gateway outcome.
	 */
	public function test_a_renewal_nonce_is_bound_to_the_displayed_status_cycle_and_attempt( string $outcome ): void {
		$this->support_engine_charges( 'cod', $outcome );
		$id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		if ( 'none' === $outcome ) {
			$this->renew_now_as_admin( $id );
		}
		$before = $this->charge_count();
		$form   = new WP_HTML_Tag_Processor( PageController::get_renewal_form( $this->get_contract( $id ) ) );
		$fields = [];
		while ( $form->next_tag( 'input' ) ) {
			$fields[ $form->get_attribute( 'name' ) ] = $form->get_attribute( 'value' );
		}
		$this->assertArrayHasKey( '_wpnonce', $fields );
		$controller = new RowActionController();
		$changes    = [
			'contract_id'           => (string) ( $id + 1 ),
			'expected_status'       => ContractStatus::SUSPENDED,
			'expected_cycle_id'     => (string) ( (int) $fields['expected_cycle_id'] + 1 ),
			'expected_cycle_status' => CycleStatus::FAILED,
			'expected_attempt'      => '3',
		];
		// Catch the admin-post redirect before exit, including any unexpected accepted request.
		add_filter(
			'wp_redirect',
			static function () {
				throw new RuntimeException( 'redirect' );
			}
		);
		try {
			$_REQUEST['_wpnonce'] = $fields['_wpnonce'];
			foreach ( $changes as $name => $value ) {
				$_POST = [ $name => $value ] + $fields;
				try {
					$controller->renew_now_request();
					$this->fail( 'The changed field must invalidate the nonce.' );
				} catch ( WPDieException $e ) {
					$this->assertSame( $before, $this->charge_count() );
				}
			}

			$_POST = $fields;
			for ( $i = 0; $i < 2; $i++ ) {
				try {
					$controller->renew_now_request();
				} catch ( RuntimeException $e ) {
					$this->assertSame( 'redirect', $e->getMessage() );
				}
				$this->assertSame( $before + 1, $this->charge_count(), 'Resubmitting the form cannot charge twice.' );
			}
			$fresh = PageController::get_renewal_form( $this->get_contract( $id ) );
			$this->assertStringContainsString( 'name="expected_attempt" value="' . ( $before + 2 ) . '"', $fresh );
		} finally {
			$_POST = [];
			unset( $_REQUEST['_wpnonce'] );
		}
	}

	public function test_suspend_suspends_an_active_contract_and_records_the_merchant(): void {
		$contract_id = $this->seed_contract();

		$result = ( new RowActionController() )->handle_suspend( [ 'contract_id' => $contract_id ] );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( sprintf( 'Subscription #%d suspended.', $contract_id ), $result->message() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::SUSPENDED, $contract->get_status() );
		$this->assertNull( $contract->get_next_payment_gmt() );
		$entries = $this->get_history( $contract_id );
		$this->assertCount( 1, $entries );
		$this->assertSame( History::TYPE_SUSPENDED, $entries[0]->get_type() );
		$this->assertSame(
			[
				'role'    => History::ROLE_MERCHANT,
				'user_id' => get_current_user_id(),
			],
			$entries[0]->get_payload()['actor']
		);
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_repeated_suspend_succeeds_and_records_nothing_more(): void {
		$contract_id = $this->seed_contract();
		( new RowActionController() )->handle_suspend( [ 'contract_id' => $contract_id ] );

		$result = ( new RowActionController() )->handle_suspend( [ 'contract_id' => $contract_id ] );

		$this->assertTrue( $result->is_success() );
		$this->assertCount( 1, $this->get_history( $contract_id, History::TYPE_SUSPENDED ) );
	}

	public function test_suspend_reports_a_status_that_is_not_active_without_logging_a_failure(): void {
		$contract_id = $this->seed_contract( [ 'status' => ContractStatus::PAST_DUE ] );

		$result = ( new RowActionController() )->handle_suspend( [ 'contract_id' => $contract_id ] );

		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertSame( 'Only an active subscription can be suspended.', $result->message() );
		$this->assertSame( [], $this->get_failure_logs() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_suspend_reports_a_missing_foreign_or_unnamed_contract_as_not_found(): void {
		$foreign_id = $this->seed_foreign_contract( $this->create_customer() );

		foreach ( [ [ 'contract_id' => 4242424 ], [ 'contract_id' => $foreign_id ], [] ] as $params ) {
			$result = ( new RowActionController() )->handle_suspend( $params );

			$this->assertSame( RowActionResult::ERROR, $result->type() );
			$this->assertSame( 'Subscription not found.', $result->message() );
		}
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $foreign_id )->get_status() );
		$this->assertSame( [], $this->get_failure_logs() );
	}

	public function test_suspend_is_forbidden_without_the_capability(): void {
		$contract_id = $this->seed_contract();
		wp_set_current_user( $this->create_customer() );

		$result = ( new RowActionController() )->handle_suspend( [ 'contract_id' => $contract_id ] );

		$this->assertTrue( $result->is_forbidden() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_suspend_under_another_operations_lock_reports_the_operation_in_progress(): void {
		$contract_id = $this->seed_contract();
		$this->hold_lock( $contract_id, 'renewal' );

		$result = ( new RowActionController() )->handle_suspend( [ 'contract_id' => $contract_id ] );

		$this->assertSame( RowActionResult::INFO, $result->type() );
		$this->assertSame( sprintf( 'Another change to subscription #%d is in progress (renewal). Try again shortly.', $contract_id ), $result->message() );
		$this->assertSame( [], $this->get_failure_logs() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_suspend_logs_a_storage_failure_and_surfaces_a_generic_message(): void {
		$contract_id = $this->seed_contract();
		$this->fail_next_query( '/^UPDATE `' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . '`/' );

		$result = ( new RowActionController() )->handle_suspend( [ 'contract_id' => $contract_id ] );

		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertSame( 'The subscription could not be suspended. Check the WooCommerce logs for details.', $result->message() );
		$logs = $this->get_failure_logs();
		$this->assertCount( 1, $logs );
		$this->assertStringContainsString( sprintf( 'Admin subscription suspend failed for #%d', $contract_id ), $logs[0] );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_the_suspend_form_submits_and_its_nonce_is_bound_to_the_contract(): void {
		$contract_id = $this->seed_contract();
		$other_id    = $this->seed_contract();
		$form        = new WP_HTML_Tag_Processor( PageController::get_suspend_form( $this->get_contract( $contract_id ) ) );
		$fields      = [];
		while ( $form->next_tag( 'input' ) ) {
			$fields[ $form->get_attribute( 'name' ) ] = $form->get_attribute( 'value' );
		}
		$this->assertSame( PageController::ACTION_SUSPEND, $fields['action'] );
		// Catch the admin-post redirect before exit.
		add_filter(
			'wp_redirect',
			static function () {
				throw new RuntimeException( 'redirect' );
			}
		);
		$controller = new RowActionController();
		try {
			$_REQUEST['_wpnonce'] = $fields['_wpnonce'];
			$_POST                = [ 'contract_id' => (string) $other_id ] + $fields;
			try {
				$controller->suspend_request();
				$this->fail( 'Another contract must invalidate the nonce.' );
			} catch ( WPDieException $e ) {
				$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $other_id )->get_status() );
			}

			$_POST = $fields;
			try {
				$controller->suspend_request();
				$this->fail( 'The request must redirect.' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'redirect', $e->getMessage() );
			}
			$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		} finally {
			$_POST = [];
			unset( $_REQUEST['_wpnonce'] );
		}
	}

	public function test_cancel_runs_lite_s_cancel_flow_for_an_authorised_request(): void {
		$contract_id = $this->seed_contract();
		$this->count_cancelled_actions();

		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => $contract_id ] );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( sprintf( 'Subscription #%d cancelled.', $contract_id ), $result->message() );
		$this->assertSame( 1, $this->cancelled_actions, 'The Lite cancelled action fires.' );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
		$this->assertNull( $this->get_contract( $contract_id )->get_next_payment_gmt() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_cancel_in_wp_admin_by_a_store_manager_who_is_the_customer_records_the_merchant(): void {
		$manager_id  = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		$contract_id = $this->seed_contract( [ 'customer_id' => $manager_id ] );
		wp_set_current_user( $manager_id );
		set_current_screen( 'subscriptions_page_wc-subscriptions-lite' );

		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => $contract_id ] );

		$this->assertTrue( $result->is_success() );
		$entries = $this->get_history( $contract_id, History::TYPE_CANCELLED );
		$this->assertCount( 1, $entries );
		$this->assertSame(
			[
				'role'    => History::ROLE_MERCHANT,
				'user_id' => $manager_id,
			],
			$entries[0]->get_payload()['actor']
		);
	}

	public function test_cancel_reports_a_missing_contract_as_not_found(): void {
		$this->count_cancelled_actions();

		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => 4242424 ] );

		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertSame( 'Subscription not found.', $result->message() );
		$this->assertSame( 0, $this->cancelled_actions );
		$this->assertSame( [], $this->get_failure_logs(), 'A plain not-found is not logged as a failure.' );
	}

	public function test_cancel_reports_a_status_it_cannot_cancel_as_a_failure(): void {
		$contract_id = $this->seed_contract( [ 'status' => ContractStatus::EXPIRED ] );

		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => $contract_id ] );

		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertSame( 'The subscription could not be cancelled. Check the WooCommerce logs for details.', $result->message() );
		$this->assertCount( 1, $this->get_failure_logs(), 'The refused cancel is logged.' );
		$this->assertSame( ContractStatus::EXPIRED, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_cancel_is_forbidden_without_the_capability(): void {
		$contract_id = $this->seed_contract();
		$this->count_cancelled_actions();
		wp_set_current_user( $this->create_customer() );

		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => $contract_id ] );

		$this->assertTrue( $result->is_forbidden() );
		$this->assertSame( 'You do not have permission to manage subscriptions.', $result->message() );
		$this->assertSame( 0, $this->cancelled_actions, 'An unauthorised request never reaches the cancel.' );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_cancel_logs_the_exception_and_surfaces_a_generic_message(): void {
		$contract_id = $this->seed_contract();
		// A cancelled-action callback that throws on the real cancel path, after the cancel is stored.
		add_action(
			'woocommerce_subscriptions_lite_contract_cancelled',
			static function (): void {
				throw new RuntimeException( 'cancelled listener failed' );
			}
		);

		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => $contract_id ] );

		$this->assertSame( RowActionResult::ERROR, $result->type() );
		$this->assertStringNotContainsString( 'cancelled listener failed', $result->message(), 'The internal error detail is not leaked to the merchant.' );
		$this->assertStringContainsString( 'logs', $result->message(), 'The merchant is pointed at the logs.' );
		$logs = $this->get_failure_logs();
		$this->assertCount( 1, $logs, 'The failure is logged once.' );
		$this->assertSame( sprintf( 'Admin subscription cancel failed for #%d: cancelled listener failed', $contract_id ), $logs[0], 'The full exception detail is logged.' );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status(), 'The listener runs after the cancel is stored.' );
		$this->assert_lock_released( $contract_id );
	}

	public function test_cancel_rejects_a_missing_contract_id_before_the_cancel(): void {
		$this->count_cancelled_actions();

		$result = ( new RowActionController() )->handle_cancel( [] );

		$this->assertSame( RowActionResult::ERROR, $result->type(), 'No contract id resolves to not found.' );
		$this->assertSame( 'Subscription not found.', $result->message() );
		$this->assertSame( 0, $this->cancelled_actions, 'A missing contract id never reaches the cancel.' );
		$this->assertSame( [], $this->get_failure_logs() );
	}

	public function test_redirect_target_returns_the_origin_page_and_falls_back_to_the_list(): void {
		$controller = new RowActionController();
		$call       = function ( $referer ) {
			return $this->redirect_target( $referer );
		};

		// An action triggered from the detail page returns to the detail page, not the list.
		$detail = admin_url( 'admin.php?page=wc-subscriptions-lite&action=view&id=7' );
		$this->assertSame( $detail, $call->call( $controller, $detail ) );

		// No local referer (missing or empty) falls back to the list.
		$this->assertSame( PageController::page_url(), $call->call( $controller, false ) );
		$this->assertSame( PageController::page_url(), $call->call( $controller, '' ) );
	}

	public function test_register_binds_the_admin_post_handlers(): void {
		RowActionController::register();

		$this->assertNotFalse( has_action( 'admin_post_woocommerce_subscriptions_lite_renew_now' ) );
		$this->assertNotFalse( has_action( 'admin_post_woocommerce_subscriptions_lite_suspend_admin' ) );
		$this->assertNotFalse( has_action( 'admin_post_woocommerce_subscriptions_lite_cancel_admin' ) );
	}

	public function test_renew_now_under_another_operations_lock_reports_the_operation_in_progress(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		$this->hold_lock( $contract_id, 'engine_due_dispatch' );

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertSame( RowActionResult::INFO, $result->type() );
		$this->assertSame( sprintf( 'Another change to subscription #%d is in progress (renewal). Try again shortly.', $contract_id ), $result->message() );
		$this->assertSame( [], $this->get_failure_logs(), 'A conflict is not an error.' );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertCount( 1, Contracts::get_cycles( $contract_id ), 'Nothing renewed.' );
	}

	public function test_cancel_under_another_operations_lock_reports_the_operation_in_progress(): void {
		$contract_id = $this->seed_contract();
		$this->hold_lock( $contract_id, 'renewal' );

		$result = ( new RowActionController() )->handle_cancel( [ 'contract_id' => $contract_id ] );

		$this->assertSame( RowActionResult::INFO, $result->type() );
		$this->assertSame( sprintf( 'Another change to subscription #%d is in progress (renewal). Try again shortly.', $contract_id ), $result->message() );
		$this->assertSame( [], $this->get_failure_logs() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}
}
