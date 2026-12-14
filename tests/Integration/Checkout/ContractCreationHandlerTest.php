<?php
/**
 * Integration tests for the checkout contract-creation handler.
 *
 * These run END TO END against real WordPress/WooCommerce: the behavioural cases
 * drive the REAL trigger - an order reaching a paid status via `update_status()`
 * fires the bootstrap-bound handler, exactly as a gateway or a merchant confirming
 * an offline payment would.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\PlanStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\ScheduledActions;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DomainException;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Shipping;
use WC_Product_Simple;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler
 */
final class ContractCreationHandlerTest extends LiteIntegrationTestCase {

	/**
	 * Make every product line of an order applicable to all Lite plans and stamp
	 * `$plan` on each - the production shape after add-to-cart.
	 *
	 * @param WC_Order $order The order.
	 * @param PlanView $plan  The plan to stamp.
	 */
	private function apply_and_stamp( WC_Order $order, PlanView $plan ): void {
		foreach ( $order->get_items() as $item ) {
			( new ApplicabilityStore() )->set(
				$item->get_product_id(),
				new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL )
			);
			$item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $plan )->to_array(), true );
			$item->save();
		}
		$order->save();
	}

	/**
	 * Add a product line to an order. With a plan it is made applicable + stamped;
	 * without one it is a plain (one-time) line.
	 *
	 * @param WC_Order      $order The order.
	 * @param string        $name  Product name.
	 * @param PlanView|null $plan  Plan to stamp, or null for a one-time line.
	 */
	private function add_line( WC_Order $order, string $name, ?PlanView $plan ): void {
		$product = new WC_Product_Simple();
		$product->set_name( $name );
		$product->set_regular_price( '5.00' );
		$product->save();

		$item_id = $order->add_product( $product, 1 );

		if ( $plan instanceof PlanView ) {
			( new ApplicabilityStore() )->set(
				$product->get_id(),
				new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL )
			);
			$item = $order->get_item( $item_id );
			$item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $plan )->to_array(), true );
			$item->save();
		}

		$order->calculate_totals();
		$order->save();
	}

	public function test_single_payment_expiry_does_not_depend_on_creation_history(): void {
		$this->support_engine_charges( 'cod' );
		$this->fail_next_query( self::history_insert() );
		$id = $this->create_contract(
			$this->create_customer(),
			[ 'max_cycles' => 1, 'payment_method' => 'cod', 'date_paid' => '2099-01-15 00:00:00' ]
		);
		$this->assertSame( [], $this->get_history( $id, 'created' ) );
		$this->assertSame( '2099-02-15 00:00:00', SubscriptionLifecycle::state( $id )['expire_at'] ?? null );
		$this->assertSame( '2099-02-15 00:00:00', $this->get_contract( $id )->get_end_gmt() );
		$this->assertNull( $this->get_contract( $id )->get_next_payment_gmt() );
		$this->assertNull( ( new RenewalProcessor() )->renew_now( $id ) );
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_missing_expiry_does_not_allow_billing_beyond_the_term(): void {
		$this->support_engine_charges( 'cod' );
		$id = $this->create_contract( $this->create_customer(), [ 'max_cycles' => 1, 'payment_method' => 'cod' ] );
		Contracts::delete_meta( $id, Package::EXTENSION_SLUG, SubscriptionLifecycle::META );
		Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'next_payment_gmt' => '2026-02-15 00:00:00', 'end_gmt' => null ] );
		$this->assertNull( ( new RenewalProcessor() )->renew_now( $id ) );
		$this->assertSame( 0, $this->charge_count() );
		$this->assertCount( 1, Contracts::get_cycles( $id ) );
		$this->assertNull( $this->get_contract( $id )->get_next_payment_gmt() );
	}

	public function test_final_renewal_is_collected_once_even_if_the_expiry_marker_is_lost(): void {
		$this->support_engine_charges( 'cod' );
		$id = $this->create_contract( $this->create_customer(), [ 'max_cycles' => 2, 'payment_method' => 'cod' ] );
		$processor = new RenewalProcessor();
		$this->assertNotNull( $processor->renew_now( $id ) );
		$this->assertSame( 1, $this->charge_count() );
		$end = $this->get_contract( $id )->get_end_gmt();
		$this->assertNotEmpty( $end );
		$this->assertNull( $this->get_contract( $id )->get_next_payment_gmt() );
		Contracts::delete_meta( $id, Package::EXTENSION_SLUG, SubscriptionLifecycle::META );
		$this->assertNull( $processor->renew_now( $id ) );
		$this->assertSame( $end, SubscriptionLifecycle::state( $id )['expire_at'] );
		$this->assertCount( 2, Contracts::get_cycles( $id ) );
		$this->assertSame( 1, $this->charge_count() );
	}

	public function test_creates_one_active_contract_when_the_order_reaches_a_paid_status(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id, [ 'product_name' => 'Checkout Box' ] );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( 'processing' ); // Fires the bootstrap-bound handler.

		$contracts = Contracts::list_for_customer( $customer_id );
		$this->assertCount( 1, $contracts, 'One contract for a single-plan order.' );

		$contract = Contracts::get_for_customer( (int) $contracts[0]->get_id(), $customer_id );
		$this->assertInstanceOf( ContractView::class, $contract );
		$this->assertSame( 'active', $contract->get_status() );
		$this->assertSame( Package::EXTENSION_SLUG, $contract->get_extension_slug() );
		$this->assertSame( $customer_id, $contract->get_customer_id() );
		$this->assertSame( 'USD', $contract->get_currency() );
		$this->assertSame( (int) $plan->get_id(), $contract->get_selling_plan_id() );
		$this->assertSame( $order->get_id(), $contract->get_origin_order_id() );
		$this->assertSame( 'dummy', $contract->get_payment_method() );
		$this->assertSame( 'Dummy Payments', $contract->get_payment_method_title() );
		$this->assertSame( '2026-01-15 00:00:00', $contract->get_start_gmt() );
		$this->assertSame( '2026-02-15 00:00:00', $contract->get_next_payment_gmt() );
		$this->assertSame( '19.99000000', $contract->get_billing_total() );

		$items = (array) $contract->get_items();
		$this->assertCount( 1, $items );
		$this->assertSame( 'Checkout Box', $items[0]['item_name'] );
		$this->assertSame( 'line_item', $items[0]['item_type'] );

		$addresses = (array) $contract->get_addresses();
		$this->assertSame( '12 Analytical Row', $addresses['billing']['address_1'] );
		$this->assertSame( 'ada@example.com', $addresses['billing']['email'] );
		$this->assertSame( '1 Engine Court', $addresses['shipping']['address_1'] );

		$history = Contracts::get_cycles( $contract->get_id() );
		$this->assertCount( 1, $history );
		$this->assertSame( 'billed', $history[0]->get_status() );
		$this->assertSame( 1, $history[0]->get_count() );
		$this->assertSame( $order->get_id(), $history[0]->get_order_id() );
		$this->assertSame( '19.99000000', $history[0]->get_expected_total() );
		$this->assertSame( '2026-01-15 00:00:00', $history[0]->get_starts_at_gmt() );
		$this->assertSame( '2026-02-15 00:00:00', $history[0]->get_ends_at_gmt() );
	}

	public function test_a_contract_paid_on_the_31st_keeps_billing_day_31_and_renews_at_the_end_of_february(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id, [ 'date_paid' => '2026-01-31 10:00:00' ] );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( OrderStatus::PROCESSING );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$contract = $contracts[0];
		$this->assertSame( 31, BillingDay::read( $contract->get_id() ) );
		$this->assertSame( '2026-02-28 10:00:00', $contract->get_next_payment_gmt() );
		$this->assertSame( '2026-02-28 10:00:00', Contracts::get_cycles( $contract->get_id() )[0]->get_ends_at_gmt() );
	}

	public function test_a_sydney_store_keeps_the_local_day_and_renews_at_the_local_month_end(): void {
		$this->set_store_timezone( 'Australia/Sydney' );
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		// 31 Jan 08:00 in Sydney; with an offset, as a bare string is read in the store zone.
		$order = $this->create_subscription_order( $customer_id, [ 'date_paid' => '2026-01-30T21:00:00+00:00' ] );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( OrderStatus::PROCESSING );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$this->assertSame( 31, BillingDay::read( $contracts[0]->get_id() ), 'The Sydney day, not the UTC 30th.' );
		$this->assertSame( '2026-02-27 21:00:00', $contracts[0]->get_next_payment_gmt(), '28 Feb 08:00 in Sydney.' );
	}

	public function test_a_day_trial_ending_on_the_31st_makes_the_31st_the_billing_day(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan(
			'month',
			1,
			null,
			[
				'billing_policy' => [
					'period'         => 'month',
					'interval'       => 1,
					'trial_duration' => [
						'length' => 14,
						'unit'   => 'day',
					],
				],
			]
		);
		$order       = $this->create_subscription_order( $customer_id, [ 'date_paid' => '2026-01-17 10:00:00' ] );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( OrderStatus::PROCESSING );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$this->assertSame( 31, BillingDay::read( $contracts[0]->get_id() ) );
		$this->assertSame( '2026-01-31 10:00:00', $contracts[0]->get_next_payment_gmt() );
	}

	public function test_billing_total_excludes_a_fee_line(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id, [ 'price' => '20.00' ] );

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Setup fee' );
		$fee->set_total( '5.00' );
		$order->add_item( $fee );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '4.00' );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$order->save();
		$this->apply_and_stamp( $order, $plan );
		$this->assertSame( '29.00', $order->get_total() );

		$order->update_status( 'processing' );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$this->assertSame( '24.00000000', $contracts[0]->get_billing_total(), 'Plan line + shipping; the one-time fee is not billed again.' );
		$this->assertSame( '4.00000000', $contracts[0]->get_shipping_total() );
		$this->assertSame( '24.00000000', Contracts::get_cycles( $contracts[0]->get_id() )[0]->get_expected_total() );
	}

	public function test_billing_total_ignores_an_order_total_lowered_without_a_line(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id, [ 'price' => '20.00' ] );
		$this->apply_and_stamp( $order, $plan );
		// A gift card plugin pays part of the first order by lowering its total.
		$order->set_total( '5.00' );
		$order->save();

		$order->update_status( OrderStatus::PROCESSING );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$this->assertSame( '20.00000000', $contracts[0]->get_billing_total(), 'Renewals charge the plan line, not what the gift card left to pay.' );
	}

	public function test_a_failed_cycle_write_leaves_a_draft(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$cycles = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		$fail   = static function ( string $query ) use ( $cycles ): string {
			return 0 === strpos( $query, "INSERT INTO `{$cycles}`" ) ? '' : $query;
		};
		add_filter( 'query', $fail );
		try {
			$order->update_status( 'processing' ); // Must not throw out of the hook.
		} finally {
			remove_filter( 'query', $fail );
		}

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$this->assertSame( 'draft', $contracts[0]->get_status() );
		$this->assertNull( $contracts[0]->get_lock_state(), 'The stuck draft is not left locked.' );
		$this->assertNull( $contracts[0]->get_next_payment_gmt(), 'A draft is never armed.' );
		$this->assertSame( [], Contracts::get_cycles( $contracts[0]->get_id() ) );

		$notes       = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$draft_notes = array_filter(
			$notes,
			static fn( $note ) => 1 === preg_match( '/#' . $contracts[0]->get_id() . '\b/', (string) $note )
		);
		$this->assertCount( 1, $draft_notes, 'One order note names the draft contract.' );
	}

	public function test_two_lines_on_the_same_plan_make_one_multi_line_contract(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id, [ 'product_name' => 'First Box' ] );
		$this->add_line( $order, 'Second Box', $plan );  // Same plan, second product.
		$this->apply_and_stamp( $order, $plan );          // Stamp + apply to both lines.

		$order->update_status( 'processing' );

		$contracts = Contracts::list_for_customer( $customer_id );
		$this->assertCount( 1, $contracts, 'Same-plan lines consolidate into one contract.' );

		$contract = Contracts::get_for_customer( (int) $contracts[0]->get_id(), $customer_id );
		$this->assertEqualsCanonicalizing(
			[ 'First Box', 'Second Box' ],
			array_column( $contract->get_items(), 'item_name' ),
			'The one contract carries both distinct line items.'
		);
	}

	public function test_an_offline_order_creates_the_contract_when_payment_is_confirmed_later(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( 'on-hold' ); // BACS/cheque: awaiting the transfer.
		$this->assertSame( [], Contracts::list_for_customer( $customer_id ), 'An on-hold offline order has no contract yet.' );

		$order->update_status( 'processing' ); // Merchant confirms the payment.
		$this->assertCount( 1, Contracts::list_for_customer( $customer_id ), 'Confirming the offline payment creates the contract.' );
	}

	public function test_two_plans_create_two_contracts(): void {
		$customer_id = $this->create_customer();
		$monthly     = $this->make_plan( 'month' );
		$weekly      = $this->make_plan( 'week' );
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $monthly );       // First line -> monthly.
		$this->add_line( $order, 'Weekly Box', $weekly ); // Second line -> weekly.

		$order->update_status( 'processing' );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 2, $contracts );
		foreach ( $contracts as $contract ) {
			$stored = Contracts::get( $contract->get_id() )->get_items();
			$this->assertCount( 1, $stored );
			$this->assertNotSame( 'One-time Mug', $stored[0]['item_name'] );
		}
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_a_one_time_line_stays_outside_the_new_contract(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );          // First line -> the plan.
		$this->add_line( $order, 'One-time Mug', null );  // Second line -> one-time.

		$order->update_status( 'processing' );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		foreach ( $contracts as $contract ) {
			$stored = Contracts::get( $contract->get_id() )->get_items();
			$this->assertCount( 1, $stored );
			$this->assertNotSame( 'One-time Mug', $stored[0]['item_name'] );
		}
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_resuming_a_draft_uses_its_own_plan_on_a_multi_plan_order(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id );
		$weekly      = $this->make_plan( 'week' );
		$this->apply_and_stamp( $order, $this->make_plan( 'month' ) );
		$this->add_line( $order, 'Weekly Box', $weekly );
		$created = Contracts::create(
			[
				'extension_slug'  => Package::EXTENSION_SLUG,
				'creation_key'    => 'order:' . $order->get_id() . ':plan:' . $weekly->get_id(),
				'status'          => ContractStatus::DRAFT,
				'customer_id'     => $customer_id,
				'currency'        => 'USD',
				'selling_plan_id' => $weekly->get_id(),
				'origin_order_id' => $order->get_id(),
				'billing_total'   => '5.00',
			],
			[ 'operation' => ContractCreationHandler::OPERATION ]
		);
		$created['lock']->release();
		$order->update_status( OrderStatus::PROCESSING );

		$contract = $this->get_contract( $created['contract']->get_id() );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$snapshot = PlanSnapshot::from_view( $contract->get_plan_snapshot() );
		$this->assertSame( $weekly->get_id(), $snapshot->get_selling_plan_id() );
		$this->assertSame( 'week', $snapshot->get_billing_terms()->get_period() );
	}

	public function test_two_plans_and_a_one_time_line_create_only_two_contracts(): void {
		$customer_id = $this->create_customer();
		$monthly     = $this->make_plan( 'month' );
		$weekly      = $this->make_plan( 'week' );
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $monthly );
		$this->add_line( $order, 'Weekly Box', $weekly );
		$this->add_line( $order, 'One-time Mug', null );

		$order->update_status( 'processing' );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 2, $contracts );
		foreach ( $contracts as $contract ) {
			$stored = Contracts::get( $contract->get_id() )->get_items();
			$this->assertCount( 1, $stored );
			$this->assertNotSame( 'One-time Mug', $stored[0]['item_name'] );
		}
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_is_idempotent_across_repeated_paid_transitions(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( 'processing' ); // Creates the contract.
		$order->update_status( 'completed' );  // Fires again - must be a no-op.

		$this->assertCount( 1, Contracts::list_for_customer( $customer_id ), 'A second paid transition creates no second contract.' );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( '_subscription_contract_id' ), 'The guard reads the contract by origin order, not order meta.' );
	}

	public function test_a_paid_renewal_order_with_plan_lines_creates_nothing(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $this->make_plan() );
		$order->set_created_via( RenewalOrderBuilder::CREATED_VIA );
		$order->save();

		$order->update_status( 'processing' );

		$this->assertSame( [], Contracts::list_for_customer( $customer_id ) );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_an_order_without_plan_items_creates_nothing(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id ); // No plan meta.

		$order->update_status( 'processing' );

		$this->assertSame( [], Contracts::list_for_customer( $customer_id ) );
	}

	public function test_a_stamped_plan_creates_the_contract_without_an_applicability_recheck(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		// Stamp the plan but leave the product's mode at 'disable': the cart priced the
		// line on the stamped plan, so checkout trusts the stamp like the cart does.
		foreach ( $order->get_items() as $item ) {
			$item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $plan )->to_array(), true );
			$item->save();
		}
		$order->save();

		$order->update_status( 'processing' );

		$contracts = Contracts::list_for_customer( $customer_id );
		$this->assertCount( 1, $contracts );
		$this->assertSame( (int) $plan->get_id(), $contracts[0]->get_selling_plan_id() );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	/**
	 * A plan selected under 'inherit_select' at add-to-cart, then detached from the
	 * product before the payment lands, still becomes the contract. Archiving has its
	 * own tests below.
	 */
	public function test_an_inherit_select_plan_detached_after_add_to_cart_still_creates_the_contract(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$other       = $this->make_plan( 'week' );
		$order       = $this->create_subscription_order( $customer_id );
		$store       = new ApplicabilityStore();
		foreach ( $order->get_items() as $item ) {
			$store->set( $item->get_product_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan->get_id(), $other->get_id() ] ) );
			$item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $plan )->to_array(), true );
			$item->save();
		}
		$order->save();
		$order->update_status( 'on-hold' ); // Awaiting the offline payment.

		foreach ( $order->get_items() as $item ) {
			$store->set( $item->get_product_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $other->get_id() ] ) );
		}

		$order->update_status( 'processing' );

		$contracts = Contracts::list_for_customer( $customer_id );
		$this->assertCount( 1, $contracts, 'The line was charged the plan price, so its contract is created.' );
		$this->assertSame( (int) $plan->get_id(), $contracts[0]->get_selling_plan_id() );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	/**
	 * @testWith ["edited"]
	 *           ["archived"]
	 *           ["deleted"]
	 *
	 * @param string $change What happened to the plan.
	 */
	public function test_a_plan_changed_between_checkout_and_payment_keeps_the_terms_from_checkout( string $change ): void {
		$plan  = $this->make_plan( 'month' );
		$order = $this->create_subscription_order( $this->create_customer() );
		$this->check_out( $order, $plan );

		$this->change_plan( $plan->get_id(), $change );
		$order->update_status( OrderStatus::PROCESSING );

		$this->assert_created_on_monthly_terms( $order, $plan );
	}

	/**
	 * Write the plan on each order line with the production checkout hook.
	 *
	 * @param WC_Order $order The order.
	 * @param PlanView $plan  The plan in the cart.
	 */
	private function check_out( WC_Order $order, PlanView $plan ): void {
		foreach ( $order->get_items() as $item ) {
			( new CartPlanHooks() )->copy_to_line_item_meta( $item, 'cart-key', [ CartPlanHooks::SELLING_PLAN_ID_KEY => $plan->get_id() ] );
			$item->save();
		}
	}

	/**
	 * Assert the order has one active contract that renews monthly on the terms of `$plan`.
	 *
	 * @param WC_Order $order The paid order.
	 * @param PlanView $plan  The plan as it was at checkout.
	 */
	private function assert_created_on_monthly_terms( WC_Order $order, PlanView $plan ): void {
		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$contract = $this->get_contract( $contracts[0]->get_id() );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$this->assertSame( '2026-02-15 00:00:00', $contract->get_next_payment_gmt() );
		$this->assertSame( $plan->get_id(), $contract->get_selling_plan_id() );
		$this->assertEquals( PlanSnapshot::from_plan( $plan ), ContractTerms::get_snapshot_for( $contract ) );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	/**
	 * The order classification checks plan-unavailable before divergent plans and mixed carts:
	 * a line whose saved terms are unreadable defers the whole order even beside a billable line.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $with_one_time_line Whether the order also has a one-time line.
	 */
	public function test_unreadable_terms_beside_a_billable_line_defer_as_plan_unavailable( bool $with_one_time_line ): void {
		$customer_id = $this->create_customer();
		$weekly      = $this->make_plan( 'week' );
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $this->make_plan( 'month' ) );
		$this->add_line( $order, 'Weekly Box', $weekly );
		$this->break_saved_terms( $order, $weekly );
		if ( $with_one_time_line ) {
			$this->add_line( $order, 'One-time Mug', null );
		}

		$order->update_status( 'processing' );

		$this->assertSame( [], Contracts::list_for_customer( $customer_id ), 'No contract for the remaining billable line.' );
		$this->assertSame( ContractCreationHandler::REASON_PLAN_UNAVAILABLE, $this->deferral_reason( $order ) );
	}

	/**
	 * Make the terms of `$plan` saved on the order's lines unreadable.
	 *
	 * @param WC_Order $order The order.
	 * @param PlanView $plan  The plan whose lines to change.
	 */
	private function break_saved_terms( WC_Order $order, PlanView $plan ): void {
		foreach ( $order->get_items() as $item ) {
			$plan_snapshot = PlanSnapshot::from_order_item( $item );
			if ( null !== $plan_snapshot && $plan->get_id() === $plan_snapshot->get_selling_plan_id() ) {
				$item->update_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, [ 'schema_version' => 1 ] );
				$item->save();
			}
		}
	}

	public function test_a_plan_archived_after_add_to_cart_still_creates_the_contract(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$this->assertInstanceOf(
			PlanView::class,
			Plans::update(
				$plan->get_id(),
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'status'         => PlanStatus::ARCHIVED,
				]
			)
		);
		$order->update_status( 'processing' );

		$contracts = Contracts::list_for_customer( $customer_id );
		$this->assertCount( 1, $contracts, 'The cart priced the line on the plan, so checkout honours it.' );
		$this->assertSame( (int) $plan->get_id(), $contracts[0]->get_selling_plan_id() );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_an_offline_order_confirmed_after_the_plan_is_archived_creates_the_contract(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$order->update_status( 'on-hold' ); // Awaiting the offline payment.

		$this->assertInstanceOf(
			PlanView::class,
			Plans::update(
				$plan->get_id(),
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'status'         => PlanStatus::ARCHIVED,
				]
			)
		);
		$order->update_status( 'processing' ); // The merchant confirms the payment.

		$contracts = Contracts::list_for_customer( $customer_id );
		$this->assertCount( 1, $contracts );
		$this->assertSame( 'active', $contracts[0]->get_status() );
	}

	public function test_an_order_that_never_reaches_a_paid_status_creates_nothing(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( 'on-hold' ); // Not a paid status.

		$this->assertSame( [], Contracts::list_for_customer( $customer_id ), 'An unpaid order creates no contract.' );
	}

	public function test_the_handler_is_bound_to_the_paid_status_transition(): void {
		$this->assertNotFalse(
			has_action( 'woocommerce_order_status_changed' ),
			'Contract creation is bound to the order reaching a paid status.'
		);
	}

	public function test_the_contract_carries_the_order_creation_key_and_is_left_unlocked(): void {
		global $wpdb;

		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( OrderStatus::PROCESSING );

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$this->assertNull( $contracts[0]->get_lock_state() );
		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$key = $wpdb->get_var( $wpdb->prepare( "SELECT creation_key FROM {$table} WHERE id = %d", $contracts[0]->get_id() ) );
		$this->assertSame( 'order:' . $order->get_id() . ':plan:' . $plan->get_id(), $key );
	}

	public function test_a_second_creation_for_the_same_order_is_a_duplicate(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$first = ( new ContractCreationHandler() )->create_contract( $order, PlanSnapshot::from_plan( $plan ) );
		$this->assertInstanceOf( ContractView::class, $first );

		$this->assertNull( ( new ContractCreationHandler() )->create_contract( $order, PlanSnapshot::from_plan( $plan ) ), 'The creation key is taken.' );

		$this->assertCount( 1, Contracts::list_for_customer( $customer_id ) );
	}

	public function test_create_contract_refuses_a_plan_without_billing_terms(): void {
		$plan  = $this->make_unvalidated_plan(
			'month',
			1,
			null,
			[
				'billing_policy' => [
					'period'   => 'month',
					'interval' => '1',
				],
			]
		);
		$order = $this->create_subscription_order( $this->create_customer() );
		$this->apply_and_stamp( $order, $plan );

		$refused = false;
		try {
			( new ContractCreationHandler() )->create_contract( $order, PlanSnapshot::from_plan( $plan ) );
		} catch ( DomainException $e ) {
			$refused = true;
		}

		$this->assertTrue( $refused, 'A plan with invalid billing terms must be refused.' );

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
	}

	/**
	 * Pending resume actions for an order.
	 *
	 * @param int $order_id Order id.
	 * @return array<int, int> Action ids.
	 */
	private function pending_resumes( int $order_id ): array {
		return array_keys( $this->get_pending_actions( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order_id ] ) );
	}

	public function test_a_resume_run_by_hand_from_wp_admin_records_the_created_entry_as_the_system(): void {
		$manager_id = $this->create_customer( [ 'role' => 'administrator' ] );
		$plan       = $this->make_plan();
		$order      = $this->create_subscription_order( $manager_id );
		$this->apply_and_stamp( $order, $plan );
		$created  = Contracts::create(
			[
				'extension_slug'  => Package::EXTENSION_SLUG,
				'creation_key'    => 'order:' . $order->get_id(),
				'status'          => ContractStatus::DRAFT,
				'customer_id'     => $manager_id,
				'currency'        => 'USD',
				'selling_plan_id' => $plan->get_id(),
				'origin_order_id' => $order->get_id(),
				'billing_total'   => '19.99',
			],
			[ 'operation' => ContractCreationHandler::OPERATION ]
		);
		$draft_id = $created['contract']->get_id();
		$order->update_status( OrderStatus::PROCESSING ); // Refused while locked: schedules a resume.
		$resumes = $this->pending_resumes( $order->get_id() );
		$this->assertCount( 1, $resumes );
		$this->expire_held_locks();

		// The store manager, who is also the customer, clicks "Run" under Tools > Scheduled Actions.
		wp_set_current_user( $manager_id );
		set_current_screen( 'tools_page_action-scheduler' );
		\ActionScheduler::runner()->process_action( $resumes[0], 'WP Admin' );

		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $draft_id )->get_status() );
		$this->assertSame(
			[
				'role'    => History::ROLE_SYSTEM,
				'user_id' => null,
			],
			$this->get_history( $draft_id, History::TYPE_CREATED )[0]->get_payload()['actor']
		);
	}

	/**
	 * A creation that died right after the locked insert leaves a locked draft: a paid signal
	 * meanwhile is refused and schedules a resume; once the lock expires, the next paid status
	 * change resumes it to active with cycle 1.
	 */
	public function test_a_draft_left_by_a_creation_cut_short_is_resumed_once_its_lock_expires(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$created  = Contracts::create(
			[
				'extension_slug'  => Package::EXTENSION_SLUG,
				'creation_key'    => 'order:' . $order->get_id(),
				'status'          => ContractStatus::DRAFT,
				'customer_id'     => $customer_id,
				'currency'        => 'USD',
				'selling_plan_id' => $plan->get_id(),
				'origin_order_id' => $order->get_id(),
				'billing_total'   => '19.99',
			],
			[ 'operation' => ContractCreationHandler::OPERATION ]
		);
		$draft_id = $created['contract']->get_id();

		$order->update_status( OrderStatus::PROCESSING );
		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$draft = $this->get_contract( $draft_id );
		$this->assertSame( ContractStatus::DRAFT, $draft->get_status(), 'Refused while the creation may still run.' );
		$this->assertSame( ContractCreationHandler::OPERATION, $draft->get_lock_state()['operation'] ?? null );
		$this->assertSame( [], Contracts::get_cycles( $draft_id ) );
		$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), 'Resumed later, once.' );

		$this->expire_held_locks();
		$order->update_status( OrderStatus::COMPLETED );

		$contract = $this->get_contract( $draft_id );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$this->assertSame( '2026-02-15 00:00:00', $contract->get_next_payment_gmt() );
		$cycles = Contracts::get_cycles( $draft_id );
		$this->assertCount( 1, $cycles );
		$this->assertSame( CycleStatus::BILLED, $cycles[0]->get_status() );
		$this->assertSame( $order->get_id(), $cycles[0]->get_order_id() );
		$this->assertCount( 1, Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'activated after its creation was interrupted' ) );
		$this->assertSame( [], $this->pending_resumes( $order->get_id() ), 'The resume is dropped once active.' );
		$this->assertSame( 1, count( array_keys( $this->get_history_types( $draft_id ), History::TYPE_CREATED, true ) ), 'Creation is recorded exactly once.' );
	}

	/**
	 * A creation that died after cycle 1 is activated by the resume action scheduled before
	 * the draft was written, without a second cycle.
	 */
	public function test_the_resume_action_activates_a_draft_that_has_cycle_one(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$die       = static function ( string $query ) use ( $contracts ): string {
			return 0 === strpos( $query, "UPDATE `{$contracts}`" ) && false !== strpos( $query, "'" . ContractStatus::ACTIVE . "'" ) ? '' : $query;
		};
		add_filter( 'query', $die );
		try {
			$order->update_status( OrderStatus::PROCESSING );
		} finally {
			remove_filter( 'query', $die );
		}

		$drafts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $drafts );
		$this->assertSame( ContractStatus::DRAFT, $drafts[0]->get_status() );
		$this->assertCount( 1, Contracts::get_cycles( $drafts[0]->get_id() ), 'Cut short after cycle 1.' );
		$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), 'Scheduled before the draft was written.' );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$contract = $this->get_contract( $drafts[0]->get_id() );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$this->assertSame( '2026-02-15 00:00:00', $contract->get_next_payment_gmt() );
		$this->assertSame( 15, BillingDay::read( $contract->get_id() ), 'The resume stores the billing day.' );
		$this->assertNull( $contract->get_lock_state() );
		$this->assertCount( 1, Contracts::get_cycles( $drafts[0]->get_id() ), 'No second cycle.' );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'activated after its creation was interrupted' ) );
		$this->assertSame( 1, count( array_keys( $this->get_history_types( $contract->get_id() ), History::TYPE_CREATED, true ) ), 'Creation is recorded exactly once.' );
	}

	/**
	 * Action Scheduler's async runner forwards the cookies of the request that started it, so a
	 * resume run there carries that user; the created entry is still the system's.
	 */
	public function test_a_resume_in_the_action_scheduler_queue_records_the_created_entry_as_the_system(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$die       = static function ( string $query ) use ( $contracts ): string {
			return 0 === strpos( $query, "UPDATE `{$contracts}`" ) && false !== strpos( $query, "'" . ContractStatus::ACTIVE . "'" ) ? '' : $query;
		};
		add_filter( 'query', $die );
		try {
			$order->update_status( OrderStatus::PROCESSING );
		} finally {
			remove_filter( 'query', $die );
		}
		$drafts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $drafts );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		remove_all_actions( 'action_scheduler_run_queue' );
		add_action(
			'action_scheduler_run_queue',
			static function () use ( $order ): void {
				do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
			}
		);
		do_action( 'action_scheduler_run_queue', 'Async Request' );

		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $drafts[0]->get_id() )->get_status() );
		$created = $this->get_history( $drafts[0]->get_id(), History::TYPE_CREATED );
		$this->assertCount( 1, $created );
		$this->assertSame(
			[
				'role'    => History::ROLE_SYSTEM,
				'user_id' => null,
			],
			$created[0]->get_payload()['actor']
		);
	}

	public function test_a_successful_creation_leaves_no_resume_action_and_the_action_is_a_no_op(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertSame( [], $this->pending_resumes( $order->get_id() ) );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertCount( 1, Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'activated after its creation was interrupted' ) );
	}

	/**
	 * A creation that keeps failing before the draft is written is resumed at most three times
	 * (the attempt cap), then the chain stops with one final note; a later paid status change
	 * still creates the contract and clears the count.
	 */
	public function test_a_persistently_failing_resume_stops_after_the_cap_and_a_later_success_still_works(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$fail      = static function ( string $query ) use ( $contracts ): string {
			return 0 === strpos( $query, "INSERT INTO `{$contracts}`" ) ? '' : $query;
		};
		$final     = 'still could not be created after several automatic attempts';
		add_filter( 'query', $fail );
		try {
			$order->update_status( OrderStatus::PROCESSING );
			$this->assertCount( 1, $this->pending_resumes( $order->get_id() ) );

			for ( $run = 1; $run < 3; $run++ ) {
				do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
				$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), "Rescheduled after failed run {$run}." );
			}
			do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
			$this->assertSame( [], $this->pending_resumes( $order->get_id() ), 'Not rescheduled past the cap.' );
			$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), $final ) );

			do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() ); // A stray run past the cap.
			$this->assertSame( [], $this->pending_resumes( $order->get_id() ) );
			$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), $final ), 'One final note only.' );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );

		$order->update_status( OrderStatus::COMPLETED );

		$created = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $created );
		$this->assertSame( ContractStatus::ACTIVE, $created[0]->get_status() );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ), 'A success clears the count.' );
		$this->assertSame( [], $this->pending_resumes( $order->get_id() ) );
	}

	public function test_a_failed_resume_run_followed_by_a_successful_one_clears_the_count(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );

		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$fail      = static function ( string $query ) use ( $contracts ): string {
			return 0 === strpos( $query, "INSERT INTO `{$contracts}`" ) ? '' : $query;
		};
		add_filter( 'query', $fail );
		try {
			$order->update_status( OrderStatus::PROCESSING );
			do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
		} finally {
			remove_filter( 'query', $fail );
		}
		$this->assertSame( '1', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ) );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$created = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $created );
		$this->assertSame( ContractStatus::ACTIVE, $created[0]->get_status() );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ) );
		$this->assertSame( [], $this->pending_resumes( $order->get_id() ) );
	}

	/**
	 * A draft whose activation keeps failing is resumed again after each failed run (the run
	 * that fired is consumed, as Action Scheduler would), until the cap stops it with a note.
	 */
	public function test_a_draft_whose_activation_keeps_failing_is_rescheduled_until_the_cap(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$args = [ 'order_id' => $order->get_id() ];

		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$fail      = static function ( string $query ) use ( $contracts ): string {
			return 0 === strpos( $query, "UPDATE `{$contracts}`" ) && false !== strpos( $query, "'" . ContractStatus::ACTIVE . "'" ) ? '' : $query;
		};
		add_filter( 'query', $fail );
		try {
			$order->update_status( OrderStatus::PROCESSING );
			$drafts = Contracts::find_by_origin_order( $order->get_id() );
			$this->assertSame( ContractStatus::DRAFT, $drafts[0]->get_status(), 'Cut short at activation.' );

			for ( $run = 1; $run < 3; $run++ ) {
				ScheduledActions::unschedule( 'woocommerce_subscriptions_lite_resume_checkout', $args );
				do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
				$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), "Rescheduled after failed run {$run}." );
			}
			ScheduledActions::unschedule( 'woocommerce_subscriptions_lite_resume_checkout', $args );
			do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertSame( [], $this->pending_resumes( $order->get_id() ), 'Not rescheduled past the cap.' );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'still could not be created after several automatic attempts' ) );
		$this->assertSame( ContractStatus::DRAFT, $this->get_contract( $drafts[0]->get_id() )->get_status() );
	}

	public function test_the_resume_leaves_a_cancelled_draft_alone(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$created  = Contracts::create(
			[
				'extension_slug'  => Package::EXTENSION_SLUG,
				'creation_key'    => 'order:' . $order->get_id(),
				'status'          => ContractStatus::DRAFT,
				'customer_id'     => $customer_id,
				'currency'        => 'USD',
				'selling_plan_id' => $plan->get_id(),
				'origin_order_id' => $order->get_id(),
				'billing_total'   => '19.99',
			],
			[ 'operation' => ContractCreationHandler::OPERATION ]
		);
		$draft_id = $created['contract']->get_id();
		Contracts::update(
			$draft_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'status'         => ContractStatus::CANCELLED,
			],
			$created['lock']
		);
		$created['lock']->release();

		$order->update_status( OrderStatus::PROCESSING );
		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract( $draft_id )->get_status() );
		$this->assertSame( [], Contracts::get_cycles( $draft_id ) );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'activated after its creation was interrupted' ) );
		$this->assertSame( [], $this->pending_resumes( $order->get_id() ) );
		$this->assertCount( 1, Contracts::find_by_origin_order( $order->get_id() ), 'No second contract.' );
	}

	/**
	 * Leave a Lite draft for a paid order whose creation was cut short at one write.
	 *
	 * @param WC_Order    $order The order, stamped with its plan.
	 * @param string|null $write Regex of the write that fails; the activation by default.
	 * @param int         $skip  Matching writes to let through first.
	 * @return int The draft id.
	 */
	private function leave_draft( WC_Order $order, ?string $write = null, int $skip = 0 ): int {
		$this->fail_next_query( $write ?? self::activation(), $skip );
		$order->update_status( OrderStatus::PROCESSING );
		$drafts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $drafts );
		$this->assertSame( ContractStatus::DRAFT, $drafts[0]->get_status() );

		return $drafts[0]->get_id();
	}

	/**
	 * Regex for a write to the contract that sets `$text`.
	 *
	 * @param string $text Column or value in the statement.
	 */
	private static function contract_update( string $text ): string {
		return '/^UPDATE `?' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . '`? .*' . preg_quote( $text, '/' ) . '/s';
	}

	/**
	 * Regex for the contract's activation.
	 */
	private static function activation(): string {
		return self::contract_update( "'" . ContractStatus::ACTIVE . "'" );
	}

	/**
	 * The writes after the draft, in order.
	 *
	 * @return array<string, array{0: string, 1: int, 2: bool, 3: int}> Regex, matches to let through,
	 *                                                                  whether the draft has its terms, its cycles.
	 */
	public function provide_creation_writes(): array {
		return [
			'the plan snapshot'  => [ self::snapshot_insert(), 0, false, 0 ],
			'its link'           => [ self::contract_update( 'plan_snapshot_id' ), 0, false, 0 ],
			'the items snapshot' => [ self::snapshot_insert(), 1, true, 0 ],
			'cycle 1'            => [ self::insert_into( SchemaInstaller::TABLE_CYCLES ), 0, true, 0 ],
			'the billing day'    => [ self::insert_into( SchemaInstaller::TABLE_CONTRACT_META ), 1, true, 1 ],
			'the activation'     => [ self::activation(), 0, true, 1 ],
		];
	}

	/**
	 * The plan is deleted and cannot be read, so every run works from the saved terms alone.
	 *
	 * @dataProvider provide_creation_writes
	 *
	 * @param string $write     Regex of the write that fails.
	 * @param int    $skip      Matching writes to let through first.
	 * @param bool   $has_terms Whether the draft is left with its terms.
	 * @param int    $cycles    How many cycles the draft is left with.
	 */
	public function test_a_creation_cut_short_at_any_write_is_completed_by_the_resume( string $write, int $skip, bool $has_terms, int $cycles ): void {
		$plan  = $this->make_plan( 'month' );
		$order = $this->create_subscription_order( $this->create_customer() );
		$this->check_out( $order, $plan );
		$this->change_plan( $plan->get_id(), 'deleted' );
		$this->fail_every_query( self::plan_read() );

		$draft_id = $this->leave_draft( $order, $write, $skip );
		$this->assertSame( $has_terms, null !== $this->get_contract( $draft_id )->get_plan_snapshot() );
		$this->assertCount( $cycles, Contracts::get_cycles( $draft_id ) );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assert_created_on_monthly_terms( $order, $plan );
		$contract = $this->get_contract( $draft_id );
		$billed   = Contracts::get_cycles( $draft_id );
		$items    = Contracts::get_snapshots( $draft_id, [ 'type' => SnapshotType::ITEMS ] );
		$this->assertCount( 1, $billed );
		$this->assertCount( 1, $items );
		$this->assertSame( $contract->get_plan_snapshot()->get_id(), $billed[0]->get_plan_snapshot_id() );
		$this->assertSame( $items[0]->get_id(), $billed[0]->get_items_snapshot_id() );
		$this->assertSame( 15, BillingDay::read( $draft_id ) );
	}

	public function test_a_draft_without_usable_terms_is_a_failed_resume_until_the_cap(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$draft_id = $this->leave_draft( $order, self::snapshot_insert() );
		$this->break_saved_terms( $order, $plan );
		$this->capture_log();
		// Only the run's own reschedule may satisfy the pending check below.
		ScheduledActions::unschedule( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order->get_id() ] );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertSame( ContractStatus::DRAFT, $this->get_contract( $draft_id )->get_status() );
		$this->assertTrue( $this->has_logged( 'no valid saved billing terms' ) );
		$this->assertSame( '1', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ), 'Counted as a failed run.' );
		$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), 'Resumed again later.' );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertSame( [], $this->pending_resumes( $order->get_id() ), 'Not rescheduled past the cap.' );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'still could not be created after several automatic attempts' ) );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'activated after its creation was interrupted' ) );
	}

	public function test_a_draft_is_resumed_with_its_own_plan_when_the_order_no_longer_resolves_to_one(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$draft_id = $this->leave_draft( $order );
		$plain    = new WC_Product_Simple();
		$plain->set_regular_price( '5' );
		$plain->save();
		$order->add_product( $plain, 1 );
		$order->save();

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $draft_id )->get_status(), 'A mixed cart now, yet the draft resumes.' );
		$this->assertSame( $plan->get_id(), $this->get_contract( $draft_id )->get_selling_plan_id() );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'activated after its creation was interrupted' ) );
	}

	/**
	 * A resume whose activation write is refused because another operation took the draft's
	 * lock meanwhile (forced by a query filter that hands the lock row to a `renewal` holder
	 * just before the write) is not a failed run: the refusal is logged and the resume rescheduled.
	 */
	public function test_a_resume_refused_mid_flow_is_rescheduled_without_counting_a_failure(): void {
		global $wpdb;

		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$draft_id = $this->leave_draft( $order );
		ScheduledActions::unschedule( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order->get_id() ] );
		$contracts = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$taken     = 0;
		$take_lock = static function ( string $query ) use ( $contracts, $draft_id, &$taken, $wpdb ): string {
			if ( 0 !== $taken || 1 !== preg_match( "/^UPDATE `?{$contracts}`? /", $query ) || false === strpos( $query, "'" . ContractStatus::ACTIVE . "'" ) ) {
				return $query;
			}
			++$taken;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$contracts} SET lock_token = %s, lock_operation = 'renewal', locked_until_gmt = DATE_ADD( UTC_TIMESTAMP(), INTERVAL 10 MINUTE ) WHERE id = %d", str_repeat( 'f', 32 ), $draft_id ) );

			return $query;
		};
		$this->capture_log();
		add_filter( 'query', $take_lock );
		try {
			do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
		} finally {
			remove_filter( 'query', $take_lock );
		}

		$this->assertSame( 1, $taken, 'The filter handed the lock over.' );
		$this->assertSame( ContractStatus::DRAFT, $this->get_contract( $draft_id )->get_status() );
		$this->assertTrue( $this->has_logged( sprintf( 'a write to contract %d was refused mid-flow; another operation (renewal)', $draft_id ) ) );
		$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), 'Resumed again later.' );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ), 'Not counted as a failed run.' );
	}

	/**
	 * Regex for the order's contract lookup (`Contracts::find_by_origin_order()`).
	 */
	private static function origin_order_read(): string {
		return '/' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . '`? WHERE origin_order_id/';
	}

	public function test_a_failed_read_on_the_paid_transition_schedules_a_resume_without_a_deferral(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$this->capture_log();

		$this->fail_next_query( self::origin_order_read() );
		$order->update_status( OrderStatus::PROCESSING ); // Must not throw out of the hook.

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertTrue( $this->has_logged( sprintf( 'failed to read the subscription data of order %d', $order->get_id() ) ) );
		$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), 'Resumed later.' );
		$this->assertSame( '', $this->deferral_reason( $order ), 'A read failure is transient: no deferral.' );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'Error during status transition' ), 'Nothing escaped the hook.' );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ), 'The hook path counts no attempt.' );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$created = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $created, 'The resume creates the contract once the read works.' );
		$this->assertSame( ContractStatus::ACTIVE, $created[0]->get_status() );
		$this->assertSame( [], $this->pending_resumes( $order->get_id() ) );
	}

	public function test_a_failed_read_whose_resume_cannot_be_scheduled_notes_the_order_for_attention(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$this->capture_log();
		add_filter( 'pre_as_schedule_single_action', '__return_zero' ); // Action Scheduler cannot store it.

		$this->fail_next_query( self::origin_order_read() );
		$order->update_status( OrderStatus::PROCESSING );

		$this->assertSame( [], $this->pending_resumes( $order->get_id() ) );
		$this->assertTrue( $this->has_logged( sprintf( 'could not schedule the resume of order %d', $order->get_id() ) ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'no automatic retry could be scheduled. This order needs attention.' ) );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'retried automatically' ), 'No retry is promised.' );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	/**
	 * Mark the order paid while its contract lookup fails, so the paid transition creates nothing, and
	 * drop the resume it scheduled: only a resume run's own reschedule is pending afterwards.
	 *
	 * @param WC_Order $order The stamped order.
	 */
	private function pay_with_a_failed_read( WC_Order $order ): void {
		$this->fail_next_query( self::origin_order_read() );
		$order->update_status( OrderStatus::PROCESSING );
		ScheduledActions::unschedule( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order->get_id() ] );
		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
	}

	public function test_a_failed_read_on_the_resume_counts_the_attempt_and_schedules_the_next(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$this->pay_with_a_failed_read( $order );

		$this->fail_next_query( self::origin_order_read() );
		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertSame( '1', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ), 'Counted as a failed run.' );
		$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), 'Resumed again later.' );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_a_read_that_keeps_failing_on_the_resume_stops_at_the_cap(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$this->pay_with_a_failed_read( $order );

		for ( $run = 1; $run <= 3; $run++ ) {
			$this->fail_next_query( self::origin_order_read() );
			do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );
		}

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertSame( [], $this->pending_resumes( $order->get_id() ), 'Not rescheduled past the cap.' );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'still could not be created after several automatic attempts' ) );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_a_failed_snapshot_write_while_resuming_a_draft_is_a_failed_resume(): void {
		$customer_id = $this->create_customer();
		$plan        = $this->make_plan();
		$order       = $this->create_subscription_order( $customer_id );
		$this->apply_and_stamp( $order, $plan );
		$draft_id = $this->leave_draft( $order, self::snapshot_insert() );
		ScheduledActions::unschedule( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order->get_id() ] );
		$this->capture_log();

		$this->fail_next_query( self::snapshot_insert() );
		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertSame( ContractStatus::DRAFT, $this->get_contract( $draft_id )->get_status() );
		$this->assertTrue( $this->has_logged( sprintf( 'failed to resume draft contract %d of order %d', $draft_id, $order->get_id() ) ) );
		$this->assertSame( '1', (string) wc_get_order( $order->get_id() )->get_meta( '_wcsl_resume_attempts' ), 'Counted as a failed run.' );
		$this->assertCount( 1, $this->pending_resumes( $order->get_id() ), 'Resumed again later.' );

		do_action( 'woocommerce_subscriptions_lite_resume_checkout', $order->get_id() );

		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $draft_id )->get_status() );
	}
}
