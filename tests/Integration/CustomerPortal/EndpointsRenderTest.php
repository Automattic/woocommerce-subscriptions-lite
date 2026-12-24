<?php
/**
 * Integration tests for the customer-portal render pipeline.
 *
 * Renders the real endpoints over seeded contracts: real provider, real
 * view-model, real templates via wc_get_template, real Interactivity API state.
 * Restores the render coverage retired with the stub-based suite.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WP_HTML_Tag_Processor;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints
 * @covers \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\ViewModel
 */
final class EndpointsRenderTest extends LiteIntegrationTestCase {

	/**
	 * The customer the portal renders for.
	 *
	 * @var int
	 */
	private $customer_id;

	public function set_up(): void {
		parent::set_up();
		// Pretty permalinks, so endpoint URLs take their production path form
		// (/view-subscription-lite/123/) instead of plain query args.
		$this->set_permalink_structure( '/%postname%/' );
		$this->customer_id = $this->create_customer();
		wp_set_current_user( $this->customer_id );
	}

	/**
	 * Render a callback's output to a string.
	 *
	 * @param callable $render The render callback.
	 * @return string Captured markup.
	 */
	private function capture( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	/**
	 * Read the store state seeded for the client during the last render.
	 *
	 * The Interactivity API store is a per-process singleton that transaction
	 * rollback does not reset, so state persists across tests in this process.
	 * Only assert keys the render under test just (re)seeded - a key seeded
	 * solely by an earlier test would read stale.
	 *
	 * @return array<string, mixed>
	 */
	private function seeded_state(): array {
		return (array) wp_interactivity_state( Endpoints::STORE_NAMESPACE );
	}

	/**
	 * Check the confirmation text in the rendered cancellation dialog.
	 *
	 * @param string $expected Expected wording.
	 * @param string $html     Rendered subscription detail.
	 */
	private function assert_cancel_modal_contains( string $expected, string $html ): void {
		$processor = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $processor->next_tag( [ 'class_name' => 'wc-subscriptions-lite-cancel-modal__body' ] ) );
		$this->assertTrue( $processor->next_token() );
		$this->assertStringContainsString( $expected, $processor->get_modifiable_text() );
	}

	public function test_list_renders_every_status_with_badges(): void {
		$this->create_contract( $this->customer_id );
		$this->create_contract( $this->customer_id, [ 'status' => ContractStatus::SUSPENDED ] );
		$this->create_contract( $this->customer_id, [ 'status' => ContractStatus::PAST_DUE ] );
		$this->create_contract( $this->customer_id, [ 'status' => 'pending-cancellation' ] );
		$this->create_contract( $this->customer_id, [ 'status' => 'cancelled' ] );
		$expired = $this->create_contract( $this->customer_id );
		$this->force_contract_status( $expired, 'expired' );

		$endpoints = new Endpoints();
		$html      = $this->capture( [ $endpoints, 'render_list' ] );

		$this->assertStringContainsString( 'account-subscriptions-table', $html );
		$this->assertStringContainsString( 'data-wp-interactive="' . Endpoints::STORE_NAMESPACE . '"', $html );

		foreach ( [ 'active', 'suspended', 'past-due', 'pending-cancellation', 'cancelled', 'expired' ] as $status ) {
			$this->assertStringContainsString(
				'wc-subs-lite-status-badge--' . $status,
				$html,
				"The list shows a badge for the {$status} status."
			);
		}
	}

	public function test_list_paginates_at_ten_rows_per_page(): void {
		$ids = [];
		for ( $i = 0; $i < 12; $i++ ) {
			$ids[] = $this->create_contract( $this->customer_id );
		}
		$oldest = (string) min( $ids );

		$endpoints = new Endpoints();

		// Page 1: ten rows, a Next link, no Previous; oldest falls to page two.
		$page_one = $this->capture( [ $endpoints, 'render_list' ] );
		$this->assertSame( 10, substr_count( $page_one, '<tr class="subscription">' ), 'Page one carries ten rows.' );
		$this->assertStringContainsString( 'woocommerce-pagination--without-numbers', $page_one );
		$this->assertStringContainsString( 'woocommerce-button--next', $page_one );
		$this->assertStringNotContainsString( 'woocommerce-button--previous', $page_one );
		$this->assertStringNotContainsString( Endpoints::DETAIL_ENDPOINT . '/' . $oldest, $page_one );

		// Page 2: the remaining two rows, a Previous link, no Next.
		$page_two = $this->capture(
			static function () use ( $endpoints ): void {
				$endpoints->render_list( '2' );
			}
		);
		$this->assertSame( 2, substr_count( $page_two, '<tr class="subscription">' ), 'Page two carries the remainder.' );
		$this->assertStringContainsString( Endpoints::DETAIL_ENDPOINT . '/' . $oldest, $page_two );
		$this->assertStringContainsString( 'woocommerce-button--previous', $page_two );
		$this->assertStringNotContainsString( 'woocommerce-button--next', $page_two );
	}

