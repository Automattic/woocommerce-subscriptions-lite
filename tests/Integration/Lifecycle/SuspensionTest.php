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

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension
 */
final class SuspensionTest extends LiteIntegrationTestCase {

	public function test_suspend_stops_the_schedule_and_changes_nothing_else(): void {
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
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertNotNull( $billing_day );
		$this->assertSame( $billing_day, BillingDay::read( $contract_id ) );
		$this->assert_lock_released( $contract_id );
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
