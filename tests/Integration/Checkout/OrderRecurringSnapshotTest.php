<?php
/**
 * Integration tests for the recurring amounts checkout saves on the order, up to the subscription.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsLite\Orders\OrderUtil;
use Automattic\WooCommerce\SubscriptionsLite\Orders\RecurringSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Support\SubscriptionCart;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderRecurringSnapshot
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Orders\RecurringSnapshot
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler
 */
final class OrderRecurringSnapshotTest extends LiteIntegrationTestCase {

	use SubscriptionCart;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_cart();
		// WordPress redirects and starts output buffers on this hook, so only Lite's handlers run.
		remove_all_actions( 'template_redirect' );
		// A new REST server hooks the Store API payment handler, which the last test's tear-down removed.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	public function tear_down(): void {
		$this->tear_down_cart();
		parent::tear_down();
	}

	/**
	 * Check out the current cart.
	 *
	 * @param bool $is_block Whether to use block checkout.
	 * @return array<string, mixed> The response.
	 */
	private function check_out( bool $is_block ): array {
		return $is_block ? (array) $this->place_store_api_order( 'cod' )->get_data() : $this->submit_classic_checkout();
	}

	/**
	 * The customer's only order.
	 */
	private function get_only_order(): WC_Order {
		$orders = wc_get_orders( [ 'customer_id' => get_current_user_id() ] );
		$this->assertCount( 1, $orders );

		return $orders[0];
	}

	/**
	 * The customer's only subscription.
	 */
	private function get_only_contract(): ContractView {
		$contracts = Contracts::list_for_customer( get_current_user_id() );
		$this->assertCount( 1, $contracts );

		return $this->get_contract( $contracts[0]->get_id() );
	}

	/**
	 * What an order's own lines and shipping renew for.
	 *
	 * @param WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	private static function get_order_amounts( WC_Order $order ): array {
		return RecurringTotals::from_order( $order )->to_array()
			+ [ 'items' => OrderUtil::get_contract_items( OrderUtil::get_items_with_plan( $order ) ) ];
	}

	/**
	 * Assert that a subscription has these totals and items.
	 *
	 * @param array<string, mixed> $amounts  Amounts, as in the snapshot's payload.
	 * @param ContractView         $contract The subscription.
	 */
	private function assert_contract_amounts( array $amounts, ContractView $contract ): void {
		$this->assertSame( (float) $amounts['billing_total'], (float) $contract->get_billing_total() );
		$this->assertSame( (float) $amounts['discount_total'], (float) $contract->get_discount_total() );
		$this->assertSame( (float) $amounts['shipping_total'], (float) $contract->get_shipping_total() );
		$this->assertSame( (float) $amounts['tax_total'], (float) $contract->get_tax_total() );

		$items = (array) $contract->get_items();
		$this->assertCount( count( $amounts['items'] ), $items );
		foreach ( $amounts['items'] as $index => $item ) {
			$this->assertSame( $item['item_name'], $items[ $index ]['item_name'] );
			$this->assertSame( $item['product_id'], (int) $items[ $index ]['product_id'] );
			$this->assertSame( $item['variation_id'], (int) $items[ $index ]['variation_id'] );
			$this->assertEquals( $item['taxes'], $items[ $index ]['taxes'] );
			foreach ( [ 'quantity', 'subtotal', 'total' ] as $field ) {
				$this->assertSame( (float) $item[ $field ], (float) $items[ $index ][ $field ], $field );
			}
		}
	}

	/**
	 * Both checkouts, with prices entered with and without tax.
	 *
	 * @return array<string, array{0: bool, 1: string, 2: string}> Whether block checkout, prices include tax, expected renewal.
	 */
	public function provide_checkouts(): array {
		return [
			// 3 x 30 at 10% plan discount and 10% coupon is 72.90, plus 5.55 shipping, plus 10%.
			'classic, prices without tax' => [ false, 'no', '86.30' ],
			'block, prices without tax'   => [ true, 'no', '86.30' ],
			// 72.90 with tax, plus 5.55 shipping and its 10%.
			'classic, prices with tax'    => [ false, 'yes', '79.01' ],
			'block, prices with tax'      => [ true, 'yes', '79.01' ],
		];
	}

	/**
	 * @dataProvider provide_checkouts
	 *
	 * @param bool   $is_block           Whether to use block checkout.
	 * @param string $prices_include_tax `yes` or `no`.
	 * @param string $renewal            Expected renewal total.
	 */
	public function test_without_other_plugins_the_subscription_renews_for_the_order_s_amounts( bool $is_block, string $prices_include_tax, string $renewal ): void {
		$this->enable_taxes();
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );
		$this->add_flat_rate( '5.55' );
		[ $parent_id, $variation_id ] = $this->make_variable_product();
		$this->add_to_cart( $parent_id, $this->make_policy_plan( 'percentage', 10.0 ), 3, $variation_id );
		$this->apply_coupon( '10' );

		$response = $this->check_out( $is_block );

		$order = $this->get_only_order();
		$saved = $order->get_meta( RecurringSnapshot::ORDER_META_KEY );
		$this->assertIsArray( $saved, (string) wp_json_encode( $response ) );
		$this->assertSame( RecurringSnapshot::SCHEMA_VERSION, $saved['schema_version'] );
		$this->assertSame( self::get_order_amounts( $order ), $saved['payload'] );
		$this->assertSame( $renewal, $saved['payload']['billing_total'] );
		$this->assertSame( (float) $renewal, (float) $order->get_total() );
		$this->assertSame( $variation_id, $saved['payload']['items'][0]['variation_id'] );
		$this->assert_contract_amounts( $saved['payload'], $this->get_only_contract() );
	}

	/**
	 * Both checkouts.
	 *
	 * @return array<string, array{0: bool}> Whether block checkout.
	 */
	public function provide_checkout_types(): array {
		return [
			'classic' => [ false ],
			'block'   => [ true ],
		];
	}

	/**
	 * @dataProvider provide_checkout_types
	 *
	 * @param bool $is_block Whether to use block checkout.
	 */
	public function test_an_extension_s_renewal_amounts_reach_the_subscription_and_not_the_first_order( bool $is_block ): void {
		$this->enable_taxes();
		$this->add_flat_rate( '5' );
		$this->set_renewal_price( '30.00' );
		$this->set_renewal_shipping_cost( '3' );
		add_filter(
			'woocommerce_cart_totals_get_item_tax_rates',
			static function ( $rates, $item, $cart ) {
				return isset( $cart->recurring_cart_key ) ? [] : $rates;
			},
			10,
			3
		);
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan(), 2 );

		$this->check_out( $is_block );

		$order = $this->get_only_order();
		$this->assertSame( 49.5, (float) $order->get_total(), '40 + 5 with 10% tax.' );
		$contract = $this->get_only_contract();
		$this->assertSame( 63.0, (float) $contract->get_billing_total(), '60 + 3 without tax.' );
		$this->assertSame( 3.0, (float) $contract->get_shipping_total() );
		$this->assertSame( 0.0, (float) $contract->get_tax_total() );
		$items = (array) $contract->get_items();
		$this->assertSame( 60.0, (float) $items[0]['total'] );
		$this->assertSame( 'Coffee Box', $items[0]['item_name'] );

		$cycles = Contracts::get_cycles( $contract->get_id() );
		$this->assertCount( 1, $cycles );
		$this->assertSame( 49.5, (float) $cycles[0]->get_expected_total(), 'Payment 1 is the first order.' );
		$billed = Contracts::get_snapshots( $contract->get_id(), [ 'type' => SnapshotType::ITEMS ] );
		$this->assertCount( 1, $billed );
		$this->assertSame( 49.5, (float) $billed[0]->get_payload()['billing_total'] );
		$this->assertSame( 40.0, (float) $billed[0]->get_payload()['items'][0]['total'] );
	}

	public function test_the_first_renewal_bills_the_saved_amounts(): void {
		$this->set_renewal_price( '30.00' );
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$this->make_virtual( $product_id );
		$this->add_to_cart( $product_id, $this->make_plan() );
		$this->check_out( false );
		$contract = $this->get_only_contract();

		$this->run_due_dispatch( ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->modify( '+40 days' ) );

		$cycles = Contracts::get_cycles( $contract->get_id() );
		$totals = [];
		foreach ( $cycles as $cycle ) {
			$this->assertInstanceOf( CycleView::class, $cycle );
			$totals[ $cycle->get_count() ] = [ (float) $cycle->get_expected_total(), (float) wc_get_order( $cycle->get_order_id() )->get_total() ];
		}
		ksort( $totals );
		$this->assertSame(
			[
				1 => [ 20.0, 20.0 ],
				2 => [ 30.0, 30.0 ],
			],
			$totals
		);
	}

	/**
	 * @dataProvider provide_checkout_types
	 *
	 * @param bool $is_block Whether to use block checkout.
	 */
	public function test_a_retried_checkout_replaces_the_saved_amounts( bool $is_block ): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$declined = false;
		add_action(
			$is_block ? 'woocommerce_store_api_checkout_order_processed' : 'woocommerce_checkout_order_processed',
			static function ( $order ) use ( &$declined ): void {
				if ( ! $declined ) {
					$declined = true;
					if ( is_int( $order ) ) {
						WC()->session->set( 'order_awaiting_payment', $order );
					}
					throw new Exception( 'Declined.' );
				}
			}
		);
		$this->check_out( $is_block );
		$this->assertTrue( $declined );
		$orders = wc_get_orders(
			[
				'limit'  => -1,
				'status' => [ 'pending', 'checkout-draft' ],
			]
		);
		$this->assertCount( 1, $orders );
		$this->assertSame( '20.00', $orders[0]->get_meta( RecurringSnapshot::ORDER_META_KEY )['payload']['billing_total'] );
		wc_clear_notices();

		$this->set_renewal_price( '30.00' );
		$this->check_out( $is_block );

		$order = wc_get_order( $orders[0]->get_id() );
		$this->assertCount( 1, $order->get_meta( RecurringSnapshot::ORDER_META_KEY, false ) );
		$this->assertSame( '30.00', $order->get_meta( RecurringSnapshot::ORDER_META_KEY )['payload']['billing_total'] );
		$this->assertSame( 30.0, (float) $this->get_only_contract()->get_billing_total() );
	}

	/**
	 * An order made from the current cart, with a snapshot of an earlier attempt.
	 */
	private function create_order_with_old_snapshot(): WC_Order {
		$order_id = WC()->checkout()->create_order( [ 'payment_method' => 'cod' ] );
		$this->assertIsInt( $order_id );
		$order = wc_get_order( $order_id );
		$order->update_meta_data( RecurringSnapshot::ORDER_META_KEY, [ 'old' => true ] );
		$order->save();

		return $order;
	}

	public function test_a_retry_without_a_subscription_removes_them(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), null );
		$order = $this->create_order_with_old_snapshot();
		$this->capture_log();

		do_action( 'woocommerce_store_api_checkout_update_order_meta', $order );

		$this->assertFalse( wc_get_order( $order->get_id() )->meta_exists( RecurringSnapshot::ORDER_META_KEY ) );
		$this->assertFalse( $this->has_logged( 'OrderRecurringSnapshot' ) );
	}

	public function test_an_order_that_does_not_match_the_cart_gets_none_and_it_is_logged(): void {
		$key   = $this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$order = $this->create_order_with_old_snapshot();
		WC()->cart->set_quantity( $key, 2 );
		$this->capture_log();

		do_action( 'woocommerce_store_api_checkout_update_order_meta', $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( RecurringSnapshot::ORDER_META_KEY ) );
		$this->assertTrue( $this->has_logged( 'plan lines of order ' . $order->get_id() . ' do not match the cart' ) );
		$this->assertSame( '20.00', RecurringSnapshot::from_order( $order )->get_totals()->get_billing_total() );
	}

	public function test_a_one_time_checkout_saves_nothing(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), null );
		$this->check_out( false );

		$this->assertFalse( $this->get_only_order()->meta_exists( RecurringSnapshot::ORDER_META_KEY ) );
	}

	/**
	 * @dataProvider provide_checkout_types
	 *
	 * @param bool $is_block Whether to use block checkout.
	 */
	public function test_a_free_first_order_that_renews_for_a_charge_needs_payment( bool $is_block ): void {
		$product_id = $this->make_priced_product( '0' )->get_id();
		$this->make_virtual( $product_id );
		$this->set_renewal_price( '30.00' );
		$this->add_to_cart( $product_id, $this->make_plan() );
		$this->assertSame( 0.0, (float) WC()->cart->get_total( 'edit' ) );
		$this->assertTrue( WC()->cart->needs_payment() );

		$this->check_out( $is_block );

		$order = $this->get_only_order();
		$this->assertSame( 'cod', $order->get_payment_method() );
		$this->assertSame( 30.0, (float) $this->get_only_contract()->get_billing_total() );
		$order->set_status( 'pending' );
		$this->assertTrue( $order->needs_payment() );
	}

	public function test_a_free_first_order_made_free_to_renew_needs_no_payment(): void {
		add_action(
			'woocommerce_cart_calculate_fees',
			static function ( $cart ): void {
				$cart->add_fee( 'Store credit', -20 );
			}
		);
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$this->assertTrue( WC()->cart->needs_payment() );

		$this->set_renewal_price( '0' );
		WC()->cart->calculate_totals();

		$this->assertFalse( WC()->cart->needs_payment() );
	}
}