	public function test_related_orders_paginate_on_the_detail_page(): void {
		$contract_id = $this->create_contract( $this->customer_id );
		// Origin order + fourteen renewals = fifteen related orders.
		for ( $i = 1; $i <= 14; $i++ ) {
			$this->create_renewal_order(
				$contract_id,
				$this->customer_id,
				[ 'date_created' => sprintf( '2026-%02d-01 00:00:00', min( $i, 12 ) ) ]
			);
		}

		$endpoints = new Endpoints();

		$page_one = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);
		$this->assertSame( 10, substr_count( $page_one, '<tr class="subscription-related-order">' ), 'Ten related orders per page.' );
		$this->assertStringContainsString( 'woocommerce-button--next', $page_one );
		$this->assertStringContainsString( Endpoints::ORDERS_PAGE_QUERY_ARG . '=2', $page_one );
		$this->assertStringNotContainsString( 'woocommerce-button--previous', $page_one );

		$_GET[ Endpoints::ORDERS_PAGE_QUERY_ARG ] = '2';
		try {
			$page_two = $this->capture(
				static function () use ( $endpoints, $contract_id ): void {
					$endpoints->render_detail( $contract_id );
				}
			);
		} finally {
			unset( $_GET[ Endpoints::ORDERS_PAGE_QUERY_ARG ] );
		}
		$this->assertSame( 5, substr_count( $page_two, '<tr class="subscription-related-order">' ), 'Page two carries the remainder.' );
		$this->assertStringContainsString( 'woocommerce-button--previous', $page_two );
		$this->assertStringNotContainsString( 'woocommerce-button--next', $page_two );
	}

	public function test_active_detail_renders_actions_sections_and_seeds_state(): void {
		$contract_id = $this->create_contract( $this->customer_id, [ 'product_name' => 'Monthly Coffee Box' ] );

		$endpoints = new Endpoints();
		$html      = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'subscription-detail-block', $html );
		$this->assertStringContainsString( 'wc-subs-lite-status-badge--active', $html );

		$this->assertStringContainsString( 'data-wp-on--click="actions.openCancelModal"', $html );
		$this->assertStringNotContainsString( 'data-wp-on--click="actions.submitHold"', $html );
		$this->assertStringNotContainsString( 'actions.submitReactivate', $html );

		$this->assert_cancel_modal_contains( 'end of your current billing cycle', $html );
		$this->assertStringContainsString( 'role="alert"', $html );
		$this->assertStringContainsString( 'data-wp-text="state.error"', $html );

		// Subscription totals: the real line item and the always-on rows; the
		// conditional rows stay hidden for an order without discount/shipping/tax.
		$this->assertStringContainsString( 'subscription-totals', $html );
		$this->assertStringContainsString( 'Monthly Coffee Box', $html );
		$this->assertStringContainsString( 'Subtotal', $html );
		$this->assertStringNotContainsString( 'Discount', $html, 'No discount row without a discount.' );

		// Addresses in WooCommerce's native my-account column layout.
		$this->assertStringContainsString( 'subscription-detail-addresses-heading', $html );
		$this->assertStringContainsString( 'u-columns woocommerce-Addresses col2-set addresses', $html );
		$this->assertStringContainsString( '>Billing</h4>', $html );
		$this->assertStringContainsString( '>Shipping</h4>', $html );
		$this->assertStringContainsString( '12 Analytical Row', $html );
		$this->assertStringContainsString( '1 Engine Court', $html );
		$this->assertStringContainsString( 'ada@example.com', $html );

		// Section order: totals, then addresses, then related orders last.
		$totals_at    = strpos( $html, 'subscription-detail-totals-heading' );
		$addresses_at = strpos( $html, 'subscription-detail-addresses' );
		$related_at   = strpos( $html, 'subscription-related-orders' );
		$this->assertIsInt( $totals_at );
		$this->assertIsInt( $addresses_at );
		$this->assertIsInt( $related_at );
		$this->assertLessThan( $addresses_at, $totals_at, 'Totals render before addresses.' );
		$this->assertLessThan( $related_at, $addresses_at, 'Addresses render before related orders.' );

		$state = $this->seeded_state();
		$this->assertSame( $contract_id, $state['contractId'] );
		$this->assertSame( 'active', $state['status'] );
		$this->assertArrayNotHasKey( 'atPeriodEnd', $state );
		$this->assertArrayNotHasKey( 'cancelCopy', $state );
		$this->assertArrayHasKey( 'i18n', $state );
		$this->assertSame( '', $state['error'] );
		$this->assertSame( rest_url( 'wc/v3/subscriptions-engine/contracts/' ), $state['restBase'], 'Actions post to the engine\'s contract routes.' );
		$this->assertSame( Package::EXTENSION_SLUG, $state['extensionSlug'], 'Actions name Lite as the owner.' );
	}

	public function test_interrupted_active_renewal_cancels_immediately_without_a_pay_button(): void {
		$id = $this->create_contract( $this->customer_id );
		$this->create_renewal_order(
			$id,
			$this->customer_id,
			[
				'status'       => 'pending',
				'cycle_status' => CycleStatus::PENDING,
			]
		);
		$html = $this->capture(
			static function () use ( $id ): void {
				( new Endpoints() )->render_detail( $id );
			}
		);

		$this->assertStringContainsString( 'wc-subs-lite-status-badge--active', $html );
		$this->assert_cancel_modal_contains( 'cancelled immediately', $html );
		$this->assertStringNotContainsString( 'subscription-needs-payment-notice', $html );
	}

	public function test_customer_cannot_cancel_while_a_billed_renewal_awaits_recovery(): void {
		$id = $this->create_contract( $this->customer_id, [ 'status' => ContractStatus::PAST_DUE ] );
		$this->create_renewal_order( $id, $this->customer_id );
		$html = $this->capture(
			static function () use ( $id ): void {
				( new Endpoints() )->render_detail( $id );
			}
		);

		$this->assertStringContainsString( 'wc-subs-lite-status-badge--past-due', $html );
		$this->assertStringNotContainsString( 'actions.openCancelModal', $html );
		$this->assertStringNotContainsString( 'wc-subscriptions-lite-cancel-modal__body', $html );
	}

	public function test_suspended_contract_allows_only_cancellation(): void {
		$contract_id = $this->create_contract( $this->customer_id, [ 'status' => ContractStatus::SUSPENDED ] );
		$endpoints   = new Endpoints();
		$html        = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'wc-subs-lite-status-badge--suspended', $html );
		$this->assertStringContainsString( 'actions.openCancelModal', $html );
		$this->assertStringNotContainsString( 'actions.submitReactivate', $html );
		$this->assertStringNotContainsString( 'Next payment date', $html );
		$this->assertStringNotContainsString( 'subscription-needs-payment-notice', $html );
		$this->assert_cancel_modal_contains( 'cancelled immediately', $html );
	}

	public function test_past_due_shows_needs_payment_notice(): void {
		$contract_id = $this->create_contract( $this->customer_id, [ 'status' => ContractStatus::PAST_DUE ] );
		$order       = $this->create_renewal_order(
			$contract_id,
			$this->customer_id,
			[
				'status'       => 'failed',
				'cycle_status' => CycleStatus::FAILED,
			]
		);

		$endpoints = new Endpoints();
		$html      = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assert_cancel_modal_contains( 'cancelled immediately', $html );
		$this->assertStringContainsString( 'subscription-needs-payment-notice', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $order->get_checkout_payment_url() ) . '"', $html );
		$message_at = strpos( $html, 'subscription-needs-payment-notice__message' );
		$pay_at     = strpos( $html, 'subscription-needs-payment-notice__pay' );
		$this->assertNotFalse( $message_at );
		$this->assertNotFalse( $pay_at );
		$this->assertLessThan( $pay_at, $message_at, 'The explanation comes before the Pay now link.' );
		$this->assertStringNotContainsString( 'subscription-needs-payment-notice__contact', $html );
		$this->assertStringNotContainsString( 'actions.submitReactivate', $html );
	}

	public function test_an_unpaid_renewal_whose_order_was_cancelled_asks_the_customer_to_get_in_touch(): void {
		$contract_id = $this->create_contract( $this->customer_id, [ 'status' => ContractStatus::PAST_DUE ] );
		$order       = $this->create_renewal_order(
			$contract_id,
			$this->customer_id,
			[
				'status'       => 'failed',
				'cycle_status' => CycleStatus::FAILED,
			]
		);
		$order->update_status( 'cancelled' );

		$endpoints = new Endpoints();
		$html      = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'subscription-needs-payment-notice', $html );
		$this->assertStringNotContainsString( esc_url( $order->get_checkout_payment_url() ), $html );
		$this->assertStringNotContainsString( 'subscription-needs-payment-notice__pay', $html );
		$this->assertStringContainsString( 'subscription-needs-payment-notice__contact', $html );
	}

	public function test_a_past_due_subscription_with_an_async_charge_says_the_payment_awaits_confirmation(): void {
		$contract_id = $this->create_contract( $this->customer_id, [ 'status' => ContractStatus::PAST_DUE ] );
		$this->create_renewal_order(
			$contract_id,
			$this->customer_id,
			[
				'status'       => 'on-hold',
				'cycle_status' => CycleStatus::PROCESSING,
			]
		);

		$endpoints = new Endpoints();
		$html      = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'subscription-needs-payment-notice--awaiting-confirmation', $html );
		$this->assertStringContainsString( 'wc-subs-lite-status-badge--on-hold', $html );
		$this->assertStringContainsString( 'wc-subs-lite-status-badge--past-due', $html );
		$this->assertStringNotContainsString( 'subscription-needs-payment-notice__pay', $html );
		$this->assertStringNotContainsString( 'subscription-needs-payment-notice__contact', $html );
		$this->assertStringNotContainsString( 'actions.submitReactivate', $html );
	}

	public function test_pending_cancellation_hides_all_lifecycle_actions(): void {
		$contract_id = $this->create_contract( $this->customer_id, [ 'status' => 'pending-cancellation' ] );

		$endpoints = new Endpoints();
		$html      = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'wc-subs-lite-status-badge--pending-cancellation', $html );
		$this->assertStringNotContainsString( 'actions.openCancelModal', $html );
		$this->assertStringNotContainsString( 'actions.submitHold', $html );
		$this->assertStringNotContainsString( 'actions.submitReactivate', $html );
	}

	public function test_unknown_and_foreign_contracts_render_not_found_identically(): void {
		$stranger_contract  = $this->create_contract( $this->create_customer() );
		$other_extension_id = $this->seed_foreign_contract( $this->customer_id );

		$endpoints = new Endpoints();

		$unknown         = $this->capture(
			static function () use ( $endpoints ): void {
				$endpoints->render_detail( 999999 );
			}
		);
		$foreign         = $this->capture(
			static function () use ( $endpoints, $stranger_contract ): void {
				$endpoints->render_detail( $stranger_contract );
			}
		);
		$other_extension = $this->capture(
			static function () use ( $endpoints, $other_extension_id ): void {
				$endpoints->render_detail( $other_extension_id );
			}
		);

		$this->assertStringContainsString( 'Subscription not found.', $unknown );
		$this->assertStringContainsString( 'Back to subscriptions', $unknown );
		$this->assertSame( $unknown, $foreign, 'Unknown and foreign-owned render byte-identical not-found.' );
		$this->assertSame( $unknown, $other_extension, 'Another extension\'s contract of the same customer renders the same not-found.' );
		$this->assertStringNotContainsString( 'subscription-detail-block', $foreign );
	}

	public function test_list_with_only_foreign_contracts_renders_the_empty_state(): void {
		$this->seed_foreign_contract( $this->customer_id );
		$this->seed_foreign_contract( $this->customer_id, [ 'status' => ContractStatus::PAST_DUE ] );

		$html = $this->capture( [ new Endpoints(), 'render_list' ] );

		$this->assertStringContainsString( 'You have no subscriptions yet.', $html );
		$this->assertStringNotContainsString( 'account-subscriptions-table', $html );
	}

	public function test_ten_lite_contracts_and_newer_foreign_ones_fit_one_page(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->seed_contract( [ 'customer_id' => $this->customer_id ] );
		}
		$this->seed_foreign_contract( $this->customer_id );
		$this->seed_foreign_contract( $this->customer_id );

		$html = $this->capture( [ new Endpoints(), 'render_list' ] );

		$this->assertSame( 10, substr_count( $html, '<tr class="subscription">' ) );
		$this->assertStringNotContainsString( 'woocommerce-button--next', $html, 'Foreign rows do not fill the next-page probe.' );
	}

	public function test_eleven_lite_contracts_interleaved_with_foreign_ones_spill_to_page_two(): void {
		$lite_ids    = [];
		$foreign_ids = [];
		for ( $i = 0; $i < 11; $i++ ) {
			$foreign_ids[] = $this->seed_foreign_contract( $this->customer_id );
			$lite_ids[]    = $this->seed_contract( [ 'customer_id' => $this->customer_id ] );
		}
		$foreign_ids[] = $this->seed_foreign_contract( $this->customer_id );

		$endpoints = new Endpoints();
		$page_one  = $this->capture( [ $endpoints, 'render_list' ] );
		$page_two  = $this->capture(
			static function () use ( $endpoints ): void {
				$endpoints->render_list( '2' );
			}
		);

		$this->assertSame( 10, substr_count( $page_one, '<tr class="subscription">' ) );
		$this->assertStringContainsString( 'woocommerce-button--next', $page_one );
		$this->assertSame( 1, substr_count( $page_two, '<tr class="subscription">' ), 'Page two holds the one remaining Lite row.' );
		$this->assertStringContainsString( Endpoints::DETAIL_ENDPOINT . '/' . min( $lite_ids ) . '/', $page_two );
		$this->assertStringNotContainsString( 'woocommerce-button--next', $page_two );
		foreach ( $foreign_ids as $foreign_id ) {
			$this->assertStringNotContainsString( Endpoints::DETAIL_ENDPOINT . '/' . $foreign_id . '/', $page_one . $page_two );
		}
	}

	public function test_a_guest_list_renders_the_empty_state(): void {
		$this->create_contract( $this->customer_id );
		wp_set_current_user( 0 );

		$html = $this->capture( [ new Endpoints(), 'render_list' ] );

		$this->assertStringContainsString( 'You have no subscriptions yet.', $html );
	}

	public function test_a_failed_list_read_renders_the_error_notice_not_the_empty_state(): void {
		$this->create_contract( $this->customer_id );
		$this->capture_log();

		$this->fail_next_query( '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . '\s+WHERE customer_id/' );
		$html = $this->capture( [ new Endpoints(), 'render_list' ] );

		$this->assertStringContainsString( 'Your subscriptions could not be loaded. Please try again later.', $html );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $html );
		$this->assertStringNotContainsString( 'wc-subs-lite-status-badge', $html, 'No list rows.' );
		$this->assertStringNotContainsString( 'You have no subscriptions yet.', $html, 'Not the empty state.' );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	public function test_a_failed_detail_read_renders_the_error_notice_not_not_found(): void {
		$contract_id = $this->create_contract( $this->customer_id );
		$endpoints   = new Endpoints();
		$this->capture_log();

		$this->fail_next_query( '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . ' /' );
		$html = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'Your subscriptions could not be loaded. Please try again later.', $html );
		$this->assertStringNotContainsString( 'Subscription not found.', $html );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $html );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	public function test_a_failed_read_of_the_saved_terms_on_the_detail_page_renders_the_error_notice(): void {
		$contract_id = $this->create_contract( $this->customer_id );
		$endpoints   = new Endpoints();
		$this->capture_log();

		$this->fail_next_query( self::snapshot_read() );
		$html = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'Your subscriptions could not be loaded. Please try again later.', $html );
		$this->assertStringNotContainsString( 'subscription-detail-block', $html );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $html );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	public function test_a_failed_related_orders_read_renders_the_error_notice(): void {
		$contract_id = $this->create_contract( $this->customer_id );
		$endpoints   = new Endpoints();
		$this->capture_log();

		// The first cycle read determines cancellation timing. The next loads the related orders.
		$this->fail_next_query( '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES ), '/' ) . ' WHERE contract_id/', 1 );
		$html = $this->capture(
			static function () use ( $endpoints, $contract_id ): void {
				$endpoints->render_detail( $contract_id );
			}
		);

		$this->assertStringContainsString( 'Your subscriptions could not be loaded. Please try again later.', $html );
		$this->assertStringNotContainsString( 'subscription-detail-block', $html );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $html );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}
}
