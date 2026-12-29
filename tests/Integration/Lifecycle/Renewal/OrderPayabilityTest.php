<?php
/**
 * Integration tests for refusing payment of a renewal order that bills nothing.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle\Renewal;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Error;
use WC_Form_Handler;
use WC_Order;
use WC_Shortcode_Checkout;
use WP_Error;
use WP_REST_Response;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\OrderPayability
 */
final class OrderPayabilityTest extends LiteIntegrationTestCase {

	private const REFUSAL = 'This order cannot be paid for. Please contact us if you need assistance.';

	/**
	 * Query variables before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $query_vars_before;

	public function set_up(): void {
		global $wp, $wp_rest_server;

		parent::set_up();
		$this->query_vars_before = $wp->query_vars;
		$wp_rest_server          = null;
		rest_get_server();
		$this->enable_only_gateways( [ 'cod' ] );
	}

	public function tear_down(): void {
		global $wp, $wp_rest_server;

		$wp->query_vars = $this->query_vars_before;
		$wp_rest_server = null;
		wc_clear_notices();
		parent::tear_down();
	}

	/**
	 * A contract whose renewal order, built from its items, is waiting for a payment by its
	 * customer, who is the current user. A past due contract gets there by a failed charge.
	 *
	 * @param string $contract_status Contract status.
	 * @return array{0: int, 1: WC_Order}
	 */
	private function seed_unpaid_order( string $contract_status ): array {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$this->support_engine_charges( 'cod', ContractStatus::PAST_DUE === $contract_status ? 'failed' : 'none' );
		$this->run_due_dispatch( new DateTimeImmutable( '2026-02-16 00:00:00', new DateTimeZone( 'UTC' ) ) );
		$order = wc_get_order( Contracts::get_cycles( $contract_id )[0]->get_order_id() );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertTrue( $order->needs_payment() );
		if ( ContractStatus::PAST_DUE !== $contract_status ) {
			$this->force_contract_status( $contract_id, $contract_status );
		}
		$this->assertSame( $contract_status, $this->get_contract( $contract_id )->get_status() );
		wp_set_current_user( $customer_id );

		return [ $contract_id, $order ];
	}

