<?php
/**
 * Integration tests for suspending a subscription.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\LifecycleNotAllowedException;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperations;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use WC_Order;
use WP_Error;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension
 */
final class SuspensionTest extends LiteIntegrationTestCase {

	public function test_suspend_stops_the_schedule_and_leaves_paid_periods_alone(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order( $contract_id, $customer_id );
		Contracts::update(
			$contract_id,
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'next_payment_gmt' => Contracts::get_cycles( $contract_id, 1 )[0]->get_ends_at_gmt(),
			]
		);
		$before      = $this->get_contract( $contract_id );
		$cycles      = Contracts::get_cycles( $contract_id );
		$billing_day = BillingDay::read( $contract_id );

		$suspended = ( new Suspension() )->suspend( $contract_id );

		$this->assertInstanceOf( ContractView::class, $suspended );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::SUSPENDED, $stored->get_status() );
		$this->assertNull( $stored->get_next_payment_gmt() );
		$this->assertSame( $before->get_end_gmt(), $stored->get_end_gmt() );
		$this->assertSame( $before->get_last_payment_gmt(), $stored->get_last_payment_gmt() );
		$this->assertEquals( $cycles, Contracts::get_cycles( $contract_id ) );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertNotNull( $billing_day );
		$this->assertSame( $billing_day, BillingDay::read( $contract_id ) );
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * @testWith ["pending", "pending"]
	 *           ["failed", "failed"]
	 *
	 * @param string $order_status Renewal order status before the suspension.
	 * @param string $cycle_status Its cycle's status.
	 */
	public function test_suspend_cancels_an_unpaid_renewal_and_its_order( string $order_status, string $cycle_status ): void {
		$customer_id    = $this->create_customer();
		$contract_id    = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order          = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => $order_status,
				'cycle_status' => $cycle_status,
			]
		);
		$history_before = $this->get_history_types( $contract_id );

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), sprintf( 'Order cancelled because subscription #%d was suspended.', $contract_id ) ) );
		$cycles = Contracts::get_cycles( $contract_id );
		$this->assertCount( 2, $cycles, 'No cycle is added.' );
		$this->assertSame( CycleStatus::CANCELLED, $cycles[0]->get_status() );
		$this->assertSame( CycleStatus::BILLED, $cycles[1]->get_status(), 'The paid period is kept.' );
		$this->assertSame( array_merge( $history_before, [ History::TYPE_SUSPENDED ] ), $this->get_history_types( $contract_id ), 'No past due or failure is recorded.' );
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_payment_arriving_for_the_order_cancelled_by_suspend_is_flagged_for_a_refund(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => OrderStatus::FAILED,
				'cycle_status' => CycleStatus::FAILED,
			]
		);
		( new Suspension() )->suspend( $contract_id );
		$last_payment = $this->get_contract( $contract_id )->get_last_payment_gmt();

		wc_get_order( $order->get_id() )->payment_complete();

		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'Refund this payment.' ) );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::SUSPENDED, $stored->get_status() );
		$this->assertSame( $last_payment, $stored->get_last_payment_gmt() );
		$this->assertSame( CycleStatus::CANCELLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
	}

	public function test_suspend_leaves_a_payment_awaiting_confirmation_to_settlement(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => OrderStatus::ON_HOLD,
				'cycle_status' => CycleStatus::PROCESSING,
			]
		);

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::PROCESSING, Contracts::get_cycles( $contract_id )[0]->get_status() );
	}

	public function test_an_order_cancelled_by_suspend_is_cancelled_again_after_a_late_refusal(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => OrderStatus::PENDING,
				'cycle_status' => CycleStatus::PENDING,
			]
		);
		( new Suspension() )->suspend( $contract_id );

		wc_get_order( $order->get_id() )->update_status( OrderStatus::FAILED );

		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::CANCELLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertNotContains( History::TYPE_PAST_DUE, $this->get_history_types( $contract_id ) );
		$this->assertCount( 2, $this->get_order_notes_containing( $order->get_id(), sprintf( 'Order cancelled because subscription #%d was suspended.', $contract_id ) ) );
	}

	public function test_a_suspension_that_cannot_update_the_subscription_changes_nothing_and_can_be_repeated(): void {
		$customer_id  = $this->create_customer();
		$contract_id  = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order        = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => OrderStatus::FAILED,
				'cycle_status' => CycleStatus::FAILED,
			]
		);
		$next_payment = $this->get_contract( $contract_id )->get_next_payment_gmt();
		$this->fail_next_query( self::contract_update( 'suspended' ) );

		$failure = null;
		try {
			( new Suspension() )->suspend( $contract_id );
		} catch ( RuntimeException $e ) {
			$failure = $e;
		}

		$this->assertNotNull( $failure, 'The failed contract write is thrown.' );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $stored->get_status(), 'The merchant can suspend again.' );
		$this->assertSame( $next_payment, $stored->get_next_payment_gmt() );
		$this->assertSame( OrderStatus::FAILED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::FAILED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ), 'Nothing is left to finish.' );
		$this->assert_lock_released( $contract_id );

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( CycleStatus::CANCELLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertCount( 1, array_keys( $this->get_history_types( $contract_id ), History::TYPE_SUSPENDED, true ) );
	}

	public function test_suspend_keeps_an_end_date_already_set(): void {
		$contract_id = $this->seed_contract( [ 'end_gmt' => '2099-06-01 00:00:00' ] );

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( '2099-06-01 00:00:00', $this->get_contract( $contract_id )->get_end_gmt() );
	}

	public function test_a_due_contract_does_not_renew_after_it_is_suspended(): void {
		$this->support_engine_charges( 'cod' );
		$now         = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$contract_id = $this->create_contract(
			$this->create_customer(),
			[
				'payment_method' => 'cod',
				'date_paid'      => $now->modify( '-33 days' )->format( 'Y-m-d H:i:s' ),
			]
		);
		$this->assertLessThan( $now->format( 'Y-m-d H:i:s' ), $this->get_contract( $contract_id )->get_next_payment_gmt(), 'The contract is due.' );

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( 0, $this->run_due_dispatch( $now->modify( '+3 months' ) ) );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertCount( 1, Contracts::get_cycles( $contract_id ) );
		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_suspend_records_the_merchant_the_time_and_the_cleared_date_once(): void {
		$merchant_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $merchant_id );
		$contract_id = $this->seed_contract();

		( new Suspension() )->suspend( $contract_id );
		$repeated = ( new Suspension() )->suspend( $contract_id );

		$this->assertInstanceOf( ContractView::class, $repeated );
		$this->assertSame( ContractStatus::SUSPENDED, $repeated->get_status() );
		$this->assertSame( [ History::TYPE_SUSPENDED ], $this->get_history_types( $contract_id ), 'A repeat records nothing.' );
		$entry = $this->get_history( $contract_id )[0];
		$this->assertSame(
			[
				'actor'            => [
					'role'    => History::ROLE_MERCHANT,
					'user_id' => $merchant_id,
				],
				'next_payment_gmt' => '2099-01-01 00:00:00',
			],
			$entry->get_payload()
		);
		$this->assertEqualsWithDelta( time(), strtotime( $entry->get_date_created_gmt() . ' UTC' ), 60 );
	}

	public function test_suspend_without_a_next_payment_records_a_null_date(): void {
		$contract_id = $this->seed_contract( [ 'next_payment_gmt' => null ] );

		( new Suspension() )->suspend( $contract_id );

		$payload = $this->get_history( $contract_id )[0]->get_payload();
		$this->assertArrayHasKey( 'next_payment_gmt', $payload );
		$this->assertNull( $payload['next_payment_gmt'] );
	}

	/**
	 * @testWith ["draft"]
	 *           ["past-due"]
	 *           ["pending-cancellation"]
	 *           ["cancelled"]
	 *           ["expired"]
	 *
	 * @param string $status Status suspend refuses.
	 */
	public function test_suspend_refuses_any_other_status( string $status ): void {
		$contract_id = $this->seed_contract( [ 'status' => $status ] );

		try {
			( new Suspension() )->suspend( $contract_id );
			$this->fail( 'Expected LifecycleNotAllowedException.' );
		} catch ( LifecycleNotAllowedException $e ) {
			$stored = $this->get_contract( $contract_id );
			$this->assertSame( $status, $stored->get_status() );
			$this->assertSame( '2099-01-01 00:00:00', $stored->get_next_payment_gmt(), 'Nothing was written.' );
			$this->assertSame( [], $this->get_history( $contract_id ) );
		}
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_missing_or_foreign_contract_returns_null(): void {
		$foreign_id = $this->seed_foreign_contract( $this->create_customer() );

		$this->assertNull( ( new Suspension() )->suspend( 4242424 ) );
		$this->assertNull( ( new Suspension() )->suspend( $foreign_id ) );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $foreign_id )->get_status() );
	}

	public function test_suspend_under_another_operations_lock_returns_the_conflict(): void {
		$contract_id = $this->seed_contract();
		$this->hold_lock( $contract_id, 'renewal' );

		$result = ( new Suspension() )->suspend( $contract_id );

		$this->assert_lock_conflict( $result, $contract_id, 'renewal' );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( [], $this->get_history( $contract_id ) );
	}

	public function test_suspend_rechecks_the_status_after_taking_the_lock(): void {
		$contract_id = $this->seed_contract();
		$table       = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$change      = function ( $query ) use ( $contract_id, $table, &$change ) {
			if ( is_string( $query ) && 0 === strpos( $query, "UPDATE {$table} SET lock_token = " ) ) {
				remove_filter( 'query', $change );
				$this->force_contract_status( $contract_id, ContractStatus::PAST_DUE );
			}
			return $query;
		};
		add_filter( 'query', $change );

		try {
			( new Suspension() )->suspend( $contract_id );
			$this->fail( 'Expected LifecycleNotAllowedException.' );
		} catch ( LifecycleNotAllowedException $e ) {
			$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
			$this->assertSame( [], $this->get_history( $contract_id ) );
		} finally {
			remove_filter( 'query', $change );
		}
		$this->assert_lock_released( $contract_id );
	}

	public function test_suspend_holds_its_own_lock_while_it_writes(): void {
		$contract_id = $this->seed_contract();
		$table       = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$operations  = [];
		add_filter(
			'query',
			function ( $query ) use ( $contract_id, $table, &$operations ) {
				if ( is_string( $query ) && 0 === strpos( $query, "UPDATE `{$table}`" ) ) {
					$operations[] = $this->get_contract( $contract_id )->get_lock_state()['operation'] ?? null;
				}
				return $query;
			}
		);

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( [ Suspension::OPERATION ], $operations );
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * An active contract with an unpaid renewal, and a merchant as the current user.
	 *
	 * @return array{0: int, 1: WC_Order, 2: int} Contract id, renewal order, merchant's user id.
	 */
	private function seed_unpaid_renewal_for_merchant(): array {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal();
		$merchant_id             = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $merchant_id );

		return [ $contract_id, $order, $merchant_id ];
	}

	/**
	 * Assert the state an uninterrupted suspension of {@see self::seed_unpaid_renewal_for_merchant()} ends in.
	 *
	 * @param int    $contract_id  Contract id.
	 * @param int    $order_id     Renewal order id.
	 * @param int    $merchant_id  Who suspended it.
	 * @param string $next_payment The next payment date before.
	 */
	private function assert_suspended_completely( int $contract_id, int $order_id, int $merchant_id, string $next_payment ): void {
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::SUSPENDED, $stored->get_status() );
		$this->assertNull( $stored->get_next_payment_gmt() );
		$this->assertSame( CycleStatus::CANCELLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order_id )->get_status() );
		$entries = $this->get_history( $contract_id, History::TYPE_SUSPENDED );
		$this->assertCount( 1, $entries );
		$this->assertSame(
			[
				'actor'            => [
					'role'    => History::ROLE_MERCHANT,
					'user_id' => $merchant_id,
				],
				'next_payment_gmt' => $next_payment,
			],
			$entries[0]->get_payload()
		);
		$this->assertNotContains( History::TYPE_ACTION_NEEDED, $this->get_history_types( $contract_id ) );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assert_lock_released( $contract_id );
	}

	public function test_suspend_leaves_no_record_behind(): void {
		[ $contract_id, $order, $merchant_id ] = $this->seed_unpaid_renewal_for_merchant();
		$next_payment                          = $this->get_contract( $contract_id )->get_next_payment_gmt();

		( new Suspension() )->suspend( $contract_id );

		$this->assert_suspended_completely( $contract_id, $order->get_id(), $merchant_id, $next_payment );
	}

	/**
	 * @testWith ["cycle"]
	 *           ["history"]
	 *           ["record"]
	 *
	 * @param string $write The write that fails after the subscription update.
	 */
	public function test_the_retry_completes_a_suspension_cut_short( string $write ): void {
		[ $contract_id, $order, $merchant_id ] = $this->seed_unpaid_renewal_for_merchant();
		$next_payment                          = $this->get_contract( $contract_id )->get_next_payment_gmt();
		$patterns                              = [
			'cycle'   => self::cycle_update(),
			'history' => self::history_insert(),
			'record'  => self::contract_meta_delete(),
		];

		$this->interrupt_suspension( $contract_id, $patterns[ $write ] );
		$this->assert_lock_released( $contract_id );
		$this->retry_pending_operation( $contract_id );

		$this->assert_suspended_completely( $contract_id, $order->get_id(), $merchant_id, $next_payment );
	}

	public function test_suspend_starts_over_after_a_suspension_that_never_took_effect(): void {
		[ $contract_id, $order, $merchant_id ] = $this->seed_unpaid_renewal_for_merchant();
		$next_payment                          = $this->get_contract( $contract_id )->get_next_payment_gmt();
		$this->leave_unstarted_suspension( $contract_id );

		( new Suspension() )->suspend( $contract_id );

		$this->assert_suspended_completely( $contract_id, $order->get_id(), $merchant_id, $next_payment );
	}

	public function test_suspend_again_completes_a_suspension_cut_short(): void {
		[ $contract_id, $order, $merchant_id ] = $this->seed_unpaid_renewal_for_merchant();
		$next_payment                          = $this->get_contract( $contract_id )->get_next_payment_gmt();
		$this->interrupt_suspension( $contract_id, self::cycle_update() );

		$suspended = ( new Suspension() )->suspend( $contract_id );

		$this->assertInstanceOf( ContractView::class, $suspended );
		$this->assert_suspended_completely( $contract_id, $order->get_id(), $merchant_id, $next_payment );
	}

	public function test_suspend_is_refused_while_an_earlier_operation_cannot_be_cleared(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal_for_merchant();
		$this->leave_unstarted_suspension( $contract_id );
		$this->fail_next_query( self::contract_meta_delete() );

		$refused = ( new Suspension() )->suspend( $contract_id );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( sprintf( 'Another change to subscription #%d is in progress.', $contract_id ), $refused->get_error_message() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( [], $this->get_history( $contract_id, History::TYPE_SUSPENDED ) );
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_refused_suspend_does_not_record_a_missed_payment(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order( $contract_id, $customer_id, [ 'cycle_status' => CycleStatus::PENDING ] );
		$this->assertTrue( $order->is_paid() );
		$this->force_contract_status( $contract_id, ContractStatus::PENDING_CANCELLATION );
		$history = $this->get_history_types( $contract_id );

		$refusal = null;
		try {
			( new Suspension() )->suspend( $contract_id );
		} catch ( LifecycleNotAllowedException $e ) {
			$refusal = $e;
		}

		$this->assertNotNull( $refusal );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( CycleStatus::PENDING, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertSame( $history, $this->get_history_types( $contract_id ) );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
	}

	public function test_a_suspension_whose_record_cannot_be_stored_changes_nothing(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal_for_merchant();
		$before                  = $this->get_contract( $contract_id );
		$this->fail_next_query( self::insert_into( SchemaInstaller::TABLE_CONTRACT_META ) );

		$failure = null;
		try {
			( new Suspension() )->suspend( $contract_id );
		} catch ( RuntimeException $e ) {
			$failure = $e;
		}

		$this->assertNotNull( $failure );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $stored->get_status() );
		$this->assertSame( $before->get_next_payment_gmt(), $stored->get_next_payment_gmt() );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
	}

	public function test_an_order_that_cannot_be_cancelled_does_not_keep_the_record(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal_for_merchant();
		$this->capture_log();
		add_action(
			'woocommerce_before_order_object_save',
			static function (): void {
				throw new RuntimeException( 'Order storage is down.' );
			}
		);

		$suspended = ( new Suspension() )->suspend( $contract_id );

		$this->assertInstanceOf( ContractView::class, $suspended );
		$this->assertSame( CycleStatus::CANCELLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertTrue( $this->has_logged( sprintf( 'Renewal order %d of contract %d could not be cancelled', $order->get_id(), $contract_id ) ) );
	}

	public function test_callbacks_on_the_cancelled_order_see_a_suspended_subscription(): void {
		[ $contract_id ] = $this->seed_unpaid_renewal_for_merchant();
		$seen            = [];
		add_action(
			'woocommerce_order_status_cancelled',
			function () use ( $contract_id, &$seen ): void {
				$seen[] = $this->get_contract( $contract_id )->get_status();
				$seen[] = Contracts::get_cycles( $contract_id )[0]->get_status();
			}
		);

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( [ ContractStatus::SUSPENDED, CycleStatus::CANCELLED ], $seen );
	}

	public function test_a_renewal_paid_before_the_retry_is_left_alone(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal_for_merchant();
		$this->interrupt_suspension( $contract_id, self::cycle_update() );
		$lock = $this->hold_lock( $contract_id );
		Contracts::transition_cycle(
			Contracts::get_cycles( $contract_id )[0]->get_id(),
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'from_status'    => CycleStatus::PENDING,
				'to_status'      => CycleStatus::BILLED,
			],
			$lock
		);
		$lock->release();

		$this->retry_pending_operation( $contract_id );

		$this->assertSame( CycleStatus::BILLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 1, $this->get_history( $contract_id, History::TYPE_SUSPENDED ) );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
	}

	/**
	 * A paid renewal that settlement did not finish recording: the cycle is still open, or billed
	 * while the subscription update was missed.
	 *
	 * @testWith ["pending"]
	 *           ["billed"]
	 *
	 * @param string $cycle_status Status the interrupted settlement left the cycle in.
	 */
	public function test_suspend_records_a_missed_payment_first( string $cycle_status ): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order( $contract_id, $customer_id, [ 'cycle_status' => $cycle_status ] );
		$order->set_date_paid( '2026-02-15 08:00:00' );
		$order->save();
		$before = $this->get_contract( $contract_id );
		$paid   = [];
		add_action(
			'woocommerce_subscriptions_lite_renewal_paid',
			static function ( ContractView $contract ) use ( &$paid ): void {
				$paid[] = $contract->get_status();
			}
		);

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( [ ContractStatus::ACTIVE ], $paid, 'The payment is recorded before the subscription is suspended.' );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::SUSPENDED, $stored->get_status() );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $order->get_date_paid()->getTimestamp() ), $stored->get_last_payment_gmt() );
		$this->assertSame( CycleStatus::BILLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertCount( 1, $this->get_history( $contract_id, History::TYPE_RENEWAL_PAID ) );
		$cleared = $this->get_history( $contract_id, History::TYPE_SUSPENDED )[0]->get_payload()['next_payment_gmt'];
		$this->assertGreaterThan( $before->get_next_payment_gmt(), $cleared, 'The history keeps the date after the paid period.' );
	}

	public function test_a_past_due_subscription_whose_renewal_is_paid_can_be_suspended(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract(
			$customer_id,
			[
				'payment_method' => 'cod',
				'status'         => ContractStatus::PAST_DUE,
			]
		);
		$this->create_renewal_order( $contract_id, $customer_id, [ 'cycle_status' => CycleStatus::FAILED ] );

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( CycleStatus::BILLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
	}
}
