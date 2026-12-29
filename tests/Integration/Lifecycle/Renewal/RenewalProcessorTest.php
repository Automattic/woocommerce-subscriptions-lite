<?php
/**
 * Integration tests for RenewalProcessor, charging through the engine broker on `cod`.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle\Renewal;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Payments;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Admin\RowActionResult;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\PastDue;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\Settlement;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor
 */
final class RenewalProcessorTest extends LiteIntegrationTestCase {

	/**
	 * When the test contracts were paid: 33 days ago (midnight UTC), so they are due now on
	 * the wall clock that settlement from order status hooks reads (plus one month, clamped to
	 * a shorter month's end, lands 2 to 5 days ago in every month).
	 *
	 * @var string
	 */
	private $paid_at;

	/**
	 * The due moment of the test contracts (paid + one month).
	 *
	 * @var string
	 */
	private $due_at;

	/**
	 * The end of the period a renewal at the due moment bills (due + one month).
	 *
	 * @var string
	 */
	private $period_end;

	/**
	 * Due and period-end moments computed through the billing terms the contracts use, so they
	 * agree with contract creation and renewal on any day of the month.
	 */
	public function set_up(): void {
		parent::set_up();
		$paid  = new DateTimeImmutable( 'today -33 days', new DateTimeZone( 'UTC' ) );
		$terms = BillingTerms::from_plan( $this->make_plan( 'month', 1 ) );
		$this->assertInstanceOf( BillingTerms::class, $terms );
		$due    = $terms->get_first_renewal_from( $paid );
		$period = $terms->with_billing_day( $terms->get_billing_day_from( $paid ) )->get_period_to_bill( $due, $due );

		$this->paid_at    = $paid->format( 'Y-m-d H:i:s' );
		$this->due_at     = $due->format( 'Y-m-d H:i:s' );
		$this->period_end = $period[1]->get_moment()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A moment relative to the wall clock.
	 *
	 * @param string $modifier Relative modifier, e.g. `+1 hour`.
	 */
	private function from_now( string $modifier ): string {
		return ( new DateTimeImmutable( 'now ' . $modifier, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A UTC moment.
	 *
	 * @param string $datetime GMT datetime string.
	 */
	private function utc( string $datetime ): DateTimeImmutable {
		return new DateTimeImmutable( $datetime, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * An active monthly `cod` contract due at {@see self::$due_at}.
	 *
	 * @param array<string, mixed> $args Extra {@see self::create_contract()} args.
	 */
	private function make_contract( array $args = [] ): int {
		return $this->create_contract(
			$this->create_customer(),
			$args + [
				'payment_method' => 'cod',
				'date_paid'      => $this->paid_at,
			]
		);
	}

	/**
	 * Run a scheduled renewal at `$now`.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $now         GMT now; the wall clock when empty.
	 */
	private function renew( int $contract_id, string $now = '' ): ?WC_Order {
		$run_at = '' === $now ? $this->from_now( '' ) : $now;

		// As the due dispatcher runs it: under the contract lock, the contract read after acquiring.
		$lock = $this->hold_lock( $contract_id, 'engine_due_dispatch' );
		HeldLocks::register( $lock );
		try {
			return ( new RenewalProcessor() )->renew( $this->get_contract( $contract_id ), $this->utc( $this->due_at ), $this->utc( $run_at ), $lock );
		} finally {
			HeldLocks::release( $lock );
		}
	}

	/**
	 * Run a manual renewal with the contract and cycle currently displayed.
	 *
	 * @param int $contract_id Contract id.
	 * @return WC_Order|\WP_Error|null
	 */
	private function renew_now( int $contract_id ) {
		$head = $this->head( $contract_id );

		return ( new RenewalProcessor() )->renew_now( $contract_id, $this->get_contract( $contract_id )->get_status(), $head->get_id(), $head->get_status(), RenewalProcessor::get_next_manual_attempt( $contract_id ) );
	}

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
	 * Lite renewal order ids.
	 *
	 * @return array<int, int>
	 */
	private function renewal_order_ids(): array {
		return array_map(
			'intval',
			wc_get_orders(
				[
					'created_via' => RenewalOrderBuilder::CREATED_VIA,
					'status'      => 'any',
					'return'      => 'ids',
					'limit'       => -1,
				]
			)
		);
	}

	public function test_a_due_contract_is_renewed_charged_and_armed_for_the_next_period(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 1, $this->charge_count() );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
		$cycle = $this->head( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $cycle->get_status() );
		$this->assertSame( 2, $cycle->get_count() );
		$this->assertSame( $order->get_id(), $cycle->get_order_id() );
		$this->assertSame( $this->due_at, $cycle->get_starts_at_gmt() );
		$this->assertSame( $this->period_end, $cycle->get_ends_at_gmt() );
		$this->assertSame( $this->period_end, $this->get_contract( $contract_id )->get_next_payment_gmt() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( [ History::TYPE_CREATED, History::TYPE_RENEWAL_PAID ], $this->get_history_types( $contract_id ) );
		$this->assertSame( $cycle->get_id(), $this->get_history( $contract_id, History::TYPE_RENEWAL_PAID )[0]->get_cycle_id() );
	}

	/**
	 * The contract's cycles, oldest first.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<int, CycleView>
	 */
	private function cycles( int $contract_id ): array {
		return array_reverse( Contracts::get_cycles( $contract_id ) );
	}

	/**
	 * The payload of the items snapshot a cycle links to.
	 *
	 * @param CycleView $cycle Cycle.
	 * @return array<array-key, mixed>
	 */
	private function get_billed_payload( CycleView $cycle ): array {
		foreach ( Contracts::get_snapshots( $cycle->get_contract_id(), [ 'type' => SnapshotType::ITEMS ] ) as $snapshot ) {
			if ( $snapshot->get_id() === $cycle->get_items_snapshot_id() ) {
				return $snapshot->get_payload();
			}
		}
		$this->fail( 'The cycle links to no items snapshot.' );
	}

	/**
	 * Change the contract's line to 3 units for 30.00.
	 *
	 * @param int $contract_id Contract id.
	 */
	private function change_items( int $contract_id ): void {
		$items                = $this->get_contract( $contract_id )->get_items() ?? [];
		$items[0]['quantity'] = '3';
		$items[0]['subtotal'] = '30.00';
		$items[0]['total']    = '30.00';
		Contracts::update(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'items'          => $items,
				'billing_total'  => '30.00',
			]
		);
	}

	public function test_unchanged_renewals_share_the_terms_and_items_of_cycle_one(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();

		$this->renew( $contract_id );
		$this->renew_now_as_admin( $contract_id );

		$cycles = $this->cycles( $contract_id );
		$this->assertCount( 3, $cycles );
		$terms = $this->get_contract( $contract_id )->get_plan_snapshot();
		$this->assertNotNull( $terms );
		$this->assertNotNull( $cycles[0]->get_items_snapshot_id() );
		foreach ( $cycles as $cycle ) {
			$this->assertSame( $terms->get_id(), $cycle->get_plan_snapshot_id() );
			$this->assertSame( $cycles[0]->get_items_snapshot_id(), $cycle->get_items_snapshot_id() );
		}
		$this->assertCount( 1, Contracts::get_snapshots( $contract_id, [ 'type' => SnapshotType::ITEMS ] ) );
	}

	public function test_new_terms_apply_to_the_next_cycle_only(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->renew( $contract_id );
		$old_terms = $this->get_contract( $contract_id )->get_plan_snapshot();
		$this->store_terms( $contract_id, $this->make_plan( 'week' ) );
		$new_terms = $this->get_contract( $contract_id )->get_plan_snapshot();
		$this->assertNotNull( $old_terms );
		$this->assertNotNull( $new_terms );

		$this->renew_now_as_admin( $contract_id );

		$linked = array_map(
			static function ( CycleView $cycle ): ?int {
				return $cycle->get_plan_snapshot_id();
			},
			$this->cycles( $contract_id )
		);
		$this->assertSame( [ $old_terms->get_id(), $old_terms->get_id(), $new_terms->get_id() ], $linked );
	}

	public function test_a_replacement_order_bills_the_changed_items_on_the_same_period_and_terms(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();
		$dead        = $this->renew( $contract_id );
		$this->assertInstanceOf( WC_Order::class, $dead );
		$dead->update_status( OrderStatus::CANCELLED );
		$before = $this->head( $contract_id );
		$this->change_items( $contract_id );
		$this->store_terms( $contract_id, $this->make_plan( 'week' ) );
		$this->support_engine_charges( 'cod' );

		$this->renew_now_as_admin( $contract_id );

		$after = $this->head( $contract_id );
		$order = wc_get_order( $after->get_order_id() );
		$this->assertSame( $before->get_id(), $after->get_id() );
		$this->assertNotSame( $dead->get_id(), $order->get_id() );
		$lines = array_values( $order->get_items() );
		$this->assertSame( 3, $lines[0]->get_quantity() );
		$this->assertSame( '30.00', $order->get_total() );
		$this->assertSame( '30.00000000', $after->get_expected_total() );
		$this->assertSame( '30.00000000', $this->get_billed_payload( $after )['billing_total'] );
		$this->assertSame( '3.0000', $this->get_billed_payload( $after )['items'][0]['quantity'] );
		$this->assertSame( $before->get_plan_snapshot_id(), $after->get_plan_snapshot_id() );
		$this->assertSame( $before->get_starts_at_gmt(), $after->get_starts_at_gmt() );
		$this->assertSame( $before->get_ends_at_gmt(), $after->get_ends_at_gmt() );
	}

	public function test_a_failed_order_that_can_still_be_paid_keeps_what_it_bills(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();
		$order       = $this->renew( $contract_id );
		$this->assertInstanceOf( WC_Order::class, $order );
		$before = $this->head( $contract_id );
		$this->assertNotNull( $before->get_items_snapshot_id() );
		$this->change_items( $contract_id );
		$this->support_engine_charges( 'cod' );

		$this->renew_now_as_admin( $contract_id );

		$after    = $this->head( $contract_id );
		$reloaded = wc_get_order( $order->get_id() );
		$lines    = array_values( $reloaded->get_items() );
		$this->assertTrue( $reloaded->is_paid() );
		$this->assertSame( $order->get_id(), $after->get_order_id() );
		$this->assertSame( 1, $lines[0]->get_quantity() );
		$this->assertSame( '19.99', $reloaded->get_total() );
		$this->assertSame( $before->get_expected_total(), $after->get_expected_total() );
		$this->assertSame( $before->get_items_snapshot_id(), $after->get_items_snapshot_id() );
	}

	public function test_a_failed_snapshot_write_leaves_no_order_and_the_next_run_renews(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->change_items( $contract_id );
		$this->fail_next_query( self::snapshot_insert() );

		try {
			$this->renew( $contract_id );
			$this->fail( 'Expected the failed write to stop the run.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( [], $this->renewal_order_ids() );
			$this->assertSame( CycleStatus::PENDING, $this->head( $contract_id )->get_status() );
		}

		$this->assertInstanceOf( WC_Order::class, $this->renew( $contract_id ) );

		$this->assertCount( 2, $this->cycles( $contract_id ) );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( '30.00000000', $this->get_billed_payload( $this->head( $contract_id ) )['billing_total'] );
	}

	public function test_a_failed_charge_fails_the_cycle_and_marks_the_contract_past_due(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PAST_DUE, $contract->get_status() );
		$this->assertNull( $contract->get_next_payment_gmt() );
		$this->assertSame( [ History::TYPE_CREATED, History::TYPE_RENEWAL_FAILED, History::TYPE_PAST_DUE ], $this->get_history_types( $contract_id ) );
		$this->assertSame( PastDue::REASON_RENEWAL_FAILED, $this->get_history( $contract_id, History::TYPE_PAST_DUE )[0]->get_payload()['reason'] );
	}

	public function test_an_async_charge_leaves_the_cycle_processing_and_is_not_charged_again(): void {
		$this->support_engine_charges( 'cod', 'on-hold' );
		$contract_id = $this->make_contract();

		$this->assertInstanceOf( WC_Order::class, $this->renew( $contract_id ) );
		$this->assertSame( CycleStatus::PROCESSING, $this->head( $contract_id )->get_status() );

		$this->assertNull( $this->renew( $contract_id, $this->from_now( '+1 hour' ) ) );
		$this->assertSame( 1, $this->charge_count() );
		$this->assertCount( 1, $this->renewal_order_ids() );
	}

	/**
	 * @dataProvider provide_charges_without_an_outcome
	 *
	 * @param string $outcome Stub charge outcome.
	 * @param string $note    The fragment that tells this case's order note apart.
	 */
	public function test_a_charge_that_leaves_the_order_pending_marks_the_contract_past_due_until_it_is_paid( string $outcome, string $note ): void {
		$this->support_engine_charges( 'cod', $outcome );
		$contract_id = $this->make_contract();

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 1, $this->charge_count() );
		$reloaded = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $reloaded->get_status(), 'Lite leaves the order status to the gateway.' );
		$this->assertTrue( $reloaded->needs_payment(), 'The customer can still pay the order.' );
		$this->assertCount(
			1,
			wc_get_order_notes(
				[
					'order_id' => $order->get_id(),
					'search'   => $note,
				]
			)
		);
		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::PENDING, $head->get_status() );
		$this->assertSame( $order->get_id(), $head->get_order_id() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PAST_DUE, $contract->get_status() );
		$this->assertNull( $contract->get_next_payment_gmt(), 'No due moment, so the order is not charged again.' );

		$reloaded->payment_complete();

		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$resumed = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $resumed->get_status(), 'Paying the order resumes the contract.' );
		$this->assertNotNull( $resumed->get_next_payment_gmt() );
	}

	/**
	 * Charges that report no outcome.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function provide_charges_without_an_outcome(): array {
		return [
			'the gateway does nothing' => [ 'none', 'did not report an outcome' ],
			'the gateway throws'       => [ 'throw', 'reported an error' ],
		];
	}

	public function test_renew_now_recovers_a_renewal_whose_order_could_not_be_built(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$product_id  = (int) ( $this->get_contract( $contract_id )->get_items()[0]['product_id'] ?? 0 );
		$this->assertGreaterThan( 0, $product_id );
		// The product is not a product while the renewal runs, so the order line cannot be built.
		set_post_type( $product_id, 'post' );

		$this->assertNull( $this->renew( $contract_id ) );
		$this->assertSame( RenewalProcessor::REASON_ORDER_BUILD_FAILED, $this->head( $contract_id )->get_reason() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );

		$failed = $this->head( $contract_id );
		$this->assertNull( $failed->get_order_id() );
		set_post_type( $product_id, 'product' );
		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertTrue( $result->is_success() );
		$head = $this->head( $contract_id );
		$this->assertSame( $failed->get_id(), $head->get_id() );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertNotNull( $head->get_order_id() );
		$this->assertSame( [ $head->get_order_id() ], $this->charged_order_ids );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_renew_now_while_another_operation_holds_the_lock_returns_the_conflict_and_writes_nothing(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->hold_lock( $contract_id, 'engine_due_dispatch' );

		$conflict = $this->renew_now( $contract_id );

		$this->assert_lock_conflict( $conflict, $contract_id, 'engine_due_dispatch' );

		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( [], $this->renewal_order_ids() );
		$this->assertCount( 1, Contracts::get_cycles( $contract_id ), 'No cycle appended.' );
	}

	public function test_a_lost_order_link_deletes_the_draft_and_charges_nothing(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->capture_log();
		// Code reached under the run's lock moves the cycle while the run builds its order.
		$draft_id = 0;
		add_action(
			'woocommerce_after_order_object_save',
			static function ( $order ) use ( $contract_id, &$draft_id ): void {
				if ( $order instanceof WC_Order && RenewalOrderBuilder::CREATED_VIA === $order->get_created_via() ) {
					$draft_id = $order->get_id();
					$head     = Contracts::get_cycles( $contract_id, 1 )[0];
					Contracts::transition_cycle(
						$head->get_id(),
						[
							'extension_slug' => Package::EXTENSION_SLUG,
							'from_status'    => CycleStatus::PENDING,
							'to_status'      => CycleStatus::CANCELLED,
						],
						HeldLocks::get( $contract_id )
					);
				}
			}
		);

		$this->assertNull( $this->renew( $contract_id ) );

		$this->assertGreaterThan( 0, $draft_id );
		$this->assertFalse( wc_get_order( $draft_id ), 'The draft that lost the link is deleted.' );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( CycleStatus::CANCELLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status(), 'A lost link is not a failed build: the contract stays active.' );
		$this->assertFalse( $this->has_logged( 'could not be built' ) );
	}

	public function test_a_concurrent_append_of_the_same_cycle_leaves_the_renewal_to_the_other_run(): void {
		global $wpdb;

		$this->support_engine_charges( 'cod' );
		$contract_id  = $this->make_contract();
		$cycles_table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		$raced        = false;
		// A writer under the same lock appends cycle 2 between this run's head read and its own append.
		add_filter(
			'query',
			function ( $query ) use ( $contract_id, $cycles_table, &$raced ) {
				if ( ! $raced && is_string( $query ) && 0 === strpos( $query, "INSERT INTO `{$cycles_table}`" ) ) {
					$raced = true;
					Contracts::add_cycle(
						$contract_id,
						[
							'extension_slug' => Package::EXTENSION_SLUG,
							'status'         => CycleStatus::PENDING,
							'count'          => 2,
							'starts_at_gmt'  => $this->due_at,
							'ends_at_gmt'    => $this->period_end,
							'expected_total' => '19.99',
							'currency'       => 'USD',
						],
						HeldLocks::get( $contract_id )
					);
				}
				return $query;
			}
		);
		$suppressed = $wpdb->suppress_errors( true );

		try {
			$this->assertNull( $this->renew( $contract_id ) );
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertTrue( $raced );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( [], $this->renewal_order_ids() );
		$this->assertCount( 2, Contracts::get_cycles( $contract_id ), 'Only the other run appended.' );
	}

	public function test_a_pending_cycle_without_an_order_is_resumed_by_the_next_lock_holder(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$cycle       = $this->add_cycle_with_lock(
			$contract_id,
			[
				'status'         => CycleStatus::PENDING,
				'count'          => 2,
				'starts_at_gmt'  => $this->due_at,
				'ends_at_gmt'    => $this->period_end,
				'expected_total' => '19.99',
				'currency'       => 'USD',
			]
		);
		// The run that appended it died before building the order; its lock ran out.

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$head = $this->head( $contract_id );
		$this->assertSame( $cycle->get_id(), $head->get_id(), 'The interrupted cycle is resumed, not appended again.' );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertSame( $order->get_id(), $head->get_order_id() );
		$this->assertSame( [ $order->get_id() ], $this->charged_order_ids );
	}

	public function test_an_interrupted_renewal_resumes_its_order_without_building_another(): void {
		$this->support_engine_charges( 'cod' );
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract(
			$customer_id,
			[
				'payment_method' => 'cod',
				'date_paid'      => $this->paid_at,
			]
		);
		$existing    = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => 'pending',
				'cycle_status' => CycleStatus::PENDING,
			]
		);
		$existing->set_payment_method( 'cod' );
		$existing->save();

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( $existing->get_id(), $order->get_id() );
		$this->assertSame( [ $existing->get_id() ], $this->charged_order_ids );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertCount( 1, $this->renewal_order_ids() );
	}

	public function test_a_scheduled_run_leaves_a_failed_renewal_alone(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();
		$this->renew( $contract_id );

		$this->assertNull( $this->renew( $contract_id, $this->from_now( '+1 hour' ) ) );
		$this->assertSame( 1, $this->charge_count() );
		$this->assertCount( 1, $this->get_history( $contract_id, History::TYPE_PAST_DUE ), 'The subscription only becomes past due once.' );
	}

	public function test_a_manual_retry_of_a_failed_renewal_charges_the_same_order(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();
		$failed      = $this->renew( $contract_id );
		$this->assertInstanceOf( WC_Order::class, $failed );
		$this->support_engine_charges( 'cod', 'paid' );

		$order = $this->renew_now( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( $failed->get_id(), $order->get_id() );
		$this->assertSame( [ $failed->get_id(), $failed->get_id() ], $this->charged_order_ids );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$this->assertSame( $this->period_end, $contract->get_next_payment_gmt() );

		( new Settlement() )->settle( wc_get_order( $order->get_id() ) );
		$this->assertSame(
			[ History::TYPE_CREATED, History::TYPE_RENEWAL_FAILED, History::TYPE_PAST_DUE, History::TYPE_RENEWAL_PAID, History::TYPE_REACTIVATED ],
			$this->get_history_types( $contract_id ),
			'One paid and one reactivated entry, also after a re-delivered settlement.'
		);
		$this->assertSame( $this->head( $contract_id )->get_id(), $this->get_history( $contract_id, History::TYPE_RENEWAL_PAID )[0]->get_cycle_id() );
	}

	public function test_a_repeat_failure_on_a_retry_fails_the_cycle_again(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();
		$this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $this->renew_now( $contract_id ) );

		$this->assertSame( 2, $this->charge_count() );
		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
	}

	public function test_each_failure_of_a_retried_renewal_order_is_recorded_once(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();
		$order       = $this->renew( $contract_id );
		$this->assertInstanceOf( WC_Order::class, $order );
		( new Settlement() )->settle( wc_get_order( $order->get_id() ) );

		$this->assertInstanceOf( WC_Order::class, $this->renew_now( $contract_id ) );
		( new Settlement() )->settle( wc_get_order( $order->get_id() ) );
		( new Settlement() )->settle( wc_get_order( $order->get_id() ) );

		$this->assertSame( 2, $this->charge_count() );
		$this->assertSame(
			[ History::TYPE_CREATED, History::TYPE_RENEWAL_FAILED, History::TYPE_PAST_DUE, History::TYPE_RENEWAL_FAILED ],
			$this->get_history_types( $contract_id ),
			'Each failure of the same order gets one entry; the contract stays past due; a re-delivered settlement records nothing more.'
		);
		$cycle_id = $this->head( $contract_id )->get_id();
		foreach ( $this->get_history( $contract_id, History::TYPE_RENEWAL_FAILED ) as $failure ) {
			$this->assertSame( $cycle_id, $failure->get_cycle_id() );
			$this->assertSame( $order->get_id(), $failure->get_payload()['order_id'] );
		}
	}

	public function test_a_renewal_order_that_cannot_be_built_fails_the_renewal_and_marks_the_contract_past_due(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->capture_log();
		// WooCommerce does not know the contract's currency, so setting it on the order throws.
		Contracts::update(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'currency'       => 'ZZZ',
			]
		);
		$draft_id = 0;
		add_action(
			'woocommerce_after_order_object_save',
			static function ( $order ) use ( &$draft_id ): void {
				if ( $order instanceof WC_Order && RenewalOrderBuilder::CREATED_VIA === $order->get_created_via() ) {
					$draft_id = $order->get_id();
				}
			}
		);

		$this->assertNull( $this->renew( $contract_id ) );

		$this->assertGreaterThan( 0, $draft_id );
		$this->assertFalse( wc_get_order( $draft_id ), 'The draft is deleted.' );
		$this->assertSame( 0, $this->charge_count() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PAST_DUE, $contract->get_status() );
		$this->assertNull( $contract->get_next_payment_gmt() );
		$this->assertTrue( $this->has_logged( 'could not be built' ) );
		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::FAILED, $head->get_status() );
		$this->assertSame( RenewalProcessor::REASON_ORDER_BUILD_FAILED, $head->get_reason() );
		$this->assertNull( $head->get_order_id() );
		$this->assertTrue( RenewalProcessor::can_renew_now( $contract, $head ), 'Renew now is offered to recover it.' );
		$this->assertSame( [ History::TYPE_CREATED, History::TYPE_PAST_DUE ], $this->get_history_types( $contract_id ) );
		$past_due = $this->get_history( $contract_id, History::TYPE_PAST_DUE )[0];
		$this->assertSame( $head->get_id(), $past_due->get_cycle_id() );
		$this->assertSame( PastDue::REASON_RENEWAL_FAILED, $past_due->get_payload()['reason'] );

		$result = $this->renew_now_as_admin( $contract_id );

		$this->assertSame( RowActionResult::ERROR, $result->type(), 'Renew now reports the build failure, not "not renewable".' );
		$this->assertSame( CycleStatus::FAILED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	/**
	 * @testWith ["edited"]
	 *           ["deleted"]
	 *
	 * @param string $change What happened to the plan.
	 */
	public function test_a_renewal_keeps_the_saved_cadence_after_the_plan_changes( string $change ): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->change_plan( (int) $this->get_contract( $contract_id )->get_selling_plan_id(), $change );

		$this->assertInstanceOf( WC_Order::class, $this->renew( $contract_id ) );

		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertSame( $this->period_end, $head->get_ends_at_gmt() );
		$this->assertSame( $this->period_end, $this->get_contract( $contract_id )->get_next_payment_gmt() );
	}

