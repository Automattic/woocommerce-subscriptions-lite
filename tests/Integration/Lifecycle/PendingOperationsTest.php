<?php
/**
 * Integration tests for finishing an interrupted operation, with a suspension as the operation.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperation;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperations;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use InvalidArgumentException;
use RuntimeException;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperations
 */
final class PendingOperationsTest extends LiteIntegrationTestCase {

	private const RETRY_HOOK = 'woocommerce_subscriptions_lite_finish_operation';

	/**
	 * Store a record on a suspended contract as a process that died left it.
	 *
	 * @param int      $contract_id Contract id.
	 * @param WC_Order $order       Its unpaid renewal order.
	 * @param int      $attempts    Attempts started so far.
	 */
	private function leave_suspension( int $contract_id, WC_Order $order, int $attempts ): void {
		$operation = PendingOperation::create( Suspension::OPERATION, History::get_actor( null ), Contracts::get_cycles( $contract_id )[0]->get_id(), $order->get_id(), null );
		$this->store_record( $contract_id, array_merge( $operation->to_payload(), [ 'attempts' => $attempts ] ) );
		$this->force_contract_status( $contract_id, ContractStatus::SUSPENDED );
	}

	/**
	 * Store a raw value as the contract's record.
	 *
	 * @param int   $contract_id Contract id.
	 * @param mixed $value       Stored value.
	 */
	private function store_record( int $contract_id, $value ): void {
		Contracts::add_meta( $contract_id, Package::EXTENSION_SLUG, '_wcsl_pending_operation', $value );
	}

	/**
	 * Attempts counted on the contract's record.
	 *
	 * @param int $contract_id Contract id.
	 */
	private function get_attempts( int $contract_id ): int {
		$operation = PendingOperation::from_payload( Contracts::get_meta( $contract_id, '_wcsl_pending_operation', true ) );
		$this->assertNotNull( $operation );

		return $operation->get_attempts();
	}

	/**
	 * The texts of the contract's "Action needed" entries.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<int, string>
	 */
	private function get_warnings( int $contract_id ): array {
		$texts = [];
		foreach ( $this->get_history( $contract_id, History::TYPE_ACTION_NEEDED ) as $entry ) {
			$texts[] = $entry->get_payload()['text'];
		}

		return $texts;
	}

	/**
	 * Pending retries of the contract.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<int|string, mixed>
	 */
	private function get_retries( int $contract_id ): array {
		return $this->get_pending_actions( self::RETRY_HOOK, [ 'contract_id' => $contract_id ] );
	}

	/**
	 * Drop the contract's pending retries, so a test sees only the ones scheduled after.
	 *
	 * @param int $contract_id Contract id.
	 */
	private function clear_retries( int $contract_id ): void {
		as_unschedule_all_actions( self::RETRY_HOOK, [ 'contract_id' => $contract_id ] );
		$this->assertSame( [], $this->get_retries( $contract_id ) );
	}

	public function test_acquire_takes_the_lock_when_nothing_is_pending(): void {
		$contract_id = $this->seed_contract();

		$lock = PendingOperations::acquire( $contract_id, 'test' );

		$this->assertInstanceOf( ContractLock::class, $lock );
		$this->assertSame( $lock, HeldLocks::get( $contract_id ) );
		HeldLocks::release( $lock );
		$this->assertSame( [], $this->get_history( $contract_id ) );
	}

	public function test_acquire_under_another_operations_lock_leaves_the_record_alone(): void {
		[ $contract_id ] = $this->seed_unpaid_renewal();
		$this->interrupt_suspension( $contract_id );
		$this->hold_lock( $contract_id, 'renewal' );

		$this->assertNull( PendingOperations::acquire( $contract_id, 'test' ) );

		$this->assert_lock_conflict( HeldLocks::get_conflict( $contract_id ), $contract_id, 'renewal' );
		$this->assertSame( 1, $this->get_attempts( $contract_id ) );
	}

	public function test_acquire_is_refused_like_a_taken_lock_while_the_operation_cannot_be_finished(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal();
		$this->interrupt_suspension( $contract_id );
		$this->fail_next_query( self::history_insert() );

		$this->assertNull( PendingOperations::acquire( $contract_id, 'test' ) );

		$conflict = HeldLocks::get_conflict( $contract_id );
		$this->assertNotNull( $conflict );
		$this->assertSame( sprintf( 'Another change to subscription #%d is in progress.', $contract_id ), $conflict->get_error_message() );
		$this->assert_lock_released( $contract_id );
		$this->assertSame( 2, $this->get_attempts( $contract_id ) );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_a_process_that_died_after_the_record_leaves_the_subscription_as_it_was(): void {
		$contract_id = $this->seed_contract();
		$this->leave_unstarted_suspension( $contract_id );
		$this->capture_log();

		$this->retry_pending_operation( $contract_id );

		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $stored->get_status() );
		$this->assertSame( '2099-01-01 00:00:00', $stored->get_next_payment_gmt() );
		$this->assertSame( [], $this->get_history( $contract_id ) );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertTrue( $this->has_logged( 'its record is dropped' ) );
	}

