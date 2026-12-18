<?php
/**
 * Integration tests for the order-received subscription summary.
 *
 * The summary path builds a real contract through Lite's checkout mapping and finds
 * it by origin order through the engine facade, exactly as the thank-you page does;
 * the deferral and plain-order paths assert the branch selection off order meta.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderReceived;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderReceived
 */
final class OrderReceivedTest extends LiteIntegrationTestCase {

	/**
	 * Capture the thank-you output for an order.
	 *
	 * @param int $order_id Order id.
	 */
	private function render( int $order_id ): string {
		ob_start();
		( new OrderReceived() )->render( $order_id );

		return (string) ob_get_clean();
	}

	public function test_renders_a_summary_with_a_manage_link_for_a_created_contract(): void {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id );
		$order_id    = (int) Contracts::get( $contract_id )->get_origin_order_id();

		$this->assertSame( '', (string) wc_get_order( $order_id )->get_meta( '_subscription_contract_id' ), 'No contract meta on the order: the page finds the contract by origin order.' );

		$html = $this->render( $order_id );

		$this->assertStringContainsString( 'Related subscriptions', $html, 'The related-subscriptions section renders.' );
		$this->assertStringContainsString( 'woocommerce-orders-table', $html, 'It reuses the WooCommerce orders-table markup so the theme styles it.' );
		$this->assertStringContainsString( '/ month', $html, 'The amount carries the saved cadence, read from the shared Formatter.' );
		$this->assertStringContainsString( 'wc-subscriptions-lite-manage-subscription', $html, 'The View link renders.' );
		$this->assertStringContainsString( '#' . $contract_id, $html, 'The row shows the contract number.' );
		$this->assertStringContainsString( (string) $contract_id, $html, 'The View link targets the contract.' );
	}

	/**
	 * @testWith ["edited"]
	 *           ["archived"]
	 *           ["deleted"]
	 *
	 * @param string $change What happened to the plan.
	 */
	public function test_shows_the_saved_cadence_after_the_plan_changes( string $change ): void {
		$contract = $this->get_contract( $this->create_contract( $this->create_customer(), [ 'period' => 'week' ] ) );
		$this->change_plan( (int) $contract->get_selling_plan_id(), $change );
		$this->fail_every_query( self::plan_read() );

		$this->assertStringContainsString( '/ week', $this->render( (int) $contract->get_origin_order_id() ) );
	}

	public function test_shows_no_cadence_without_saved_terms(): void {
		$contract_id = $this->create_contract( $this->create_customer() );
		$this->remove_terms( $contract_id );

		$html = $this->render( (int) $this->get_contract( $contract_id )->get_origin_order_id() );

		$this->assertStringContainsString( 'Related subscriptions', $html, 'The summary still renders.' );
		$this->assertStringNotContainsString( '/ month', $html );
	}

	public function test_shows_no_cadence_when_the_saved_billing_is_unusable(): void {
		$contract_id = $this->create_contract( $this->create_customer() );
		// A known period with a digit-string interval: a tolerant read would render "/ week",
		// only the strict read contract creation uses refuses it.
		$plan = $this->make_unvalidated_plan(
			'week',
			1,
			null,
			[
				'billing_policy' => [
					'period'   => 'week',
					'interval' => '1',
				],
			]
		);
		$this->store_terms( $contract_id, $plan );

		$html = $this->render( (int) $this->get_contract( $contract_id )->get_origin_order_id() );

		$this->assertStringContainsString( 'Related subscriptions', $html, 'The summary still renders.' );
		$this->assertStringNotContainsString( '/ week', $html, 'No cadence is shown for unusable billing.' );
		$this->assertStringNotContainsString( '/ month', $html, 'The old cadence is not shown either.' );
	}

	public function test_renders_nothing_for_a_contract_owned_by_another_customer(): void {
		$contract_id = $this->create_contract( $this->create_customer() );
		$order_id    = (int) Contracts::get( $contract_id )->get_origin_order_id();
		Contracts::update(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'customer_id'    => $this->create_customer(),
			]
		);

		$this->assertSame( '', trim( $this->render( $order_id ) ) );
	}

	public function test_scheduled_cancellation_uses_the_shared_label(): void {
		$id = $this->create_contract( $this->create_customer(), [ 'status' => ContractStatus::PENDING_CANCELLATION ] );
		$this->assertStringContainsString( 'Cancels soon', $this->render( (int) $this->get_contract( $id )->get_origin_order_id() ) );
	}

	public function test_renders_nothing_for_a_draft(): void {
		$contract_id = $this->create_contract( $this->create_customer() );
		$order_id    = (int) Contracts::get( $contract_id )->get_origin_order_id();
		Contracts::update(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'status'         => 'draft',
			]
		);

		$this->assertSame( '', trim( $this->render( $order_id ) ) );
	}

	public function test_renders_nothing_for_a_contract_of_another_extension(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id );
		$this->seed_foreign_contract( $customer_id, [ 'origin_order_id' => $order->get_id() ] );

		$this->assertSame( '', trim( $this->render( $order->get_id() ) ), 'The table would link to a detail page that reads it as not found.' );
	}

	public function test_shows_the_lite_contract_when_the_order_also_created_a_foreign_one(): void {
		$customer_id = $this->create_customer();
		$order_id    = $this->create_subscription_order( $customer_id )->get_id();
		// The foreign contract comes first in origin-order lookups, so the loop must skip it.
		$foreign_id  = $this->seed_foreign_contract( $customer_id, [ 'origin_order_id' => $order_id ] );
		$contract_id = $this->seed_contract(
			[
				'customer_id'     => $customer_id,
				'origin_order_id' => $order_id,
			]
		);

		$html = $this->render( $order_id );

		$this->assertStringContainsString( '#' . $contract_id, $html );
		$this->assertStringNotContainsString( '#' . $foreign_id, $html );
	}

	public function test_renders_a_warning_when_creation_was_deferred(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id );
		$order->update_meta_data( ContractCreationHandler::CREATION_DEFERRED_META, ContractCreationHandler::REASON_MIXED_CART );
		$order->save();

		$this->assertStringContainsString( 'wc-subscriptions-lite-order-notice', $this->render( $order->get_id() ), 'The deferral warning renders.' );
	}

	public function test_renders_the_warning_for_an_order_paid_with_a_payment_method_that_cannot_renew(): void {
		$order = $this->create_subscription_order( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		$this->stamp_plan( $order, $this->make_plan() );
		$order->update_status( OrderStatus::PROCESSING ); // The real handler defers it.

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'This order includes a subscription that could not be set up automatically.', $html );
		$this->assertStringNotContainsString( 'Related subscriptions', $html );
	}

	public function test_renders_nothing_for_a_plain_order(): void {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id );

		$this->assertSame( '', trim( $this->render( $order->get_id() ) ) );
	}

	public function test_renders_nothing_and_logs_when_the_contract_cannot_be_read(): void {
		$contract_id = $this->create_contract( $this->create_customer() );
		$order_id    = (int) Contracts::get( $contract_id )->get_origin_order_id();
		$this->capture_log();

		$this->fail_next_query( '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . ' WHERE origin_order_id/' );

		$this->assertSame( '', $this->render( $order_id ) );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	public function test_renders_nothing_and_logs_when_the_saved_terms_cannot_be_read(): void {
		$contract_id = $this->create_contract( $this->create_customer() );
		$order_id    = (int) Contracts::get( $contract_id )->get_origin_order_id();
		$this->capture_log();

		$this->fail_next_query( self::snapshot_read() );

		$this->assertSame( '', $this->render( $order_id ), 'No partial summary.' );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}
}