	/**
	 * Whether the current user may pay for the order on the payment page.
	 *
	 * @param WC_Order $order The order.
	 */
	private function can_pay( WC_Order $order ): bool {
		return current_user_can( 'pay_for_order', $order->get_id() ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
	}

	/**
	 * Errors the Store API's validation gets for the order.
	 *
	 * @param WC_Order $order The order.
	 * @return array<int, string>
	 */
	private function get_validation_errors( WC_Order $order ): array {
		$errors = new WP_Error();
		do_action( 'woocommerce_checkout_validate_order_before_payment', $order, $errors );

		return $errors->get_error_messages();
	}

	/**
	 * Render the order payment page.
	 *
	 * @param WC_Order $order The order.
	 */
	private function render_payment_page( WC_Order $order ): string {
		global $wp;

		$wp->query_vars['order-pay'] = $order->get_id();
		$_GET                        = [
			'pay_for_order' => 'true',
			'key'           => $order->get_order_key(),
		];
		ob_start();
		WC_Shortcode_Checkout::output( [] );

		return self::as_text( (string) ob_get_clean() );
	}

	/**
	 * Post the form of the order payment page.
	 *
	 * @param WC_Order $order The order.
	 * @return bool Whether the gateway took the payment.
	 */
	private function post_payment_form( WC_Order $order ): bool {
		global $wp;

		$wp->query_vars['order-pay'] = $order->get_id();
		$_GET                        = [ 'key' => $order->get_order_key() ];
		$_POST                       = [
			'woocommerce_pay' => '1',
			'payment_method'  => 'cod',
		];
		$_REQUEST                    = [ 'woocommerce-pay-nonce' => wp_create_nonce( 'woocommerce-pay' ) ];
		// A successful payment redirects and exits.
		$stop = static function (): void {
			throw new Error( 'paid' );
		};
		add_filter( 'woocommerce_payment_successful_result', $stop );
		$level = ob_get_level();
		$paid  = false;
		try {
			WC_Form_Handler::pay_action();
		} catch ( Error $e ) {
			$this->assertSame( 'paid', $e->getMessage() );
			$paid = true;
		} finally {
			remove_filter( 'woocommerce_payment_successful_result', $stop );
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}

		return $paid;
	}

	/**
	 * Pay the order through the Store API.
	 *
	 * @param WC_Order $order The order.
	 */
	private function pay_through_store_api( WC_Order $order ): WP_REST_Response {
		$address = self::BILLING_ADDRESS + [
			'company'   => '',
			'address_2' => '',
			'state'     => '',
		];

		return $this->dispatch_store_api(
			'POST',
			'/checkout/' . $order->get_id(),
			[
				'key'              => $order->get_order_key(),
				'billing_email'    => $address['email'],
				'billing_address'  => $address,
				'shipping_address' => array_diff_key( $address, [ 'email' => true ] ),
				'payment_method'   => 'cod',
			]
		);
	}

	/**
	 * @testWith ["suspended", false]
	 *           ["cancelled", false]
	 *           ["expired", false]
	 *           ["active", true]
	 *           ["past-due", true]
	 *           ["pending-cancellation", true]
	 *
	 * @param string $contract_status Contract status.
	 * @param bool   $is_payable      Whether its open renewal order can be paid.
	 */
	public function test_the_subscription_status_decides_whether_an_open_renewal_can_be_paid( string $contract_status, bool $is_payable ): void {
		[ , $order ] = $this->seed_unpaid_order( $contract_status );

		$this->assertSame( $is_payable, $this->can_pay( $order ) );
		$this->assertSame( $is_payable ? [] : [ self::REFUSAL ], $this->get_validation_errors( $order ) );
	}

	public function test_the_order_of_a_cancelled_cycle_cannot_be_paid(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_order( ContractStatus::ACTIVE );
		$this->transition_cycle_with_lock(
			$contract_id,
			Contracts::get_cycles( $contract_id )[0]->get_id(),
			[
				'from_status' => CycleStatus::PENDING,
				'to_status'   => CycleStatus::CANCELLED,
			]
		);

		$this->assertFalse( $this->can_pay( $order ) );
		$this->assertSame( [ self::REFUSAL ], $this->get_validation_errors( $order ) );
	}

	public function test_a_renewal_order_linked_to_no_cycle_cannot_be_paid(): void {
		$customer_id = $this->create_customer();
		wp_set_current_user( $customer_id );
		$order = $this->create_subscription_order( $customer_id );
		$order->set_created_via( RenewalOrderBuilder::CREATED_VIA );
		$order->save();

		$this->assertFalse( $this->can_pay( $order ) );
		$this->assertSame( [ self::REFUSAL ], $this->get_validation_errors( $order ) );
	}

	public function test_an_ordinary_order_and_other_capabilities_are_left_to_woocommerce(): void {
		[ , $renewal ] = $this->seed_unpaid_order( ContractStatus::SUSPENDED );
		$ordinary      = $this->create_subscription_order( get_current_user_id() );
		$someone_elses = $this->create_subscription_order( $this->create_customer() );

		$this->assertTrue( $this->can_pay( $ordinary ) );
		$this->assertSame( [], $this->get_validation_errors( $ordinary ) );
		$this->assertFalse( $this->can_pay( $someone_elses ) );
		$this->assertTrue( current_user_can( 'pay_for_order' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
		$this->assertTrue( current_user_can( 'view_order', $renewal->get_id() ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's.
	}

	/**
	 * @testWith ["suspended"]
	 *           ["cancelled"]
	 *
	 * @param string $contract_status Contract status that refuses the payment.
	 */
	public function test_the_payment_page_the_form_and_the_store_api_refuse_the_payment( string $contract_status ): void {
		[ $contract_id, $order ] = $this->seed_unpaid_order( $contract_status );
		$gateway_calls           = 0;
		add_filter(
			'woocommerce_cod_process_payment_order_status',
			static function ( $status ) use ( &$gateway_calls ) {
				++$gateway_calls;
				return $status;
			}
		);

		$page = $this->render_payment_page( $order );
		$this->assertStringContainsString( self::REFUSAL, $page );
		$this->assertFalse( $this->post_payment_form( $order ) );
		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( self::REFUSAL, $response->get_data()['message'] );
		$this->assertSame( 0, $gateway_calls );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::PENDING, Contracts::get_cycles( $contract_id )[0]->get_status() );
	}

	/**
	 * Assert that paying the renewal restored the past due subscription.
	 *
	 * @param int      $contract_id Contract id.
	 * @param WC_Order $order       The paid renewal order.
	 */
	private function assert_renewal_paid( int $contract_id, WC_Order $order ): void {
		$this->assertSame( OrderStatus::PROCESSING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( CycleStatus::BILLED, Contracts::get_cycles( $contract_id )[0]->get_status() );
		$this->assertSame( ContractStatus::ACTIVE, $this->get_contract( $contract_id )->get_status() );
	}

	public function test_the_payment_page_and_the_form_accept_a_past_due_renewal(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_order( ContractStatus::PAST_DUE );

		$this->assertStringNotContainsString( self::REFUSAL, $this->render_payment_page( $order ) );
		$this->assertTrue( $this->post_payment_form( $order ) );

		$this->assert_renewal_paid( $contract_id, $order );
	}

	public function test_the_store_api_accepts_a_past_due_renewal(): void {
		[ $contract_id, $order ] = $this->seed_unpaid_order( ContractStatus::PAST_DUE );

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assert_renewal_paid( $contract_id, $order );
	}

	public function test_a_renewal_whose_subscription_cannot_be_read_is_refused_without_the_database_error(): void {
		[ , $order ] = $this->seed_unpaid_order( ContractStatus::PAST_DUE );
		$this->fail_every_query( '/^SELECT \* FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES ), '/' ) . ' WHERE order_id/' );
		$this->capture_log();

		$page     = $this->render_payment_page( $order );
		$response = $this->pay_through_store_api( $order );

		$this->assertStringContainsString( self::REFUSAL, $page );
		$this->assertStringNotContainsString( 'table_that_does_not_exist_for_tests', $page );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( self::REFUSAL, $response->get_data()['message'] );
		$this->assertSame( OrderStatus::FAILED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertTrue( $this->has_logged( sprintf( 'payment of renewal order %d is refused', $order->get_id() ) ) );
	}
}