	public function test_a_process_that_died_after_the_subscription_update_is_completed_once_its_lock_expired(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal();
		$this->leave_suspension( $contract_id, $order, 1 );
		$this->hold_lock( $contract_id, Suspension::OPERATION );
		$this->retry_pending_operation( $contract_id );
		$this->assertSame( 1, $this->get_attempts( $contract_id ), 'The dead process still holds the lock.' );

		$this->expire_held_locks();
		$this->retry_pending_operation( $contract_id );

		$this->assertSame( CycleStatus::CANCELLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 1, $this->get_history( $contract_id, History::TYPE_SUSPENDED ) );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
	}

	public function test_an_operation_that_kills_every_process_is_given_up(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal();
		$this->leave_suspension( $contract_id, $order, 3 );
		$this->capture_log();

		$this->retry_pending_operation( $contract_id );

		$this->assertSame(
			[ sprintf( 'The subscription is suspended, but its unpaid renewal could not be fully cancelled. Cancel renewal order #%d if it is still unpaid.', $order->get_id() ) ],
			$this->get_warnings( $contract_id )
		);
		$this->assertSame( $order->get_id(), $this->get_history( $contract_id, History::TYPE_ACTION_NEEDED )[0]->get_payload()['order_id'] );
		$this->assertSame( [], $this->get_history( $contract_id, History::TYPE_SUSPENDED ), 'Its steps do not run again.' );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertTrue( $this->has_logged( 'gave up the suspend operation' ) );
	}

	public function test_the_third_storage_failure_gives_up_and_warns_the_merchant(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal();
		$this->interrupt_suspension( $contract_id, self::cycle_update() );
		$this->clear_retries( $contract_id );
		$this->fail_every_query( self::cycle_update() );

		$this->retry_pending_operation( $contract_id );
		$this->assertSame( 2, $this->get_attempts( $contract_id ) );
		$this->assertSame( [], $this->get_warnings( $contract_id ) );
		$this->assertCount( 1, $this->get_retries( $contract_id ) );

		$this->retry_pending_operation( $contract_id );

		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertCount( 1, $this->get_warnings( $contract_id ) );
		$this->assertStringContainsString( sprintf( '#%d', $order->get_id() ), $this->get_warnings( $contract_id )[0] );
		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );

