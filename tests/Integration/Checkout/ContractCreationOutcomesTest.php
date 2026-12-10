<?php
/**
 * Integration tests for ContractCreationHandler: recurring money facts of taxed,
 * discounted and multi-line orders, an activation write that fails, a contract
 * insert that fails (noted, resumed automatically), a contract field the engine
 * refuses (deferred), and saved billing terms that do not parse.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product_Simple;
use WC_Tax;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler
 */
final class ContractCreationOutcomesTest extends LiteIntegrationTestCase {

	/**
	 * Add a product line with explicit subtotal, total and tax.
	 *
	 * @param WC_Order $order    The order.
	 * @param string   $subtotal Line subtotal (before discounts).
	 * @param string   $total    Line total (after discounts).
	 * @param string   $tax      Line tax on the total.
	 */
	private function add_line( WC_Order $order, string $subtotal, string $total, string $tax = '0' ): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Coffee' );
		$product->set_regular_price( $subtotal );
		$product->save();

		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( $subtotal );
		$item->set_total( $total );
		$item->set_taxes(
			[
				'subtotal' => [ 1 => $tax ],
				'total'    => [ 1 => $tax ],
			]
		);
		$order->add_item( $item );
	}

	/**
	 * A USD order with shipping, built from explicit line amounts.
	 *
	 * @param string $shipping     Shipping total.
	 * @param string $shipping_tax Shipping tax.
	 */
	private function new_order( string $shipping = '0', string $shipping_tax = '0' ): WC_Order {
		$order = wc_create_order( [ 'customer_id' => $this->create_customer() ] );
		$order->set_currency( 'USD' );
		$order->set_payment_method( 'dummy' );
		$order->set_date_paid( '2026-01-15 00:00:00' );

		$line = new WC_Order_Item_Shipping();
		$line->set_method_title( 'Flat rate' );
		$line->set_total( $shipping );
		$line->set_taxes( [ 'total' => [ 1 => $shipping_tax ] ] );
		$order->add_item( $line );
		$order->set_shipping_total( $shipping );
		$order->set_shipping_tax( $shipping_tax );

		return $order;
	}

	/**
	 * Add a fee with explicit total and tax.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $total Fee total.
	 * @param string   $tax   Fee tax.
	 */
	private function add_fee( WC_Order $order, string $total, string $tax ): void {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Handling' );
		$fee->set_total( $total );
		$fee->set_taxes( [ 'total' => [ 1 => $tax ] ] );
		$order->add_item( $fee );
	}

	/**
	 * Set the order's own discount, cart tax and total from its items, as checkout stores them.
	 *
	 * @param WC_Order    $order The order.
	 * @param string|null $total Order total, when it is not the sum of the rounded items.
	 */
	private function set_totals( WC_Order $order, ?string $total ): void {
		$items    = 0.0;
		$tax      = 0.0;
		$discount = 0.0;
		foreach ( $order->get_items( [ 'line_item', 'fee' ] ) as $item ) {
			$items += (float) $item->get_total();
			$tax   += (float) $item->get_total_tax();
			if ( $item instanceof WC_Order_Item_Product ) {
				$discount += (float) $item->get_subtotal() - (float) $item->get_total();
			}
		}

		$order->set_discount_total( (string) $discount );
		$order->set_cart_tax( (string) $tax );
		$order->set_total( $total ?? (string) ( $items + $tax + (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() ) );
	}

	/**
	 * Run the checkout mapping and read the contract back.
	 *
	 * @param WC_Order    $order The order, saved by this call.
	 * @param string|null $total Order total, when it is not the sum of the rounded items.
	 */
	private function create( WC_Order $order, ?string $total = null ): ContractView {
		$this->set_totals( $order, $total );
		$order->save();
		$plan = $this->make_plan();
		$this->stamp_plan( $order, $plan );

		$created = ( new ContractCreationHandler() )->create_contract( $order, PlanSnapshot::from_plan( $plan ) );
		$this->assertInstanceOf( ContractView::class, $created );

		// Written under the checkout lock, so the returned view still shows it; a fresh read
		// after the release does not, and otherwise matches.
		$this->assertSame( ContractCreationHandler::OPERATION, $created->get_lock_state()['operation'] ?? null );
		$view = Contracts::get( $created->get_id() );
		$this->assertNull( $view->get_lock_state() );
		$this->assertSame( $this->get_unlocked_fields( $view ), $this->get_unlocked_fields( $created ), 'The returned view matches a fresh read.' );

		return $view;
	}

	/**
	 * Every public getter of the view except the lock state, by method name; a snapshot as its id.
	 *
	 * @param ContractView $view The view.
	 * @return array<string, mixed>
	 */
	private function get_unlocked_fields( ContractView $view ): array {
		$fields = [];
		foreach ( get_class_methods( $view ) as $method ) {
			if ( 0 === strpos( $method, 'get_' ) && 'get_lock_state' !== $method ) {
				$value             = $view->$method();
				$fields[ $method ] = $value instanceof SnapshotView ? $value->get_id() : $value;
			}
		}

		return $fields;
	}

	public function test_a_taxed_discounted_order_records_its_recurring_money(): void {
		$order = $this->new_order( '5', '0.5' );
		$this->add_line( $order, '40', '36', '3.6' );

		$view = $this->create( $order );

		$this->assertSame( '45.10000000', $view->get_billing_total() );
		$this->assertSame( '45.10', $order->get_total() );
		$this->assertSame( '4.10000000', $view->get_tax_total(), 'Line tax and shipping tax.' );
		$this->assertSame( '4.00000000', $view->get_discount_total(), 'Without tax.' );
		$this->assertSame( '5.00000000', $view->get_shipping_total(), 'Without tax.' );
	}

	public function test_a_coupon_on_tax_inclusive_prices_renews_at_the_order_total(): void {
		$this->enable_tax_inclusive_prices( '21.0000' );
		$order   = $this->create_subscription_order( $this->create_customer(), [ 'price' => '9.99' ] );
		$product = new WC_Product_Simple();
		$product->set_regular_price( '4.99' );
		$product->save();
		$order->add_product( $product, 3 );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'ten-percent' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '10' );
		$coupon->save();
		$order->apply_coupon( 'ten-percent' );
		$order->calculate_totals();
		$plan = $this->make_plan();
		$this->stamp_plan( $order, $plan );

		$view = ( new ContractCreationHandler() )->create_contract( $order, PlanSnapshot::from_plan( $plan ) );

		$this->assertInstanceOf( ContractView::class, $view );
		$this->assertGreaterThan( 0, (float) $order->get_discount_tax() );
		$this->assertEqualsWithDelta( (float) $order->get_total(), (float) $view->get_billing_total(), 0.00000001 );
		$this->assertEqualsWithDelta( (float) $order->get_discount_total(), (float) $view->get_discount_total(), 0.00000001, 'Without tax.' );
		$this->assertEqualsWithDelta( (float) $order->get_total_tax(), (float) $view->get_tax_total(), 0.00000001 );
	}

	public function test_the_billing_total_adds_up_the_lines_when_the_order_total_differs_by_a_cent(): void {
		$order = $this->new_order();
		$this->add_line( $order, '4.13', '4.13', '0.86' );
		$this->add_line( $order, '4.13', '4.13', '0.86' );

		$view = $this->create( $order, '9.99' );

		$this->assertSame( '9.98000000', $view->get_billing_total(), 'The lines and their tax, not the 9.99 order total.' );
	}

	public function test_a_taxed_fee_is_in_neither_the_billing_total_nor_the_tax(): void {
		$order = $this->new_order( '5', '0.5' );
		$this->add_line( $order, '20', '20', '2' );
		$this->add_fee( $order, '3', '0.3' );

		$view = $this->create( $order );

		$this->assertSame( '30.80', $order->get_total() );
		$this->assertSame( '27.50000000', $view->get_billing_total() );
		$this->assertSame( '2.50000000', $view->get_tax_total() );

		$cycles    = Contracts::get_cycles( $view->get_id() );
		$snapshots = Contracts::get_snapshots( $view->get_id(), [ 'type' => SnapshotType::ITEMS ] );
		$this->assertCount( 1, $cycles );
		$this->assertCount( 1, $snapshots );
		$this->assertSame( $snapshots[0]->get_id(), $cycles[0]->get_items_snapshot_id() );
		$this->assertSame( '27.50000000', $cycles[0]->get_expected_total(), 'The cycle has the recurring total.' );
		$this->assertSame( '27.50000000', $snapshots[0]->get_payload()['billing_total'] );
	}

	public function test_a_fee_taxed_at_subtotal_leaves_a_billing_total_in_the_store_decimals(): void {
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		$order = $this->new_order();
		$this->add_line( $order, '20', '20', '1.65' );
		$this->add_fee( $order, '3', '0.2475' );

		$view = $this->create( $order, '24.90' );

		$this->assertSame( '21.65000000', $view->get_billing_total() );
	}

	public function test_a_multi_line_order_sums_every_plan_line(): void {
		$order = $this->new_order( '2' );
		$this->add_line( $order, '10', '10', '1' );
		$this->add_line( $order, '15', '12', '1.2' );

		$view = $this->create( $order );

		$this->assertSame( '26.20000000', $view->get_billing_total() );
		$this->assertSame( '2.20000000', $view->get_tax_total() );
		$this->assertSame( '3.00000000', $view->get_discount_total() );
		$this->assertCount( 2, (array) $view->get_items() );
	}

	public function test_a_failed_activation_leaves_a_noted_draft(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id );
		$order->set_status( 'processing' );
		$order->save();

		$plan = $this->make_plan();
		$this->stamp_plan( $order, $plan );
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				( new ApplicabilityStore() )->set( $item->get_product_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
			}
		}

		// Fail only the activation write (the one contract UPDATE that sets the next payment).
		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$break = static function ( string $query ) use ( $table ): string {
			$activation = 0 === strpos( ltrim( $query ), "UPDATE `{$table}`" ) && false !== strpos( $query, 'next_payment_gmt' );
			return $activation ? 'SELECT broken syntax (' : $query;
		};
		add_filter( 'query', $break );

		try {
			( new ContractCreationHandler() )->create_contracts_for_order( $order->get_id() );
		} finally {
			remove_filter( 'query', $break );
		}

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );
		$draft = $contracts[0];
		$this->assertSame( ContractStatus::DRAFT, $draft->get_status() );
		$this->assertNull( $draft->get_next_payment_gmt() );
		$this->assertCount( 1, Contracts::get_cycles( (int) $draft->get_id() ) );

		$notes = array_map(
			static fn ( $note ): string => (string) $note->content,
			wc_get_order_notes( [ 'order_id' => $order->get_id() ] )
		);
		$this->assertNotEmpty(
			array_filter( $notes, static fn ( string $note ): bool => false !== strpos( $note, '#' . $draft->get_id() ) ),
			'An order note names the draft.'
		);
		$this->assertSame( '', $this->deferral_reason( $order ), 'The draft, not a deferral flag, holds the retries.' );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'creation_failed' ) );
	}

	public function test_an_unparseable_plan_billing_payload_defers_the_order(): void {
		$order = $this->create_subscription_order( $this->create_customer() );
		$order->set_status( 'processing' );
		$order->save();

		// A digit-string interval: the strict billing parser refuses it, so the terms
		// saved on the line cannot be billed.
		$plan = $this->make_unvalidated_plan(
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
		$this->stamp_plan( $order, $plan );
		$this->make_lines_applicable( $order );

		( new ContractCreationHandler() )->create_contracts_for_order( $order->get_id() );

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertSame( ContractCreationHandler::REASON_PLAN_UNAVAILABLE, $this->deferral_reason( $order ), 'A line whose saved terms cannot be billed defers the order.' );
		$this->assertNotEmpty( $this->get_order_notes_containing( $order->get_id(), 'plan_unavailable' ), 'An order note records the deferral.' );
	}

	public function test_a_failed_contract_insert_is_noted_and_retried(): void {
		global $wpdb;

		$order = $this->create_subscription_order( $this->create_customer() );
		$this->stamp_plan( $order, $this->make_plan() );
		$this->make_lines_applicable( $order );

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$break = static function ( string $query ) use ( $table ): string {
			return 0 === strpos( ltrim( $query ), "INSERT INTO `{$table}`" ) ? 'SELECT broken syntax (' : $query;
		};
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );

		try {
			$order->update_status( 'processing' ); // Fires the bootstrap-bound handler.
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break );
		}

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ), 'The insert failed, so no contract exists.' );
		$this->assertSame( '', $this->deferral_reason( $order ), 'A database failure may be transient, so nothing blocks a retry.' );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'creation_failed' ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'It will be retried automatically.' ), 'The merchant can see the failure.' );
		$pending = $this->get_pending_actions( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order->get_id() ] );
		$this->assertCount( 1, $pending, 'The resume scheduled before the insert survives its failure.' );

		// The next paid transition retries and, with the database back, creates the contract.
		$order->update_status( 'completed' );

		$this->assertCount( 1, Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertSame( '', $this->deferral_reason( $order ) );
	}

	public function test_a_failed_contract_insert_with_no_resume_scheduled_notes_the_order_for_attention(): void {
		global $wpdb;

		$order = $this->create_subscription_order( $this->create_customer() );
		$this->stamp_plan( $order, $this->make_plan() );
		$this->make_lines_applicable( $order );
		$this->capture_log();
		add_filter( 'pre_as_schedule_single_action', '__return_zero' ); // Action Scheduler cannot store it.

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		$break = static function ( string $query ) use ( $table ): string {
			return 0 === strpos( ltrim( $query ), "INSERT INTO `{$table}`" ) ? 'SELECT broken syntax (' : $query;
		};
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( true );

		try {
			$order->update_status( 'processing' );
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'query', $break );
		}

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertSame( [], $this->get_pending_actions( 'woocommerce_subscriptions_lite_resume_checkout', [ 'order_id' => $order->get_id() ] ) );
		$this->assertTrue( $this->has_logged( sprintf( 'no resume is pending for order %d', $order->get_id() ) ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'This order needs attention.' ) );
		$this->assertSame( [], $this->get_order_notes_containing( $order->get_id(), 'retried automatically' ), 'No retry is promised.' );
	}

	public function test_a_refused_contract_field_defers_the_order_and_is_not_retried(): void {
		$order = $this->create_subscription_order( $this->create_customer() );
		$order->set_status( 'processing' );
		$order->save();

		$this->stamp_plan( $order, $this->make_plan() );
		$this->make_lines_applicable( $order );

		// The engine refuses a lowercase currency code: the same order fails the same way on every retry.
		$lowercase = static fn (): string => 'usd';
		add_filter( 'woocommerce_order_get_currency', $lowercase );

		try {
			( new ContractCreationHandler() )->create_contracts_for_order( $order->get_id() );
			( new ContractCreationHandler() )->create_contracts_for_order( $order->get_id() );
		} finally {
			remove_filter( 'woocommerce_order_get_currency', $lowercase );
		}

		$this->assertSame( [], Contracts::find_by_origin_order( $order->get_id() ) );
		$this->assertSame( ContractCreationHandler::REASON_CREATION_FAILED, $this->deferral_reason( $order ) );
		$this->assertCount( 1, $this->get_order_notes_containing( $order->get_id(), 'creation_failed' ), 'The deferral flag stops the retry.' );
	}

	/**
	 * Charge tax at `$rate` percent everywhere, included in product prices.
	 *
	 * @param string $rate Tax rate.
	 */
	private function enable_tax_inclusive_prices( string $rate ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => $rate,
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			]
		);
	}

	/**
	 * Make every product line's product accept every Lite plan.
	 *
	 * @param WC_Order $order The order.
	 */
	private function make_lines_applicable( WC_Order $order ): void {
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				( new ApplicabilityStore() )->set( $item->get_product_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
			}
		}
	}
}
