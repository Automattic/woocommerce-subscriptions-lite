<?php
/**
 * Integration tests for immediate and scheduled cancellation.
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
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cancellation;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\LifecycleNotAllowedException;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperations;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Error;
use RuntimeException;
use WC_Order;
use WP_Error;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cancellation
 */
final class CancellationTest extends LiteIntegrationTestCase {

	/**
	 * Capture the views `$action` receives from now on.
	 *
	 * @param string $action Action name.
	 * @return \ArrayObject<int, ContractView> The views the action receives.
	 */
	private function capture_action( string $action ): \ArrayObject {
		$received = new \ArrayObject();
		add_action(
			$action,
			static function ( ContractView $contract ) use ( $received ): void {
				$received[] = $contract;
			}
		);

		return $received;
	}

	/**
	 * Seed a subscription owned by the signed-in customer.
	 *
	 * @param array<string, mixed> $args Contract fields.
	 */
	private function seed_customer_contract( array $args = [] ): int {
		$customer_id = $this->create_customer();
		wp_set_current_user( $customer_id );

		return $this->seed_contract( [ 'customer_id' => $customer_id ] + $args );
	}

	public function test_cancel_for_customer_winds_down_and_stamps_the_end_date(): void {
		$contract_id = $this->seed_customer_contract();

		$wound_down = ( new Cancellation() )->cancel_for_customer( $contract_id );

		$this->assertInstanceOf( ContractView::class, $wound_down );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $wound_down->get_status() );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $stored->get_status() );
		// The next-due moment becomes the "cancels on" date and is disarmed.
		$this->assertSame( '2099-01-01 00:00:00', $stored->get_end_gmt() );
		$this->assertNull( $stored->get_next_payment_gmt() );
	}

	public function test_cancel_for_customer_preserves_an_existing_end_date(): void {
		$contract_id = $this->seed_customer_contract( [ 'end_gmt' => '2026-09-09 00:00:00' ] );

		( new Cancellation() )->cancel_for_customer( $contract_id );

		$stored = $this->get_contract( $contract_id );
		$this->assertSame( '2026-09-09 00:00:00', $stored->get_end_gmt() );
		$this->assertNull( $stored->get_next_payment_gmt() );
	}

	/**
	 * @testWith ["suspended"]
	 *           ["past-due"]
	 *
	 * @param string $status Stopped contract status.
	 */
	public function test_customer_cancellation_of_a_stopped_contract_is_immediate_even_without_an_order( string $status ): void {
		$contract_id = $this->seed_customer_contract( [ 'status' => $status ] );

		$cancelled = ( new Cancellation() )->cancel_for_customer( $contract_id );

		$this->assertSame( ContractStatus::CANCELLED, $cancelled->get_status() );
		$this->assertNull( $cancelled->get_end_gmt() );
		$this->assertNull( $cancelled->get_next_payment_gmt() );
		$this->assertSame( [ History::TYPE_CANCELLED ], $this->get_history_types( $contract_id ) );
	}

	public function test_cancel_for_customer_fires_the_pending_cancellation_action(): void {
		$contract_id = $this->seed_customer_contract();
		$received    = $this->capture_action( 'woocommerce_subscriptions_lite_contract_pending_cancellation' );

		( new Cancellation() )->cancel_for_customer( $contract_id );

		$this->assertCount( 1, $received );
		$this->assertSame( $contract_id, $received[0]->get_id() );
		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $received[0]->get_status() );
	}

	/**
	 * @dataProvider provide_customer_rejected_statuses
	 *
	 * @param string $status Stored status customer cancellation must reject.
	 */
	public function test_cancel_for_customer_rejects_other_statuses( string $status ): void {
		$contract_id = $this->seed_customer_contract( [ 'status' => $status ] );
		$received    = $this->capture_action( 'woocommerce_subscriptions_lite_contract_pending_cancellation' );

		try {
			( new Cancellation() )->cancel_for_customer( $contract_id );
			$this->fail( 'Expected LifecycleNotAllowedException.' );
		} catch ( LifecycleNotAllowedException $e ) {
			$stored = $this->get_contract( $contract_id );
			$this->assertSame( $status, $stored->get_status() );
			$this->assertSame( '2099-01-01 00:00:00', $stored->get_next_payment_gmt(), 'Nothing was written.' );
			$this->assertCount( 0, $received, 'The action does not fire.' );
		}
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * Statuses customer cancellation rejects.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_customer_rejected_statuses(): array {
		return [
			'pending cancellation' => [ ContractStatus::PENDING_CANCELLATION ],
			'cancelled'            => [ ContractStatus::CANCELLED ],
			'expired'              => [ ContractStatus::EXPIRED ],
		];
	}

	public function test_cancel_clears_the_next_payment(): void {
		$contract_id = $this->seed_contract();

		$cancelled = ( new Cancellation() )->cancel( $contract_id );

		$this->assertInstanceOf( ContractView::class, $cancelled );
		$this->assertSame( ContractStatus::CANCELLED, $cancelled->get_status() );
		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::CANCELLED, $stored->get_status() );
		$this->assertNull( $stored->get_next_payment_gmt() );
	}

	public function test_admin_can_still_end_a_winding_down_subscription_immediately(): void {
		$contract_id = $this->seed_contract( [ 'status' => ContractStatus::PENDING_CANCELLATION ] );

		$cancelled = ( new Cancellation() )->cancel( $contract_id );

		$this->assertSame( ContractStatus::CANCELLED, $cancelled->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_customer_cancellation_requires_permission_on_the_locked_contract(): void {
		$contract_id = $this->seed_contract( [ 'customer_id' => $this->create_customer() ] );
		wp_set_current_user( $this->create_customer() );
		try {
			$result = ( new Cancellation() )->cancel_for_customer( $contract_id );
		} finally {
			wp_set_current_user( 0 );
		}

		$this->assertNull( $result );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * @dataProvider provide_cancellable_statuses
	 *
	 * @param string $status Stored status cancel accepts.
	 */
	public function test_cancel_accepts_a_live_contract( string $status ): void {
		$contract_id = $this->seed_contract( [ 'status' => $status ] );
		$received    = $this->capture_action( 'woocommerce_subscriptions_lite_contract_cancelled' );

		( new Cancellation() )->cancel( $contract_id );

		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::CANCELLED, $stored->get_status() );
		$this->assertNull( $stored->get_next_payment_gmt() );
		$this->assertCount( 1, $received );
		$this->assertSame( ContractStatus::CANCELLED, $received[0]->get_status() );
	}

	/**
	 * Statuses cancel accepts (besides the idempotent cancelled).
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_cancellable_statuses(): array {
		return [
			'draft'                => [ ContractStatus::DRAFT ],
			'active'               => [ ContractStatus::ACTIVE ],
			'suspended'            => [ ContractStatus::SUSPENDED ],
			'past due'             => [ ContractStatus::PAST_DUE ],
			'pending cancellation' => [ ContractStatus::PENDING_CANCELLATION ],
		];
	}

	public function test_cancel_on_a_cancelled_contract_is_a_no_op_that_refires_the_action(): void {
		$contract_id = $this->seed_contract( [ 'status' => ContractStatus::CANCELLED ] );
		$received    = $this->capture_action( 'woocommerce_subscriptions_lite_contract_cancelled' );

		$cancelled = ( new Cancellation() )->cancel( $contract_id );

		$this->assertInstanceOf( ContractView::class, $cancelled );
		$this->assertCount( 1, $received );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_cancel_rejects_an_expired_contract(): void {
		$contract_id = $this->seed_contract( [ 'status' => ContractStatus::EXPIRED ] );
		$received    = $this->capture_action( 'woocommerce_subscriptions_lite_contract_cancelled' );

		try {
			( new Cancellation() )->cancel( $contract_id );
			$this->fail( 'Expected LifecycleNotAllowedException for an expired contract.' );
		} catch ( LifecycleNotAllowedException $e ) {
			$this->assertSame( ContractStatus::EXPIRED, $this->get_contract( $contract_id )->get_status() );
			$this->assertCount( 0, $received, 'The cancelled action does not fire.' );
		}
		$this->assert_lock_released( $contract_id );
	}

	public function test_an_unregistered_stored_status_is_hidden_from_customers(): void {
		$contract_id = $this->seed_customer_contract();
		$this->store_raw_status( $contract_id, 'legacy-paused' );

		$this->assertNull( ( new Cancellation() )->cancel_for_customer( $contract_id ) );
		$this->assertSame( 'legacy-paused', $this->get_contract( $contract_id )->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_an_unregistered_stored_status_is_rejected(): void {
		$contract_id = $this->seed_contract();
		$this->store_raw_status( $contract_id, 'legacy-paused' );

		try {
			( new Cancellation() )->cancel( $contract_id );
			$this->fail( 'Expected LifecycleNotAllowedException for an unregistered stored status.' );
		} catch ( LifecycleNotAllowedException $e ) {
			$stored = $this->get_contract( $contract_id );
			$this->assertSame( 'legacy-paused', $stored->get_status() );
			$this->assertSame( '2099-01-01 00:00:00', $stored->get_next_payment_gmt(), 'Nothing was written.' );
		}
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * Both cancellation modes: method, action, resulting status.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function provide_cancel_modes(): array {
		return [
			'cancel'                => [ 'cancel', 'woocommerce_subscriptions_lite_contract_cancelled', ContractStatus::CANCELLED ],
			'customer cancellation' => [ 'cancel_for_customer', 'woocommerce_subscriptions_lite_contract_pending_cancellation', ContractStatus::PENDING_CANCELLATION ],
		];
	}

	/**
	 * @dataProvider provide_cancel_modes
	 *
	 * @param string $method Cancellation method under test.
	 */
	public function test_a_missing_contract_returns_null( string $method ): void {
		$this->assertNull( ( new Cancellation() )->$method( 4242424 ) );
	}

	/**
	 * A pending cycle with no order has nothing to pay: cancel leaves it as is.
	 */
	public function test_cancel_leaves_a_pending_cycle_without_an_order_untouched(): void {
		$contract_id = $this->seed_contract();
		$this->add_cycle_with_lock(
			$contract_id,
			[
				'starts_at_gmt' => '2026-01-01 00:00:00',
				'ends_at_gmt'   => '2026-02-01 00:00:00',
				'currency'      => 'USD',
			]
		);

		( new Cancellation() )->cancel( $contract_id );

		$cycles = Contracts::get_cycles( $contract_id );
		$this->assertCount( 1, $cycles );
		$this->assertSame( CycleStatus::PENDING, $cycles[0]->get_status() );
	}

	public function test_cancel_leaves_a_contract_of_another_extension_untouched(): void {
		$contract_id = $this->seed_contract( [ 'extension_slug' => 'another-extension' ] );

		$this->assertNull( ( new Cancellation() )->cancel( $contract_id ) );
		$this->assertNull( ( new Cancellation() )->cancel_for_customer( $contract_id ) );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_can_cancel_allows_non_terminal_statuses_only(): void {
		$this->assertTrue( Cancellation::can_cancel( ContractStatus::ACTIVE ) );
		$this->assertTrue( Cancellation::can_cancel( ContractStatus::SUSPENDED ) );
		$this->assertTrue( Cancellation::can_cancel( ContractStatus::PAST_DUE ) );
		$this->assertTrue( Cancellation::can_cancel( ContractStatus::PENDING_CANCELLATION ) );
		$this->assertTrue( Cancellation::can_cancel( ContractStatus::DRAFT ), 'A stuck draft can be cancelled.' );
		$this->assertFalse( Cancellation::can_cancel( ContractStatus::CANCELLED ) );
		$this->assertFalse( Cancellation::can_cancel( ContractStatus::EXPIRED ) );
	}

	/**
	 * @dataProvider provide_cancel_modes
	 *
	 * @param string $method Cancellation method under test.
	 * @param string $action Action the method fires.
	 */
	public function test_cancel_while_another_operation_holds_the_lock_returns_the_conflict_and_writes_nothing( string $method, string $action ): void {
		$contract_id = $this->seed_contract( [ 'status' => ContractStatus::PAST_DUE ] );
		$received    = $this->capture_action( $action );
		$this->hold_lock( $contract_id, 'renewal' );

		$conflict = ( new Cancellation() )->$method( $contract_id );

		$this->assert_lock_conflict( $conflict, $contract_id, 'renewal' );

		$stored = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PAST_DUE, $stored->get_status() );
		$this->assertNull( $stored->get_end_gmt() );
		$this->assertSame( '2099-01-01 00:00:00', $stored->get_next_payment_gmt() );
		$this->assertCount( 0, $received );
	}

	/**
	 * @dataProvider provide_cancel_modes
	 *
	 * @param string $method Cancellation method under test.
	 * @param string $action Action the method fires.
	 * @param string $status Status the method writes.
	 */
	public function test_cancel_leaves_the_contract_unlocked( string $method, string $action, string $status ): void {
		$contract_id = $this->seed_customer_contract();

		$cancelled = ( new Cancellation() )->$method( $contract_id );

		$this->assertInstanceOf( ContractView::class, $cancelled );
		$this->assertSame( $status, $cancelled->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * A contract with a renewal order in `$order_status`, billing a `$cycle_status` cycle.
	 *
	 * @param string $status       Contract status.
	 * @param string $order_status Renewal order status.
	 * @param string $cycle_status Cycle status.
	 * @return array{0: int, 1: WC_Order} Contract id, renewal order.
	 */
	private function seed_renewal( string $status, string $order_status, string $cycle_status ): array {
		$contract_id = $this->seed_customer_contract(
			[
				'status'           => $status,
				'next_payment_gmt' => ContractStatus::ACTIVE === $status ? '2099-01-01 00:00:00' : null,
			]
		);
		$order       = $this->create_renewal_order(
			$contract_id,
			get_current_user_id(),
			[
				'status'       => $order_status,
				'cycle_status' => $cycle_status,
			]
		);

		return [ $contract_id, $order ];
	}

	/**
	 * Assert the contract, its newest cycle and the renewal order are cancelled and the order
	 * cannot be paid.
	 *
	 * @param int $contract_id Contract id.
	 * @param int $order_id    Renewal order id.
	 */
	private function assert_cancelled_with_order( int $contract_id, int $order_id ): void {
		$order = wc_get_order( $order_id );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( CycleStatus::CANCELLED, Cycles::get_latest( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::CANCELLED, $order->get_status() );
		$this->assertFalse( $order->needs_payment() );
		$this->assert_lock_released( $contract_id );
	}

	/**
	 * Renewal orders the customer can still pay: cancel method, contract, order and cycle status.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public function provide_payable_renewals(): array {
		return [
			'cancel, pending order'         => [ 'cancel', ContractStatus::PAST_DUE, OrderStatus::PENDING, CycleStatus::PENDING ],
			'cancel, failed order'          => [ 'cancel', ContractStatus::PAST_DUE, OrderStatus::FAILED, CycleStatus::FAILED ],
			'cancel, interrupted renewal'   => [ 'cancel', ContractStatus::ACTIVE, OrderStatus::PENDING, CycleStatus::PENDING ],
			'cancel, winding down'          => [ 'cancel', ContractStatus::PENDING_CANCELLATION, OrderStatus::FAILED, CycleStatus::FAILED ],
			'customer, pending order'       => [ 'cancel_for_customer', ContractStatus::PAST_DUE, OrderStatus::PENDING, CycleStatus::PENDING ],
			'customer, failed order'        => [ 'cancel_for_customer', ContractStatus::PAST_DUE, OrderStatus::FAILED, CycleStatus::FAILED ],
			'customer, interrupted renewal' => [ 'cancel_for_customer', ContractStatus::ACTIVE, OrderStatus::PENDING, CycleStatus::PENDING ],
		];
	}

	/**
	 * @dataProvider provide_payable_renewals
	 *
	 * @param string $method       Cancellation method under test.
	 * @param string $status       Contract status.
	 * @param string $order_status Renewal order status.
	 * @param string $cycle_status Cycle status.
	 */
	public function test_a_payable_renewal_order_is_cancelled_with_the_contract( string $method, string $status, string $order_status, string $cycle_status ): void {
		[ $contract_id, $order ] = $this->seed_renewal( $status, $order_status, $cycle_status );
		$history_before          = $this->get_history_types( $contract_id );
		$cancelled               = $this->capture_action( 'woocommerce_subscriptions_lite_contract_cancelled' );
		$wound_down              = $this->capture_action( 'woocommerce_subscriptions_lite_contract_pending_cancellation' );

		$result = ( new Cancellation() )->$method( $contract_id );

		$this->assertInstanceOf( ContractView::class, $result );
		$this->assertSame( ContractStatus::CANCELLED, $result->get_status() );
		$this->assert_cancelled_with_order( $contract_id, $order->get_id() );
		$this->assertCount( 1, $cancelled );
		$this->assertCount( 0, $wound_down );
		$this->assertSame( array_merge( $history_before, [ History::TYPE_CANCELLED ] ), $this->get_history_types( $contract_id ), 'No past due or failure is recorded.' );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), sprintf( 'Order cancelled because subscription #%d was cancelled.', $contract_id ) ) );
	}

	public function test_cancel_leaves_an_order_awaiting_confirmation_to_resolve_as_paid(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::ACTIVE, OrderStatus::ON_HOLD, CycleStatus::PROCESSING );

		( new Cancellation() )->cancel( $contract_id );

		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::PROCESSING, Cycles::get_latest( $contract_id )->get_status() );

		wc_get_order( $order->get_id() )->payment_complete();

		$contract = $this->get_contract( $contract_id );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertSame( CycleStatus::BILLED, Cycles::get_latest( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::CANCELLED, $contract->get_status() );
		$this->assertNull( $contract->get_next_payment_gmt() );
	}

	public function test_an_order_refused_after_the_cancel_is_cancelled_then(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::ACTIVE, OrderStatus::ON_HOLD, CycleStatus::PROCESSING );
		( new Cancellation() )->cancel( $contract_id );

		wc_get_order( $order->get_id() )->update_status( OrderStatus::FAILED );

		$this->assert_cancelled_with_order( $contract_id, $order->get_id() );
		$types = $this->get_history_types( $contract_id );
		$this->assertContains( History::TYPE_RENEWAL_FAILED, $types );
		$this->assertNotContains( History::TYPE_PAST_DUE, $types );
	}

	public function test_cancel_for_customer_leaves_an_order_awaiting_confirmation(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::ACTIVE, OrderStatus::ON_HOLD, CycleStatus::PROCESSING );

		( new Cancellation() )->cancel_for_customer( $contract_id );

		$this->assertSame( ContractStatus::PENDING_CANCELLATION, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::PROCESSING, Cycles::get_latest( $contract_id )->get_status() );
	}

	/**
	 * @testWith ["active"]
	 *           ["past-due"]
	 *
	 * @param string $status Subscription status when the merchant cancels.
	 */
	public function test_merchant_can_cancel_without_reversing_a_paid_renewal( string $status ): void {
		[ $contract_id, $order ] = $this->seed_renewal( $status, OrderStatus::COMPLETED, CycleStatus::BILLED );

		( new Cancellation() )->cancel( $contract_id );

		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::BILLED, Cycles::get_latest( $contract_id )->get_status() );
	}

	public function test_a_billed_renewal_set_to_failed_after_the_cancel_is_left_alone(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::CANCELLED, OrderStatus::COMPLETED, CycleStatus::BILLED );

		wc_get_order( $order->get_id() )->update_status( OrderStatus::FAILED );

		$this->assertSame( OrderStatus::FAILED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::BILLED, Cycles::get_latest( $contract_id )->get_status() );
	}

	public function test_a_payment_arriving_for_the_cancelled_order_is_flagged_for_a_refund(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::PAST_DUE, OrderStatus::PENDING, CycleStatus::PENDING );
		( new Cancellation() )->cancel( $contract_id );

		wc_get_order( $order->get_id() )->payment_complete();

		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'Refund this payment' ) );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( CycleStatus::CANCELLED, Cycles::get_latest( $contract_id )->get_status() );
	}

	public function test_a_repeated_cancel_cancels_an_order_left_payable(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::CANCELLED, OrderStatus::PENDING, CycleStatus::CANCELLED );

		( new Cancellation() )->cancel( $contract_id );

		$this->assert_cancelled_with_order( $contract_id, $order->get_id() );
	}

	public function test_an_order_that_cannot_be_cancelled_is_logged_and_the_contract_is_cancelled(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::PAST_DUE, OrderStatus::PENDING, CycleStatus::PENDING );
		$this->capture_log();
		add_action(
			'woocommerce_before_order_object_save',
			static function (): void {
				throw new RuntimeException( 'Order storage is down.' );
			}
		);

		( new Cancellation() )->cancel( $contract_id );

		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertTrue( $this->has_logged( sprintf( 'Renewal order %d of contract %d could not be cancelled', $order->get_id(), $contract_id ) ) );
	}

	public function test_an_error_in_an_order_callback_is_logged_and_the_contract_is_cancelled(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::PAST_DUE, OrderStatus::FAILED, CycleStatus::FAILED );
		$this->capture_log();
		add_action(
			'woocommerce_order_status_cancelled',
			static function (): void {
				throw new Error( 'Broken callback.' );
			}
		);

		( new Cancellation() )->cancel( $contract_id );

		$this->assert_cancelled_with_order( $contract_id, $order->get_id() );
		$this->assertTrue( $this->has_logged( sprintf( 'Cancelling renewal order %d of contract %d was cut short: Broken callback.', $order->get_id(), $contract_id ) ) );
	}

	public function test_cancel_finishes_an_interrupted_suspension_first(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::ACTIVE, OrderStatus::PENDING, CycleStatus::PENDING );
		$this->interrupt_suspension( $contract_id );

		( new Cancellation() )->cancel( $contract_id );

		$this->assert_cancelled_with_order( $contract_id, $order->get_id() );
		$this->assertSame( [ History::TYPE_SUSPENDED, History::TYPE_CANCELLED ], array_slice( $this->get_history_types( $contract_id ), -2 ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), sprintf( 'Order cancelled because subscription #%d was suspended.', $contract_id ) ) );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
	}

	public function test_cancel_drops_a_suspension_that_never_started(): void {
		[ $contract_id ] = $this->seed_renewal( ContractStatus::ACTIVE, OrderStatus::PENDING, CycleStatus::PENDING );
		$this->leave_unstarted_suspension( $contract_id );

		( new Cancellation() )->cancel( $contract_id );

		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $contract_id )->get_status() );
		$this->assertNotContains( History::TYPE_SUSPENDED, $this->get_history_types( $contract_id ) );
		$this->assertFalse( PendingOperations::has_pending( $contract_id ) );
	}

	public function test_cancel_is_refused_while_an_interrupted_suspension_cannot_be_finished(): void {
		[ $contract_id, $order ] = $this->seed_renewal( ContractStatus::ACTIVE, OrderStatus::PENDING, CycleStatus::PENDING );
		$this->interrupt_suspension( $contract_id );
		$this->fail_next_query( self::history_insert() );

		$result = ( new Cancellation() )->cancel( $contract_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_subscriptions_lite_contract_locked', $result->get_error_code() );
		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertNotContains( History::TYPE_CANCELLED, $this->get_history_types( $contract_id ) );
	}
}