		$lock = PendingOperations::acquire( $contract_id, 'test' );
		$this->assertNotNull( $lock, 'The next operation runs.' );
		HeldLocks::release( $lock );
	}

	public function test_a_warning_that_cannot_be_written_does_not_keep_the_record(): void {
		[ $contract_id ] = $this->seed_unpaid_renewal();
		$this->interrupt_suspension( $contract_id );
		$this->fail_every_query( self::history_insert() );
		$this->capture_log();

		$this->retry_pending_operation( $contract_id );
		$this->retry_pending_operation( $contract_id );

		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertSame( [], $this->get_warnings( $contract_id ) );
		$this->assertTrue( $this->has_logged( 'gave up the suspend operation' ) );
		$this->assertTrue( $this->has_logged( 'the action-needed entry' ) );
	}

	public function test_a_given_up_operation_whose_record_stays_warns_the_merchant_once(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal();
		$this->leave_suspension( $contract_id, $order, 3 );
		$this->fail_next_query( self::contract_meta_delete() );

		$this->retry_pending_operation( $contract_id );
		$this->assertTrue( PendingOperations::has_pending( $contract_id ) );
		$this->assertCount( 1, $this->get_warnings( $contract_id ) );

		$this->retry_pending_operation( $contract_id );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertCount( 1, $this->get_warnings( $contract_id ) );
	}

	public function test_an_error_a_retry_cannot_fix_is_given_up_at_once(): void {
		[ $contract_id ] = $this->seed_unpaid_renewal();
		$break           = static function ( $query ) use ( &$break ) {
			if ( is_string( $query ) && 1 === preg_match( self::cycle_update(), $query ) ) {
				remove_filter( 'query', $break );
				throw new InvalidArgumentException( 'Not a storage failure.' );
			}
			return $query;
		};
		add_filter( 'query', $break );

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertCount( 1, $this->get_warnings( $contract_id ) );
	}

	/**
	 * Records Lite cannot act on.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function unusable_records(): array {
		$valid = PendingOperation::create( Suspension::OPERATION, History::get_actor( null ), null, null, null )->to_payload();

		return [
			'not a record'         => [ 'broken' ],
			'another version'      => [ array_merge( $valid, [ 'schema_version' => 2 ] ) ],
			'an unknown operation' => [ array_merge( $valid, [ 'operation' => 'resume' ] ) ],
		];
	}

	/**
	 * @dataProvider unusable_records
	 *
	 * @param mixed $record Stored value.
	 */
	public function test_an_unusable_record_is_removed_with_a_warning( $record ): void {
		$contract_id = $this->seed_contract();
		$this->store_record( $contract_id, $record );

		$this->retry_pending_operation( $contract_id );

		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertSame( [ 'A change to this subscription was interrupted and could not be completed. Check the subscription and its latest renewal order.' ], $this->get_warnings( $contract_id ) );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_an_attempt_that_cannot_be_counted_runs_nothing_and_schedules_no_retry(): void {
		[ $contract_id ] = $this->seed_unpaid_renewal();
		$this->interrupt_suspension( $contract_id );
		$this->clear_retries( $contract_id );
		$this->fail_next_query( self::contract_meta_update() );

		$this->retry_pending_operation( $contract_id );

		$this->assertSame( 1, $this->get_attempts( $contract_id ) );
		$this->assertSame( [], $this->get_history( $contract_id, History::TYPE_SUSPENDED ) );
		$this->assertSame( [], $this->get_retries( $contract_id ) );
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_record_that_cannot_be_removed_is_logged_and_refuses_the_next_operation(): void {
		$contract_id = $this->seed_contract();
		$this->leave_unstarted_suspension( $contract_id );
		$this->fail_next_query( self::contract_meta_delete() );
		$this->capture_log();

		$this->assertNull( PendingOperations::acquire( $contract_id, 'test' ) );

		$this->assertTrue( PendingOperations::has_pending( $contract_id ) );
		$this->assertTrue( $this->has_logged( 'could not be removed' ) );
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_lock_lost_during_the_steps_keeps_the_record_for_a_retry(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_renewal();
		$this->leave_suspension( $contract_id, $order, 1 );
		$lost = $this->hold_lock( $contract_id, Suspension::OPERATION );
		$lost->release();
		$this->hold_lock( $contract_id, 'renewal' );
		$operation = PendingOperation::from_payload( Contracts::get_meta( $contract_id, '_wcsl_pending_operation', true ) );

		$this->assertFalse( PendingOperations::run( $operation, $lost ) );

		$this->assertTrue( PendingOperations::has_pending( $contract_id ) );
		$this->assertSame( CycleStatus::PENDING, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertCount( 1, $this->get_retries( $contract_id ) );
	}

	public function test_starting_an_operation_schedules_its_retry_for_after_the_lock_expires(): void {
		$contract_id = $this->seed_contract();

		$this->leave_unstarted_suspension( $contract_id );

		$actions = array_values( $this->get_retries( $contract_id ) );
		$this->assertCount( 1, $actions );
		$this->assertEqualsWithDelta( time() + ContractLock::TTL_SECONDS + 60, $actions[0]->get_schedule()->get_date()->getTimestamp(), 10 );
	}

	public function test_a_retry_that_cannot_be_scheduled_does_not_stop_the_operation(): void {
		$contract_id = $this->seed_contract();
		add_filter( 'pre_as_schedule_single_action', '__return_zero' ); // Action Scheduler cannot store it.
		$this->capture_log();

		( new Suspension() )->suspend( $contract_id );

		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
		$this->assertTrue( $this->has_logged( 'could not be scheduled' ) );
	}

	public function test_a_retry_waits_for_another_operations_lock(): void {
		[ $contract_id ] = $this->seed_unpaid_renewal();
		$this->interrupt_suspension( $contract_id );
		$this->clear_retries( $contract_id );
		$this->hold_lock( $contract_id, 'renewal' );

		$this->retry_pending_operation( $contract_id );

		$this->assertSame( 1, $this->get_attempts( $contract_id ) );
		$actions = array_values( $this->get_retries( $contract_id ) );
		$this->assertCount( 1, $actions );
		$this->assertEqualsWithDelta( time() + 60, $actions[0]->get_schedule()->get_date()->getTimestamp(), 10 );
	}

	public function test_a_retry_with_nothing_pending_does_nothing(): void {
		$contract_id = $this->seed_contract();
		$this->hold_lock( $contract_id, 'renewal' );

		$this->retry_pending_operation( $contract_id );
		$this->retry_pending_operation( 4242424 );
		do_action( 'woocommerce_subscriptions_lite_finish_operation', 'not an id' );

		$this->assertSame( [], $this->get_retries( $contract_id ) );
		$this->assertSame( [], $this->get_history( $contract_id ) );
	}

	public function test_a_contract_holds_one_record(): void {
		$contract_id = $this->seed_contract();
		$this->leave_unstarted_suspension( $contract_id );

		$this->expectException( RuntimeException::class );

		$this->leave_unstarted_suspension( $contract_id );
	}
}
