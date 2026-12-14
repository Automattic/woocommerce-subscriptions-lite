<?php
/**
 * Integration tests for WooCommerce's "Order again" button on Lite orders.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\CustomerPortal;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Order;
use WC_Product_Simple;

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

	/**
	 * A saved simple product.
	 */
	private static function make_product(): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_regular_price( '20.00' );
		$product->save();

		return $product;
	}

	/**
	 * A completed order of the current customer with one one-time item.
	 */
	private function make_completed_order(): WC_Order {
		$customer_id = $this->create_customer();
		wp_set_current_user( $customer_id );
		$order = wc_create_order( [ 'customer_id' => $customer_id ] );
		$order->add_product( self::make_product() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		return $order;
	}

	public function test_a_one_time_order_keeps_the_button(): void {
		$order = $this->make_completed_order();

		$this->assertStringContainsString( 'order_again=' . $order->get_id(), $this->render( $order ) );
	}

	public function test_an_order_with_only_plan_items_has_no_button(): void {
		$order = $this->make_completed_order();
		$this->stamp_plan( $order, $this->make_plan() );

		$this->assertStringNotContainsString( 'order_again=', $this->render( $order ) );
	}

	public function test_an_order_with_plan_and_one_time_items_has_no_button(): void {
		$order = $this->make_completed_order();
		$this->stamp_plan( $order, $this->make_plan() );
		$order->add_product( self::make_product() );
		$order->save();

		$this->assertStringNotContainsString( 'order_again=', $this->render( $order ) );
	}

	/**
	 * @dataProvider provide_one_time_purchase
	 *
	 * @param bool $allow_one_time Whether the product on plans also sells one-time.
	 */
	public function test_a_one_time_order_has_the_button_only_while_its_products_sell_one_time( bool $allow_one_time ): void {
		$order   = $this->make_completed_order();
		$product = self::make_product();
		$order->add_product( $product );
		$order->save();
		( new ApplicabilityStore() )->set( $product->get_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], $allow_one_time ) );

		$this->assertSame( $allow_one_time, str_contains( $this->render( $order ), 'order_again=' ) );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function provide_one_time_purchase(): array {
		return [
			'sold both ways'    => [ true ],
			'subscription-only' => [ false ],
		];
	}

	public function test_a_renewal_order_has_no_button(): void {
		$customer_id = $this->create_customer();
		wp_set_current_user( $customer_id );
		$renewal = $this->create_renewal_order( $this->create_contract( $customer_id ), $customer_id );

		$this->assertStringNotContainsString( 'order_again=', $this->render( $renewal ) );
	}
}
