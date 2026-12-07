<?php
/**
 * Integration tests for WooCommerce's "Order again" button on Lite orders.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\OrderAgainButton
 */
final class OrderAgainButtonTest extends LiteIntegrationTestCase {

	/**
	 * What the order details show after the order table.
	 *
	 * @param WC_Order $order The order.
	 */
	private function render( WC_Order $order ): string {
		ob_start();
		do_action( 'woocommerce_order_details_after_order_table', $order );

		return (string) ob_get_clean();
	}

	public function test_a_renewal_order_has_no_button_and_a_first_order_keeps_it(): void {
		$this->assertNotFalse( has_action( 'woocommerce_order_details_after_order_table', 'woocommerce_order_again_button' ) );
		$customer_id = $this->create_customer();
		wp_set_current_user( $customer_id );
		$contract_id = $this->create_contract( $customer_id );
		$first       = wc_get_order( $this->get_contract( $contract_id )->get_origin_order_id() );
		$first->set_status( 'completed' );
		$first->save();
		$renewal = $this->create_renewal_order( $contract_id, $customer_id );

		$this->assertStringContainsString( 'order_again=' . $first->get_id(), $this->render( $first ) );
		$this->assertStringNotContainsString( 'order_again=', $this->render( $renewal ) );
	}
}