	public function test_a_contract_without_saved_terms_is_parked(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->remove_terms( $contract_id );

		$this->assert_parked( $contract_id );
	}

	public function test_a_contract_whose_saved_terms_are_not_billable_is_parked(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->store_terms( $contract_id, $this->make_unvalidated_plan( 'month', 1, 0 ) );

		$this->assert_parked( $contract_id );
	}

	/**
	 * Assert a due renewal bills nothing, clears the next payment date and logs why.
	 *
	 * @param int $contract_id Contract id.
	 */
	private function assert_parked( int $contract_id ): void {
		$this->capture_log();

		$this->assertNull( $this->renew( $contract_id ) );

		$this->assertNull( $this->get_contract( $contract_id )->get_next_payment_gmt() );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( 1, $this->head( $contract_id )->get_count() );
		$this->assertTrue( $this->has_logged( 'cannot be renewed: it has no valid saved billing terms' ) );
	}

	public function test_a_free_renewal_is_completed_without_a_charge(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		Contracts::update(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'billing_total'  => '0',
			]
		);

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( $this->period_end, $this->get_contract( $contract_id )->get_next_payment_gmt() );
	}

	public function test_a_gateway_without_engine_charges_gets_a_manual_renewal_order(): void {
		$this->spy_charge_attempts( 'cod' );
		$contract_id = $this->make_contract();

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$reloaded = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $reloaded->get_status() );
		$this->assertTrue( $reloaded->needs_payment() );
		$this->assertSame( 0, $this->charge_count() );
		$cycle = $this->head( $contract_id );
		$this->assertSame( CycleStatus::PENDING, $cycle->get_status() );
		$this->assertSame( $order->get_id(), $cycle->get_order_id() );
		$contract = $this->get_contract( $contract_id );
		$this->assertSame( ContractStatus::PAST_DUE, $contract->get_status() );
		$this->assertNull( $contract->get_next_payment_gmt() );
		$past_due = $this->get_history( $contract_id, History::TYPE_PAST_DUE );
		$this->assertCount( 1, $past_due );
		$this->assertSame( $cycle->get_id(), $past_due[0]->get_cycle_id() );
		$this->assertSame( PastDue::REASON_AWAITING_PAYMENT, $past_due[0]->get_payload()['reason'] );

		Payments::process_scheduled_payment( $reloaded );
		$this->assertSame( [ $order->get_id() ], $this->charged_order_ids, 'The spy would have seen a charge.' );
	}

	public function test_paying_a_renewal_order_left_for_payment_records_renewal_paid_then_reactivated_once(): void {
		$this->spy_charge_attempts( 'cod' );
		$contract_id = $this->make_contract();
		$order       = $this->renew( $contract_id );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );

		wc_get_order( $order->get_id() )->payment_complete(); // The bound listener settles the payment.
		( new Settlement() )->settle( wc_get_order( $order->get_id() ) );

		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame(
			[ History::TYPE_CREATED, History::TYPE_PAST_DUE, History::TYPE_RENEWAL_PAID, History::TYPE_REACTIVATED ],
			$this->get_history_types( $contract_id ),
			'A re-delivered settlement records nothing more.'
		);
		$this->assertSame( PastDue::REASON_AWAITING_PAYMENT, $this->get_history( $contract_id, History::TYPE_PAST_DUE )[0]->get_payload()['reason'] );
		$this->assertSame( $this->head( $contract_id )->get_id(), $this->get_history( $contract_id, History::TYPE_REACTIVATED )[0]->get_cycle_id() );
	}

	public function test_an_engine_gateway_without_the_renewal_feature_gets_a_manual_renewal_order(): void {
		add_filter(
			'woocommerce_payment_gateway_supports',
			static function ( $supported, $feature, $gateway ) {
				return Payments::GATEWAY_FEATURE === $feature && is_object( $gateway ) && 'cod' === $gateway->id ? true : $supported;
			},
			10,
			3
		);
		$charges = 0;
		add_action(
			'woocommerce_subscriptions_engine_scheduled_payment_cod',
			static function () use ( &$charges ): void {
				++$charges;
			}
		);
		$contract_id = $this->make_contract();

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 0, $charges, 'The gateway supports the engine but not renewal payments.' );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_renew_now_requires_a_matching_cycle_on_an_active_lite_contract_to_bill_a_new_period(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$contract    = $this->get_contract( $contract_id );
		$head        = $this->head( $contract_id );

		$this->assertTrue( RenewalProcessor::can_renew_now( $contract, $head ) );
		$this->assertFalse( RenewalProcessor::can_renew_now( $contract, null ) );
		$this->assertFalse( RenewalProcessor::can_renew_now( $contract, $this->head( $this->make_contract() ) ) );
		foreach ( [ ContractStatus::DRAFT, ContractStatus::SUSPENDED, ContractStatus::CANCELLED, ContractStatus::EXPIRED, ContractStatus::PENDING_CANCELLATION, ContractStatus::PAST_DUE ] as $status ) {
			$this->force_contract_status( $contract_id, $status );
			$this->assertFalse( RenewalProcessor::can_renew_now( $this->get_contract( $contract_id ), $head ), $status );
			$this->assertFalse( RenewalProcessor::can_renew_now( $this->get_contract( $contract_id ), null ), $status );
		}
	}

	/**
	 * @testWith ["none"]
	 *           ["throw"]
	 *           ["failed"]
	 *
	 * @param string $outcome Gateway result that leaves the renewal retryable.
	 */
	public function test_only_a_fresh_manual_attempt_can_repeat_an_unsuccessful_charge( string $outcome ): void {
		$this->support_engine_charges( 'cod', $outcome );
		$id = $this->make_contract();
		$this->renew( $id );
		$head      = $this->head( $id );
		$processor = new RenewalProcessor();
		$attempt   = RenewalProcessor::get_next_manual_attempt( $id );
		$this->assertSame( 1, $attempt );

		$order = $processor->renew_now( $id, ContractStatus::PAST_DUE, $head->get_id(), $head->get_status(), $attempt );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 2, $this->charge_count() );
		$this->assertSame( $head->get_status(), $this->head( $id )->get_status() );
		$this->assertSame( $head->get_id(), $this->head( $id )->get_id() );
		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $id )->get_status() );

		$replay = $processor->renew_now( $id, ContractStatus::PAST_DUE, $head->get_id(), $head->get_status(), $attempt );
		$this->assertNull( $replay );
		$this->assertSame( 2, $this->charge_count() );
		$this->assertSame( 2, RenewalProcessor::get_next_manual_attempt( $id ) );

		$this->support_engine_charges( 'cod', 'paid' );
		$this->renew_now( $id );
		$this->assertSame( 3, $this->charge_count() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $id )->get_status() );
		$this->assert_lock_released( $id );
	}

	/**
	 * @testWith ["SELECT"]
	 *           ["UPDATE"]
	 *
	 * @param string $statement Contract metadata statement to break.
	 */
	public function test_manual_renewal_stops_when_the_attempt_cannot_be_read_or_written( string $statement ): void {
		$this->support_engine_charges( 'cod' );
		$id   = $this->make_contract();
		$head = $this->head( $id );
		$this->fail_next_query( '/^' . $statement . ' .*_wcsl_manual_renewal_attempt/' );
		try {
			( new RenewalProcessor() )->renew_now( $id, ContractStatus::ACTIVE, $head->get_id(), $head->get_status(), 1 );
			$this->fail( 'A failed attempt query must stop the renewal.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'contract meta', $e->getMessage() );
		}
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( 1, RenewalProcessor::get_next_manual_attempt( $id ) );
		$this->assert_lock_released( $id );
	}

	public function test_renew_now_refuses_stale_contract_status_cycle_id_or_cycle_status(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$head        = $this->head( $contract_id );
		$processor   = new RenewalProcessor();

		$this->assertNull( $processor->renew_now( $contract_id, ContractStatus::PAST_DUE, $head->get_id(), CycleStatus::BILLED, 1 ) );
		$this->assertNull( $processor->renew_now( $contract_id, ContractStatus::ACTIVE, $head->get_id() + 1, CycleStatus::BILLED, 1 ) );
		$this->assertNull( $processor->renew_now( $contract_id, ContractStatus::ACTIVE, $head->get_id(), CycleStatus::PENDING, 1 ) );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( [], $this->renewal_order_ids() );
		$this->assertSame( $head->get_id(), $this->head( $contract_id )->get_id() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_retry_after_payment_cannot_charge_a_new_period_even_if_the_contract_stayed_active(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$contract    = $this->get_contract( $contract_id );
		$order       = $this->create_renewal_order(
			$contract_id,
			$contract->get_customer_id(),
			[
				'status'       => OrderStatus::PENDING,
				'cycle_status' => CycleStatus::PENDING,
			]
		);
		$head        = $this->head( $contract_id );
		$this->assertTrue( RenewalProcessor::can_renew_now( $contract, $head ) );

		$order->payment_complete();

		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$result = ( new RenewalProcessor() )->renew_now( $contract_id, $contract->get_status(), $head->get_id(), $head->get_status(), RenewalProcessor::get_next_manual_attempt( $contract_id ) );
		$this->assertNull( $result );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( $head->get_id(), $this->head( $contract_id )->get_id() );
	}

	/**
	 * @testWith ["active"]
	 *           ["past-due"]
	 *
	 * @param string $status Contract status.
	 */
	public function test_processing_and_pending_without_an_order_cannot_be_retried_manually( string $status ): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract( [ 'status' => $status ] );
		$contract    = $this->get_contract( $contract_id );
		$pending     = $this->add_cycle_with_lock(
			$contract_id,
			[
				'status'         => CycleStatus::PENDING,
				'count'          => 2,
				'starts_at_gmt'  => $this->due_at,
				'ends_at_gmt'    => $this->period_end,
				'expected_total' => '19.99',
				'currency'       => 'USD',
			]
		);
		$this->assertFalse( RenewalProcessor::can_renew_now( $contract, $pending ) );
		$this->assertNull( $this->renew_now( $contract_id ) );

		$this->create_renewal_order(
			$contract_id,
			$contract->get_customer_id(),
			[
				'status'       => OrderStatus::PENDING,
				'cycle_status' => CycleStatus::PROCESSING,
			]
		);
		$this->assertFalse( RenewalProcessor::can_renew_now( $contract, $this->head( $contract_id ) ) );
		$this->assertNull( $this->renew_now( $contract_id ) );
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_renew_now_renews_an_active_contract(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();

		$order = $this->renew_now( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( 2, $this->head( $contract_id )->get_count() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_renew_now_pays_at_most_one_period_ahead(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract( [ 'date_paid' => $this->from_now( '-1 day' ) ] );
		$due_at      = (string) $this->get_contract( $contract_id )->get_next_payment_gmt();

		$this->assertInstanceOf( WC_Order::class, $this->renew_now( $contract_id ) );

		$paid_ahead = $this->head( $contract_id );
		$contract   = $this->get_contract( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $paid_ahead->get_status() );
		$this->assertSame( $due_at, $paid_ahead->get_starts_at_gmt(), 'The payment buys the next period.' );
		$this->assertSame( $paid_ahead->get_ends_at_gmt(), $contract->get_next_payment_gmt(), 'The renewal date moves one period later.' );

		$this->assertFalse( RenewalProcessor::can_renew_now( $contract, $paid_ahead ) );
		$this->assertNull( $this->renew_now( $contract_id ), 'A submitted form is refused too.' );
		$this->assertSame( 1, $this->charge_count() );
		$this->assertSame( $paid_ahead->get_id(), $this->head( $contract_id )->get_id() );
		$this->assertSame( $contract->get_next_payment_gmt(), $this->get_contract( $contract_id )->get_next_payment_gmt() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_renew_now_is_available_again_once_the_period_paid_ahead_starts(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->create_renewal_order( $contract_id, $this->get_contract( $contract_id )->get_customer_id() );
		$head = $this->head( $contract_id );
		$this->assertSame( CycleStatus::BILLED, $head->get_status() );
		$this->assertLessThanOrEqual( $this->from_now( '' ), $head->get_starts_at_gmt(), 'The newest paid period has started.' );
		$this->assertGreaterThan( $this->from_now( '' ), $head->get_ends_at_gmt() );

		$this->assertTrue( RenewalProcessor::can_renew_now( $this->get_contract( $contract_id ), $head ) );
	}

	/**
	 * An order to pay by hand exists only from the renewal date, so nothing is created early.
	 */
	public function test_renew_now_on_an_active_contract_needs_a_gateway_that_charges_automatically(): void {
		$contract_id = $this->make_contract();
		$head        = $this->head( $contract_id );

		$this->assertFalse( RenewalProcessor::can_renew_now( $this->get_contract( $contract_id ), $head ) );
		$this->assertNull( $this->renew_now( $contract_id ) );
		$this->assertSame( [], $this->renewal_order_ids() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );

		$this->renew( $contract_id );

		$this->assertSame( ContractStatus::PAST_DUE, $this->get_contract( $contract_id )->get_status(), 'The renewal date still creates the order to pay.' );
		$this->assertTrue( RenewalProcessor::can_renew_now( $this->get_contract( $contract_id ), $this->head( $contract_id ) ), 'A past due renewal can still be retried.' );
	}

	public function test_renew_now_refuses_suspension_and_another_extensions_contract(): void {
		$this->support_engine_charges( 'cod' );
		$suspended = $this->make_contract( [ 'status' => ContractStatus::SUSPENDED ] );
		$foreign   = $this->seed_contract( [ 'extension_slug' => 'another-extension' ] );

		$this->assertNull( $this->renew_now( $suspended ) );
		$this->assertNull( ( new RenewalProcessor() )->renew_now( $foreign, ContractStatus::ACTIVE, 1, CycleStatus::BILLED, 1 ) );
		$this->assertNull( ( new RenewalProcessor() )->renew_now( 4242424, ContractStatus::ACTIVE, 1, CycleStatus::BILLED, 1 ) );
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_renew_now_on_another_extensions_locked_contract_is_not_a_conflict(): void {
		$foreign = $this->seed_contract( [ 'extension_slug' => 'another-extension' ] );
		$lock    = $this->hold_lock( $foreign, 'foreign', 'another-extension' );

		$this->assertNull( ( new RenewalProcessor() )->renew_now( $foreign, ContractStatus::ACTIVE, 1, CycleStatus::BILLED, 1 ), 'Not a lock conflict: not Lite\'s contract.' );
		$this->assertSame( 'foreign', $this->get_contract( $foreign )->get_lock_state()['operation'] ?? null );
		$lock->release();
	}

	public function test_renew_now_retries_a_past_due_renewal(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$contract_id = $this->make_contract();
		$failed      = $this->renew( $contract_id );
		$this->assertInstanceOf( WC_Order::class, $failed );
		$this->support_engine_charges( 'cod', 'paid' );

		$order = $this->renew_now( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( $failed->get_id(), $order->get_id() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
		$this->assert_lock_released( $contract_id );
	}

	public function test_a_charge_settled_by_the_gateway_status_change_uses_the_held_lock(): void {
		$this->support_engine_charges( 'cod' );
		$contract_id = $this->make_contract();
		$this->capture_log();

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( $this->period_end, $this->get_contract( $contract_id )->get_next_payment_gmt() );
		$retries = array_filter(
			$this->get_pending_actions( 'woocommerce_subscriptions_lite_settle_order' ),
			static function ( $action ): bool {
				return $action->get_schedule()->get_date()->getTimestamp() < time() + ContractLock::TTL_SECONDS;
			}
		);
		$this->assertSame( [], $retries, 'No settlement retry: only the charge settlement is pending.' );
		$this->assertFalse( $this->has_logged( 'Settlement: settling renewal order' ) );
		$this->assertNull( $this->get_contract( $contract_id )->get_lock_state() );
	}

	/**
	 * A run charged the order and died before settling; the next lock holder resumes the
	 * pending head, finds its order paid and settles without a second charge.
	 */
	public function test_a_resumed_pending_head_with_a_paid_order_settles_without_charging(): void {
		$this->support_engine_charges( 'cod' );
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract(
			$customer_id,
			[
				'payment_method' => 'cod',
				'date_paid'      => $this->paid_at,
			]
		);
		$this->unhook_settlement();
		$paid = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => OrderStatus::PROCESSING,
				'cycle_status' => CycleStatus::PENDING,
			]
		);
		$this->assertTrue( $paid->is_paid() );

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( $paid->get_id(), $order->get_id() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( CycleStatus::BILLED, $this->head( $contract_id )->get_status() );
		$this->assertCount( 1, $this->renewal_order_ids() );
	}

	/**
	 * A run whose asynchronous charge was handed over died before settlement moved the cycle
	 * to processing: the next lock holder settles the in-flight order instead of charging it.
	 */
	public function test_a_resumed_pending_head_with_a_charge_in_flight_is_not_charged_again(): void {
		$this->support_engine_charges( 'cod' );
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract(
			$customer_id,
			[
				'payment_method' => 'cod',
				'date_paid'      => $this->paid_at,
			]
		);
		$this->unhook_settlement();
		$in_flight = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => OrderStatus::ON_HOLD,
				'cycle_status' => CycleStatus::PENDING,
			]
		);

		$order = $this->renew( $contract_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( $in_flight->get_id(), $order->get_id() );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertSame( CycleStatus::PROCESSING, $this->head( $contract_id )->get_status() );
		$this->assertNull( $this->get_contract( $contract_id )->get_next_payment_gmt(), 'Off the due scan until the charge reports.' );
	}

	/**
	 * Under the lock the cycle cannot move, so a lost compare-and-set in leave_for_payment()
	 * is an anomaly: logged, and the contract stays active.
	 */
	public function test_a_lost_pending_check_when_leaving_an_order_for_payment_leaves_the_contract_active(): void {
		$this->spy_charge_attempts( 'cod' );
		$contract_id = $this->make_contract();
		$this->capture_log();
		add_action(
			'woocommerce_order_note_added',
			static function ( $note_id ) use ( $contract_id ): void {
				$note = get_comment( (int) $note_id );
				$head = Contracts::get_cycles( $contract_id, 1 )[0];
				if ( $note instanceof \WP_Comment && false !== strpos( $note->comment_content, 'manual payment' ) && CycleStatus::PENDING === $head->get_status() ) {
					Contracts::transition_cycle(
						$head->get_id(),
						[
							'extension_slug' => Package::EXTENSION_SLUG,
							'from_status'    => CycleStatus::PENDING,
							'to_status'      => CycleStatus::CANCELLED,
						],
						HeldLocks::get( $contract_id )
					);
				}
			}
		);

		$this->assertInstanceOf( WC_Order::class, $this->renew( $contract_id ) );

		$this->assertTrue( $this->has_logged( 'is no longer pending on order' ) );
		$this->assertSame( CycleStatus::CANCELLED, $this->head( $contract_id )->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	/**
	 * Remove the Settlement listeners the bootstrap bound.
	 */
	private function unhook_settlement(): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof Settlement ) {
						remove_filter( $hook_name, $callback['function'], $priority );
					}
				}
			}
		}
	}
}
