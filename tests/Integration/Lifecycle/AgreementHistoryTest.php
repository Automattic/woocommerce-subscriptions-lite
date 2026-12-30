<?php
/**
 * Integration tests for the agreement entry a paid checkout order writes to its subscription's
 * history: the first entry, the customer's, once, tied to the order.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementRecord;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement\AgreementRecordTest;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History
 */
final class AgreementHistoryTest extends LiteIntegrationTestCase {

	/**
	 * Let cash on delivery charge renewals, so a paid order creates its subscription.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->support_engine_charges( 'cod' );
	}

	/**
	 * A pending subscription order of a new customer, carrying the record checkout kept on it.
	 *
	 * @param mixed $saved The order meta: a record payload, or anything else.
	 * @return array{0: WC_Order, 1: int} The order and its customer.
	 */
	private function order_with_record( $saved ): array {
		$customer_id = $this->create_customer();
		$order       = $this->create_subscription_order( $customer_id, [ 'payment_method' => 'cod' ] );
		$this->stamp_plan( $order, $this->make_plan() );
		$order->update_meta_data( AgreementRecord::ORDER_META_KEY, $saved );
		$order->save();

		return [ $order, $customer_id ];
	}

	/**
	 * The order's only contract.
	 *
	 * @param WC_Order $order The order.
	 */
	private function contract_id_of( WC_Order $order ): int {
		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		$this->assertCount( 1, $contracts );

		return $contracts[0]->get_id();
	}

	public function test_paying_the_order_writes_the_agreement_first_then_created(): void {
		[ $order, $customer_id ] = $this->order_with_record( AgreementRecordTest::payload() );

		$order->update_status( OrderStatus::PROCESSING );

		$contract_id = $this->contract_id_of( $order );
		$this->assertSame( [ History::TYPE_AGREEMENT, History::TYPE_CREATED ], $this->get_history_types( $contract_id ) );
		$this->assertSame(
			[
				'actor' => [
					'role'    => History::ROLE_CUSTOMER,
					'user_id' => $customer_id,
				],
			] + AgreementRecordTest::payload( [ 'order_id' => $order->get_id() ] ),
			$this->get_history( $contract_id, History::TYPE_AGREEMENT )[0]->get_payload()
		);
	}

	public function test_a_repeated_paid_transition_records_one_agreement(): void {
		[ $order ] = $this->order_with_record( AgreementRecordTest::payload() );

		$order->update_status( OrderStatus::PROCESSING );
		$order->update_status( OrderStatus::COMPLETED );

		$this->assertSame( [ History::TYPE_AGREEMENT, History::TYPE_CREATED ], $this->get_history_types( $this->contract_id_of( $order ) ) );
	}

	public function test_the_agreement_stays_the_customers_when_a_store_manager_marks_the_order_paid_in_wp_admin(): void {
		[ $order, $customer_id ] = $this->order_with_record( AgreementRecordTest::payload() );
		$manager_id              = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $manager_id );
		set_current_screen( 'woocommerce_page_wc-orders' );

		$order->update_status( OrderStatus::PROCESSING );

		$contract_id             = $this->contract_id_of( $order );
		[ $agreement, $created ] = $this->get_history( $contract_id );
		$this->assertSame( History::TYPE_AGREEMENT, $agreement->get_type() );
		$this->assertSame(
			[
				'role'    => History::ROLE_CUSTOMER,
				'user_id' => $customer_id,
			],
			$agreement->get_payload()['actor']
		);
		$this->assertSame( History::ROLE_MERCHANT, $created->get_payload()['actor']['role'], 'The creation is the manager\'s.' );
	}

	public function test_an_order_without_a_record_writes_only_created(): void {
		$order = $this->create_subscription_order( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		$this->stamp_plan( $order, $this->make_plan() );

		$order->update_status( OrderStatus::PROCESSING );

		$this->assertSame( [ History::TYPE_CREATED ], $this->get_history_types( $this->contract_id_of( $order ) ) );
	}

	public function test_an_unreadable_record_writes_no_agreement_and_is_logged(): void {
		[ $order ] = $this->order_with_record( AgreementRecordTest::payload( [ 'page' => 'my-account' ] ) );
		$this->capture_log();

		$order->update_status( OrderStatus::PROCESSING );

		$contract_id = $this->contract_id_of( $order );
		$this->assertSame( [ History::TYPE_CREATED ], $this->get_history_types( $contract_id ) );
		$this->assertSame(
			[ 'woocommerce-subscriptions-lite' ],
			$this->logged_sources_of( sprintf( 'ContractCreationHandler: the agreement record of order %d is unreadable, so contract %d has no agreement entry: page is not one of checkout.', $order->get_id(), $contract_id ) )
		);
	}

	public function test_a_failed_agreement_write_is_logged_and_the_subscription_is_still_created(): void {
		[ $order ] = $this->order_with_record( AgreementRecordTest::payload() );
		$this->capture_log();
		$this->fail_next_query( self::history_insert() );

		$order->update_status( OrderStatus::PROCESSING );

		$contract_id = $this->contract_id_of( $order );
		$this->assertSame( [ History::TYPE_CREATED ], $this->get_history_types( $contract_id ) );
		$this->assertSame( [ Package::EXTENSION_SLUG ], $this->logged_sources_of( sprintf( 'History: the agreement entry of contract %d could not be recorded', $contract_id ) ) );
	}

	public function test_the_record_never_changes_when_the_texts_change_later(): void {
		[ $order ] = $this->order_with_record( AgreementRecordTest::payload() );
		$order->update_status( OrderStatus::PROCESSING );
		$contract_id = $this->contract_id_of( $order );

		\Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts::set( \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts::DISCLOSURE, 'Changed.' );
		$order->update_status( OrderStatus::COMPLETED );

		$this->assertSame( AgreementRecordTest::payload()['texts'], $this->get_history( $contract_id, History::TYPE_AGREEMENT )[0]->get_payload()['texts'] );
	}
}
