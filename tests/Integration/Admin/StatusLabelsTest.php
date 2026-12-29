<?php
/**
 * Integration tests for the admin status-label helper.
 *
 * The helper turns engine status slugs into merchant-facing labels - asserted here
 * with real translations loaded.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Admin\StatusLabels;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperations;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Privacy\Eraser;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\StatusLabels
 */
final class StatusLabelsTest extends LiteIntegrationTestCase {

	public function test_visible_status_labels_in_display_order(): void {
		$this->assertSame(
			[
				ContractStatus::ACTIVE               => 'Active',
				ContractStatus::PENDING_CANCELLATION => 'Cancels soon',
				ContractStatus::SUSPENDED            => 'Suspended',
				ContractStatus::PAST_DUE             => 'Past due',
				ContractStatus::CANCELLED            => 'Cancelled',
				ContractStatus::EXPIRED              => 'Expired',
			],
			SubscriptionStatuses::get_labels()
		);
	}

	public function test_exports_can_label_hidden_statuses(): void {
		$this->assertSame( 'Draft', SubscriptionStatuses::get_label( ContractStatus::DRAFT ) );
		$this->assertSame( 'Some future status', SubscriptionStatuses::get_label( 'some-future-status' ) );
	}

	/**
	 * @testWith ["active", true]
	 *           ["past-due", true]
	 *           ["draft", false]
	 *           ["suspended", false]
	 *           ["pending-cancellation", false]
	 *           ["cancelled", false]
	 *           ["expired", false]
	 *
	 * @param string $status      Contract status slug.
	 * @param bool   $is_renewing Whether it is billed again.
	 */
	public function test_only_active_and_past_due_subscriptions_are_renewing( string $status, bool $is_renewing ): void {
		$this->assertSame( $is_renewing, SubscriptionStatuses::is_renewing( $status ) );
	}

	public function test_cycle_label_uses_merchant_wording(): void {
		$this->assertSame( 'Billed', StatusLabels::cycle_label( CycleStatus::BILLED ) );
		$this->assertSame( 'Failed', StatusLabels::cycle_label( CycleStatus::FAILED ) );
	}

	public function test_history_type_label_names_lite_types_and_shows_any_other_slug(): void {
		$this->assertSame( 'Cancellation scheduled', StatusLabels::history_type_label( History::TYPE_CANCELLATION_SCHEDULED ) );
		$this->assertSame( 'Subscription became past due', StatusLabels::history_type_label( History::TYPE_PAST_DUE ) );
		$this->assertSame( 'Subscription reactivated', StatusLabels::history_type_label( History::TYPE_REACTIVATED ) );
		$this->assertSame( 'Subscription suspended', StatusLabels::history_type_label( History::TYPE_SUSPENDED ) );
		$this->assertSame( 'Subscription cancelled', StatusLabels::history_type_label( History::TYPE_CANCELLED ) );
		$this->assertSame( 'Action needed', StatusLabels::history_type_label( History::TYPE_ACTION_NEEDED ) );
		$this->assertSame( 'Note', StatusLabels::history_type_label( History::TYPE_NOTE ) );
		$this->assertSame( 'some-future-type', StatusLabels::history_type_label( 'some-future-type' ) );
	}

	public function test_lock_operation_label_reads_a_scheduled_renewal_as_a_renewal(): void {
		$this->assertSame( 'renewal', StatusLabels::get_lock_operation_label( 'engine_due_dispatch' ) );
		$this->assertSame( 'renewal', StatusLabels::get_lock_operation_label( RenewalProcessor::OPERATION ) );
	}

	public function test_lock_operation_label_names_the_personal_data_erasure(): void {
		$this->assertSame( 'personal data erasure', StatusLabels::get_lock_operation_label( Eraser::OPERATION ) );
	}

	public function test_lock_operation_label_names_the_suspension(): void {
		$this->assertSame( 'suspension', StatusLabels::get_lock_operation_label( Suspension::OPERATION ) );
	}

	public function test_lock_operation_label_names_the_completion_of_an_interrupted_operation(): void {
		$this->assertSame( 'completion of an earlier change', StatusLabels::get_lock_operation_label( PendingOperations::OPERATION ) );
	}

	public function test_lock_operation_label_falls_back_to_a_generic_label(): void {
		$this->assertSame( 'update', StatusLabels::get_lock_operation_label( 'other_extension_sync' ) );
	}

	public function test_contract_badge_html_carries_the_status_modifier_and_label(): void {
		$html = StatusLabels::contract_badge_html( ContractStatus::ACTIVE );

		// Reuses WooCommerce's order-status badge chrome and layers the Lite
		// status modifier on top.
		$this->assertStringContainsString( 'order-status', $html );
		$this->assertStringContainsString( 'wc-subs-lite-status-badge--active', $html );
		$this->assertStringContainsString( 'Active', $html );
	}
}
