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
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension
 */
final class SuspensionTest extends LiteIntegrationTestCase {

	public function test_suspend_stops_the_schedule_and_leaves_paid_periods_alone(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order( $contract_id, $customer_id );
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
	}

	public function test_an_interrupted_suspension_can_be_repeated(): void {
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
		$this->fail_next_query( '/^UPDATE `' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . '`.*suspended/' );

		try {
			( new Suspension() )->suspend( $contract_id );
			$this->fail( 'Expected the contract write to fail.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status(), 'The merchant can suspend again.' );
			$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
		}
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

	public function test_only_active_can_be_suspended(): void {
		$this->assertTrue( Suspension::can_suspend( ContractStatus::ACTIVE ) );
		$this->assertFalse( Suspension::can_suspend( ContractStatus::SUSPENDED ) );
		$this->assertFalse( Suspension::can_suspend( ContractStatus::PAST_DUE ) );
		$this->assertFalse( Suspension::can_suspend( ContractStatus::PENDING_CANCELLATION ) );
		$this->assertFalse( Suspension::can_suspend( ContractStatus::DRAFT ) );
	}
}
