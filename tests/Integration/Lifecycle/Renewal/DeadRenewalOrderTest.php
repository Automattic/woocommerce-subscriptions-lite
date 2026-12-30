<?php
/**
 * Integration tests for renewal orders that die unpaid: cancelled or trashed by the customer
 * or the merchant.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle\Renewal;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\EngineDataProvider;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\Settlement;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\Settlement
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor
 */
final class DeadRenewalOrderTest extends LiteIntegrationTestCase {

	/**
	 * The contract's newest cycle.
	 *
	 * @param int $contract_id Contract id.
	 */
	private function head( int $contract_id ): CycleView {
		$cycles = Contracts::get_cycles( $contract_id, 1 );
		$this->assertCount( 1, $cycles );

		return $cycles[0];
	}

	/**
	 * A `cod` contract whose renewal order is in `$order_status`, billing a `$cycle_status` cycle.
	 *
	 * @param string $status       Contract status.
	 * @param string $order_status Renewal order status.
	 * @param string $cycle_status Cycle status.
	 * @return array{0: int, 1: int, 2: WC_Order} Contract id, customer id, renewal order.
	 */
	private function seed( string $status, string $order_status, string $cycle_status ): array {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract(
			$customer_id,
			[
				'payment_method' => 'cod',
				'status'         => $status,
			]
		);
		$order       = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => $order_status,
				'cycle_status' => $cycle_status,
			]
		);

		return [ $contract_id, $customer_id, $order ];
	}

	public function test_a_cancelled_failed_renewal_order_keeps_the_contract_past_due_and_renew_now_replaces_it(): void {
		[ $contract_id, $customer_id, $order ] = $this->seed( ContractStatus::PAST_DUE, OrderStatus::FAILED, CycleStatus::FAILED );

		$order->update_status( 'cancelled' );

		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
		$detail = ( new EngineDataProvider() )->get_contract( $contract_id, $customer_id );
		$this->assertNotNull( $detail );
		$this->assertTrue( $detail['has_unpaid_renewal'], 'The renewal is still owed.' );
		$this->assertSame( '', $detail['unpaid_order_pay_url'], 'A cancelled order offers no pay link.' );

		$this->support_engine_charges( 'cod' );
		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 1, $this->charge_count() );
		$this->assertNotSame( $order->get_id(), $this->charged_order_ids[0], 'A new order is built.' );
		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertSame( $this->charged_order_ids[0], $head->get_order_id(), 'The new order is linked to the cycle.' );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	/**
	 * Cancel the contract's failed renewal order, then let Renew now replace it with a charge
	 * that ends `$outcome`.
	 *
	 * @param string $outcome Stub charge outcome for the replacement.
	 * @return array{0: int, 1: WC_Order, 2: int} Contract id, replaced order, replacement order id.
	 */
	private function replace_a_cancelled_renewal( string $outcome ): array {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::PAST_DUE, OrderStatus::FAILED, CycleStatus::FAILED );
		$order->update_status( 'cancelled' );
		$this->support_engine_charges( 'cod', $outcome );
		$this->renew_now_as_admin( $contract_id );
		$replacement_id = (int) $this->head( $contract_id )->get_order_id();
		$this->assertNotSame( $order->get_id(), $replacement_id );

		return [ $contract_id, $order, $replacement_id ];
	}

	/**
	 * The dead order is marked before the new order is linked. When that link is lost, the cycle
	 * still has the dead order, so a late payment of it settles the renewal.
	 */
	public function test_a_dead_order_whose_replacement_lost_the_link_still_bills_its_cycle(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::PAST_DUE, OrderStatus::FAILED, CycleStatus::FAILED );
		$order->update_status( OrderStatus::CANCELLED );
		$this->support_engine_charges( 'cod' );
		$cycles = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		$lose   = static function ( string $query ) use ( $cycles ): string {
			return 1 === preg_match( "/^UPDATE `?{$cycles}`? SET .*order_id = /s", $query ) ? $query . ' AND 1 = 0' : $query;
		};
		add_filter( 'query', $lose );
		try {
			$this->renew_now_as_admin( $contract_id );
		} finally {
			remove_filter( 'query', $lose );
		}

		$dead = wc_get_order( $order->get_id() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( $order->get_id(), $this->head( $contract_id )->get_order_id() );
		$this->assertSame( (string) $this->head( $contract_id )->get_id(), $dead->get_meta( Settlement::REPLACED_CYCLE_META ) );

		$dead->payment_complete();

		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertSame( $order->get_id(), $head->get_order_id() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'Refund' ) );
	}

	/**
	 * @testWith ["failed"]
	 *           ["cancelled"]
	 *
	 * @param string $status Status of the unpaid replacement order.
	 */
	public function test_a_replaced_order_paid_late_is_flagged_and_marking_the_unpaid_replacement_paid_bills_the_renewal( string $status ): void {
		[ $contract_id, $order, $replacement_id ] = $this->replace_a_cancelled_renewal( 'failed' );
		wc_get_order( $replacement_id )->update_status( $status );
		$before = $this->head( $contract_id );
		$this->capture_log();

		wc_get_order( $order->get_id() )->payment_complete();
		wc_get_order( $order->get_id() )->update_status( OrderStatus::COMPLETED );

		$this->assertEquals( $before, $this->head( $contract_id ), 'The renewal is untouched.' );
		$this->assertSame( $status, wc_get_order( $replacement_id )->get_status(), 'The replacement is untouched.' );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
		$this->assert_flagged_once( $order, sprintf( 'Refund this payment, or keep it and mark order #%d as paid.', $replacement_id ) );
		$this->assert_lock_released( $contract_id );

		wc_get_order( $replacement_id )->update_status( OrderStatus::PROCESSING );
		wc_get_order( $replacement_id )->update_status( OrderStatus::COMPLETED );

		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertSame( $replacement_id, $head->get_order_id() );
		$this->assertCount( 2, Contracts::get_cycles( $contract_id ), 'Billed once.' );
		$this->assertCount( 1, $this->get_history( $contract_id, History::TYPE_RENEWAL_PAID ) );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	/**
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $force Whether the replacement is deleted permanently, or only trashed.
	 */
	public function test_a_replaced_order_paid_after_its_replacement_was_removed_is_flagged_for_a_refund( bool $force ): void {
		[ $contract_id, $order, $replacement_id ] = $this->replace_a_cancelled_renewal( 'failed' );
		wc_get_order( $replacement_id )->delete( $force );
		$before = $this->head( $contract_id );
		$this->capture_log();

		wc_get_order( $order->get_id() )->payment_complete();
		wc_get_order( $order->get_id() )->update_status( OrderStatus::COMPLETED );

		$this->assertEquals( $before, $this->head( $contract_id ) );
		$this->assert_flagged_once( $order, sprintf( 'order #%d replaced it, and that order no longer exists. Refund this payment.', $replacement_id ) );
	}

	/**
	 * The replacement is paid, but its own settlement was refused by another lock.
	 */
	public function test_a_replaced_order_paid_after_its_replacement_paid_but_before_that_settled_is_flagged(): void {
		[ $contract_id, $order, $replacement_id ] = $this->replace_a_cancelled_renewal( 'failed' );
		$lock                                     = $this->hold_lock( $contract_id );
		wc_get_order( $replacement_id )->payment_complete();
		$lock->release();
		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$this->capture_log();

		wc_get_order( $order->get_id() )->payment_complete();
		wc_get_order( $order->get_id() )->update_status( OrderStatus::COMPLETED );

		$this->assertSame( $replacement_id, $this->head( $contract_id )->get_order_id() );
		$this->assert_flagged_once( $order, 'Refund one of the two payments.' );
	}

	/**
	 * Assert the paid replaced order has one refund note, with `$text`, and one log entry.
	 *
	 * @param WC_Order $order The replaced order.
	 * @param string   $text  Text of the note.
	 */
	private function assert_flagged_once( WC_Order $order, string $text ): void {
		$notes = $this->get_order_notes_containing( $order->get_id(), 'This renewal order was paid' );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( $text, $notes[0] );
		$this->assertCount( 1, $this->logged_sources_of( sprintf( 'renewal order %d was paid after', $order->get_id() ) ) );
	}

	public function test_a_replaced_order_paid_after_its_replacement_paid_is_flagged_for_a_refund(): void {
		[ $contract_id, $order, $replacement_id ] = $this->replace_a_cancelled_renewal( 'paid' );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->capture_log();

		wc_get_order( $order->get_id() )->payment_complete();
		wc_get_order( $order->get_id() )->update_status( 'completed' );

		$this->assertSame( $replacement_id, $this->head( $contract_id )->get_order_id() );
		$this->assertTrue( $this->has_logged( 'a refund is needed' ) );
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertCount(
			1,
			array_filter(
				$notes,
				static function ( $note ) use ( $replacement_id ): bool {
					return false !== strpos( $note->content, '#' . $replacement_id );
				}
			),
			'One note names the replacement that paid, however often the order changes status.'
		);
	}

	public function test_customers_cannot_cancel_a_renewal_order_from_my_account(): void {
		[ , $customer_id, $order ] = $this->seed( ContractStatus::PAST_DUE, OrderStatus::FAILED, CycleStatus::FAILED );
		$plain                     = wc_create_order( [ 'customer_id' => $customer_id ] );
		$plain->set_total( '10' );
		$plain->save();

		$this->assertArrayNotHasKey( 'cancel', wc_get_account_orders_actions( $order ) );
		$this->assertArrayHasKey( 'pay', wc_get_account_orders_actions( $order ), 'The customer can still pay it.' );
		$this->assertArrayHasKey( 'cancel', wc_get_account_orders_actions( $plain ), 'Other orders keep the cancel action.' );
	}

	public function test_a_replaced_order_paid_while_the_replacement_charge_is_in_flight_is_flagged(): void {
		[ $contract_id, $order, $replacement_id ] = $this->replace_a_cancelled_renewal( 'on-hold' );
		$this->assertSame( CycleStatus::PROCESSING, $this->head( $contract_id )->get_status() );
		$this->capture_log();

		wc_get_order( $order->get_id() )->payment_complete();

		$this->assertSame( $replacement_id, $this->head( $contract_id )->get_order_id(), 'The in-flight replacement keeps the renewal.' );
		$this->assertSame( 'on-hold', wc_get_order( $replacement_id )->get_status(), 'It is not cancelled under its pending charge.' );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'one of the two payments' ) );
		$this->assertTrue( $this->has_logged( 'in flight' ) );

		wc_get_order( $replacement_id )->payment_complete();

		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertSame( $replacement_id, $head->get_order_id(), 'One payment settles the renewal.' );
		$this->assertCount( 0, $this->get_order_notes_containing( $replacement_id, 'one of the two payments' ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'one of the two payments' ), 'The other is flagged once.' );
	}

	public function test_a_trashed_manual_renewal_order_fails_its_cycle(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::PAST_DUE, 'pending', CycleStatus::PENDING );

		$order_id = $order->get_id();
		$order->delete();

		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::FAILED, $head->get_status() );
		$this->assertSame( Settlement::REASON_ORDER_CANCELLED, $head->get_reason() );
		$this->assertSame( $order_id, $head->get_order_id() );
		$this->assertSame( 'trash', wc_get_order( $order_id )->get_status(), 'The order was trashed, not deleted.' );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_permanently_deleted_unpaid_renewal_order_fails_its_cycle(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'on-hold', CycleStatus::PROCESSING );

		$order->delete( true );

		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::FAILED, $head->get_status() );
		$this->assertSame( Settlement::REASON_ORDER_CANCELLED, $head->get_reason() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_an_unpaid_renewal_order_trashed_from_the_legacy_posts_screen_fails_its_cycle(): void {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'The suite runs on the orders table; the legacy posts screen only exists with post storage.' );
		}
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'on-hold', CycleStatus::PROCESSING );

		wp_trash_post( $order->get_id() );

		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_deleted_paid_renewal_order_changes_nothing(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'completed', CycleStatus::BILLED );

		$order->delete( true );

		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_deleting_an_older_order_does_not_stop_the_current_schedule(): void {
		[ $contract_id, $customer_id, $order ] = $this->seed( ContractStatus::ACTIVE, OrderStatus::PENDING, CycleStatus::PENDING );
		$before                                = $this->get_contract( $contract_id );
		$this->create_renewal_order( $contract_id, $customer_id );

		$order->delete( true );

		$cycles = Contracts::get_cycles( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $cycles[0]->get_status() );
		$this->assertSame( CycleStatus::FAILED, $cycles[1]->get_status() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$this->assertSame( $before->get_next_payment_gmt(), $contract->get_next_payment_gmt() );
		$this->assertSame( $before->get_last_attempt_gmt(), $contract->get_last_attempt_gmt() );
		$this->assertSame( [], $this->get_history( $contract_id, History::TYPE_PAST_DUE ) );
	}

	public function test_removing_the_current_order_does_not_override_suspension(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::SUSPENDED, OrderStatus::PENDING, CycleStatus::PENDING );

		$order->delete( true );

		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( [], $this->get_history( $contract_id, History::TYPE_PAST_DUE ) );
	}

	public function test_a_cancelled_async_renewal_order_makes_an_active_contract_past_due(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'on-hold', CycleStatus::PROCESSING );

		$order->update_status( 'cancelled' );

		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PAST_DUE, $contract->get_status() );
		$this->assertNull( $contract->get_next_payment_gmt() );
	}

	public function test_a_cancelled_order_of_a_billed_cycle_changes_nothing(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'completed', CycleStatus::BILLED );

		$order->update_status( 'cancelled' );

		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_paying_a_restored_order_settles_the_failed_cycle(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::PAST_DUE, 'pending', CycleStatus::PENDING );
		$order->update_status( 'cancelled' );
		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );

		$order->update_status( 'pending' );
		$order->payment_complete();

		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_replaced_order_paid_after_its_renewal_is_gone_is_flagged_for_a_refund(): void {
		[ , $order ] = $this->replace_a_cancelled_renewal( 'failed' );
		$replaced    = wc_get_order( $order->get_id() );
		$replaced->update_meta_data( Settlement::REPLACED_CYCLE_META, '987654' );
		$replaced->save();

		$replaced->payment_complete();
		wc_get_order( $order->get_id() )->update_status( OrderStatus::COMPLETED );

		$notes = $this->get_order_notes_containing( $order->get_id(), 'Refund this payment' );
		$this->assertCount( 1, $notes, 'Flagged once.' );
		$this->assertStringContainsString( 'no longer exists', $notes[0] );
	}

	public function test_a_replaced_order_paid_after_its_renewal_was_cancelled_is_flagged_for_a_refund(): void {
		[ $contract_id, $order, $replacement_id ] = $this->replace_a_cancelled_renewal( 'failed' );
		$this->transition_cycle_with_lock(
			$contract_id,
			$this->head( $contract_id )->get_id(),
			[
				'from_status' => CycleStatus::FAILED,
				'to_status'   => CycleStatus::CANCELLED,
			]
		);

		wc_get_order( $order->get_id() )->payment_complete();

		$notes = $this->get_order_notes_containing( $order->get_id(), 'Refund this payment' );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'status: cancelled', $notes[0] );
		$this->assertSame( $replacement_id, $this->head( $contract_id )->get_order_id() );
	}

	/**
	 * A replaced order paid late whose renewal read fails must not read as "renewal gone" and be
	 * flagged for a refund: the failure is logged and retried, and the retry flags it with the right note.
	 */
	public function test_a_replaced_order_paid_late_whose_renewal_read_fails_is_not_flagged_for_a_refund(): void {
		[ $contract_id, $order, $replacement_id ] = $this->replace_a_cancelled_renewal( 'failed' );
		$this->capture_log();

		$this->fail_next_query( '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES ), '/' ) . ' WHERE contract_id/' );
		wc_get_order( $order->get_id() )->payment_complete();

		$this->assertTrue( $this->has_logged( sprintf( 'settling renewal order %d failed', $order->get_id() ) ) );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_refund_flagged' ) );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'Refund this payment' ) );
		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::FAILED, $head->get_status() );
		$this->assertSame( $replacement_id, $head->get_order_id() );
		$this->assert_lock_released( $contract_id );
		$this->assertCount( 1, $this->pending_retries( $order->get_id(), true ) );

		do_action( 'woocommerce_subscriptions_lite_settle_order', $order->get_id(), true );

		$this->assertEquals( $head, $this->head( $contract_id ), 'The renewal is untouched.' );
		$this->assert_flagged_once( $order, sprintf( 'mark order #%d as paid', $replacement_id ) );
	}

	/**
	 * Regex for the engine's cycle-by-order read (`Contracts::find_cycles_by_order()`).
	 */
	private static function cycle_lookup(): string {
		return '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES ), '/' ) . ' WHERE order_id/';
	}

	/**
	 * Pending settlement retries for the order with these arguments.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $paid     The retry's paid argument.
	 * @return array<int, \ActionScheduler_Action>
	 */
	private function pending_retries( int $order_id, bool $paid ): array {
		return $this->get_pending_actions(
			'woocommerce_subscriptions_lite_settle_order',
			[
				'order_id' => $order_id,
				'paid'     => $paid,
			]
		);
	}

	/**
	 * Remove the order with every cycle lookup failing until the removal returns: one removal
	 * signal fires, or two (the posts hook too) when order storage sync is on.
	 *
	 * @param WC_Order $order The order.
	 * @param bool     $force True to delete it permanently, false to trash it.
	 */
	private function remove_with_failing_lookups( WC_Order $order, bool $force ): void {
		global $wpdb;

		$pattern    = self::cycle_lookup();
		$break      = static function ( $query ) use ( $pattern ) {
			return is_string( $query ) && 1 === preg_match( $pattern, $query ) ? 'SELECT * FROM table_that_does_not_exist_for_tests' : $query;
		};
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			$order->delete( $force );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	public function test_a_trashed_renewal_order_whose_lookup_fails_fails_its_cycle_on_the_retry(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'pending', CycleStatus::PENDING );
		$order_id                  = $order->get_id();

		$this->remove_with_failing_lookups( $order, false );

		$this->assertCount( 1, $this->pending_retries( $order_id, false ) );
		$this->assertSame( CycleStatus::PENDING, $this->head( $contract_id )->get_status() );

		do_action( 'woocommerce_subscriptions_lite_settle_order', $order_id, false );

		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_deleted_renewal_order_whose_lookup_fails_fails_its_cycle_on_the_retry(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'on-hold', CycleStatus::PROCESSING );
		$order_id                  = $order->get_id();

		$this->remove_with_failing_lookups( $order, true );

		$this->assertCount( 1, $this->pending_retries( $order_id, false ) );
		$this->assertSame( CycleStatus::PROCESSING, $this->head( $contract_id )->get_status() );

		do_action( 'woocommerce_subscriptions_lite_settle_order', $order_id, false );

		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::FAILED, $head->get_status() );
		$this->assertSame( Settlement::REASON_ORDER_CANCELLED, $head->get_reason() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_deleted_renewal_order_whose_retry_fails_too_is_given_up_with_an_error(): void {
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'on-hold', CycleStatus::PROCESSING );
		$order_id                  = $order->get_id();
		$this->remove_with_failing_lookups( $order, true );
		foreach ( array_keys( $this->pending_retries( $order_id, false ) ) as $action_id ) {
			\ActionScheduler::store()->mark_complete( (int) $action_id );
		}
		$this->capture_log();

		$this->fail_next_query( self::cycle_lookup() );
		do_action( 'woocommerce_subscriptions_lite_settle_order', $order_id, false );

		$this->assertTrue( $this->has_logged( sprintf( 'gave up settling deleted renewal order %d', $order_id ) ) );
		$this->assertSame( [], $this->pending_retries( $order_id, false ), 'Nothing more is scheduled.' );
		$this->assertSame( CycleStatus::PROCESSING, $this->head( $contract_id )->get_status() );
	}

	public function test_an_unpaid_renewal_order_trashed_from_the_legacy_posts_screen_whose_lookup_fails_is_retried(): void {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'The suite runs on the orders table; the legacy posts screen only exists with post storage.' );
		}
		[ $contract_id, , $order ] = $this->seed( ContractStatus::ACTIVE, 'on-hold', CycleStatus::PROCESSING );

		$this->fail_next_query( self::cycle_lookup() );
		wp_trash_post( $order->get_id() );

		$this->assertCount( 1, $this->pending_retries( $order->get_id(), false ) );
		$this->assertSame( CycleStatus::PROCESSING, $this->head( $contract_id )->get_status() );

		do_action( 'woocommerce_subscriptions_lite_settle_order', $order->get_id(), false );

		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_a_removed_renewal_order_whose_retry_cannot_be_scheduled_is_logged_and_noted(): void {
		[ , , $order ] = $this->seed( ContractStatus::ACTIVE, 'on-hold', CycleStatus::PROCESSING );
		add_filter( 'pre_as_schedule_single_action', '__return_zero' ); // Action Scheduler cannot store it.
		$this->capture_log();

		$this->fail_next_query( self::cycle_lookup() );
		( new Settlement() )->handle_removed_order( $order->get_id() );

		$this->assertTrue( $this->has_logged( sprintf( 'settling removed renewal order %d failed', $order->get_id() ) ) );
		$this->assertTrue( $this->has_logged( sprintf( 'could not schedule the settlement retry of renewal order %d', $order->get_id() ) ) );
		$this->assertTrue( $this->has_logged( 'no retry is scheduled.' ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'no automatic retry could be scheduled' ) );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'table_that_does_not_exist' ), 'No database text in notes.' );
	}
}
