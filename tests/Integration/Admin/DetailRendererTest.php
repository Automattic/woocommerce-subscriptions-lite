<?php
/**
 * Integration tests for the detail-screen meta-box registration.
 *
 * Asserts the screen registers the section boxes in the order-edit arrangement:
 * details -> addresses -> items -> billing history -> history in the main column, actions +
 * schedule + customer on the side.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Admin\DetailRenderer;
use Automattic\WooCommerce\SubscriptionsLite\Admin\Formatting;
use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WP_HTML_Tag_Processor;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\DetailRenderer
 */
final class DetailRendererTest extends LiteIntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/post.php';
	}

	public function test_setup_registers_boxes_like_the_order_edit_screen(): void {
		$customer = $this->create_customer();
		$id       = $this->create_contract( $customer );

		set_current_screen( 'subscriptions_page_wc-subscriptions-lite' );
		DetailRenderer::setup( $id );

		$screen = get_current_screen();
		$this->assertNotNull( $screen );

		global $wp_meta_boxes;
		$boxes = $wp_meta_boxes[ $screen->id ] ?? [];

		$normal_high = array_keys( $boxes['normal']['high'] ?? [] );
		$this->assertContains( 'wc-subs-lite-data', $normal_high );
		$this->assertContains( 'wc-subs-lite-items', $normal_high );
		$this->assertContains( 'wc-subs-lite-addresses', $normal_high );

		$data_pos      = array_search( 'wc-subs-lite-data', $normal_high, true );
		$items_pos     = array_search( 'wc-subs-lite-items', $normal_high, true );
		$addresses_pos = array_search( 'wc-subs-lite-addresses', $normal_high, true );
		$this->assertLessThan( $addresses_pos, $data_pos, 'Details register before addresses.' );
		$this->assertLessThan( $items_pos, $addresses_pos, 'Addresses register before items, so the column reads details -> addresses -> items.' );

		$normal_default = $boxes['normal']['default'] ?? [];
		$this->assertSame( 'Billing history', $normal_default['wc-subs-lite-history']['title'] ?? null );
		$this->assertSame( 'History', $normal_default[ DetailRenderer::HISTORY_BOX_ID ]['title'] ?? null );
		$default_keys = array_keys( $normal_default );
		$this->assertLessThan(
			array_search( DetailRenderer::HISTORY_BOX_ID, $default_keys, true ),
			array_search( 'wc-subs-lite-history', $default_keys, true ),
			'The History box follows Billing history.'
		);
		$this->assertArrayHasKey( 'wc-subs-lite-actions', $boxes['side']['high'] ?? [] );
		$this->assertArrayHasKey( 'wc-subs-lite-schedule', $boxes['side']['default'] ?? [] );
		$this->assertArrayHasKey( 'wc-subs-lite-customer', $boxes['side']['default'] ?? [] );
	}

	public function test_hidden_detail_ids_render_as_missing(): void {
		$custom = $this->seed_contract();
		$this->store_raw_status( $custom, 'extra-status' );
		$draft = $this->seed_contract( [ 'status' => ContractStatus::DRAFT ] );

		foreach ( [ $draft, $custom ] as $id ) {
			$html = $this->render_detail( $id );
			$this->assertStringContainsString( 'Subscription #' . $id . ' not found.', $html );
			$this->assertStringNotContainsString( 'poststuff', $html );
		}
	}

	public function test_visible_foreign_contract_is_read_only(): void {
		$id   = $this->seed_foreign_contract( $this->create_customer() );
		$html = $this->render_detail( $id );

		$this->assertStringContainsString( 'Subscription #' . $id, $html );
		$this->assertStringContainsString( 'wc-subs-lite-status-badge--active', $html );
		$this->assertStringNotContainsString( PageController::ACTION_RENEW_NOW, $html );
		$this->assertStringNotContainsString( PageController::ACTION_SUSPEND, $html );
		$this->assertStringNotContainsString( PageController::ACTION_CANCEL, $html );
		$this->assertStringNotContainsString( PageController::ACTION_ADD_NOTE, $html );
	}

	/**
	 * @testWith ["active", true, true]
	 *           ["past-due", false, true]
	 *           ["suspended", false, true]
	 *           ["pending-cancellation", false, true]
	 *           ["cancelled", false, false]
	 *           ["expired", false, false]
	 *
	 * @param string $status      Contract status.
	 * @param bool   $can_suspend Whether the page offers Suspend.
	 * @param bool   $can_cancel  Whether the page offers Cancel.
	 */
	public function test_suspend_and_cancel_are_offered_by_status( string $status, bool $can_suspend, bool $can_cancel ): void {
		$html = $this->render_detail( $this->seed_contract( [ 'status' => $status ] ) );

		$this->assertSame( $can_suspend ? 1 : 0, substr_count( $html, 'value="' . PageController::ACTION_SUSPEND . '"' ) );
		$this->assertSame( $can_cancel ? 1 : 0, substr_count( $html, 'value="' . PageController::ACTION_CANCEL . '"' ) );
	}

	public function test_a_draft_gets_no_suspend_or_cancel_form(): void {
		$draft = $this->get_contract( $this->seed_contract( [ 'status' => ContractStatus::DRAFT ] ) );

		$this->assertSame( '', PageController::get_suspend_form( $draft ) );
		$this->assertSame( '', PageController::get_cancel_form( $draft ) );
	}

	public function test_suspend_and_cancel_name_the_subscription_and_the_action(): void {
		$contract = $this->get_contract( $this->seed_contract() );

		$suspend = new WP_HTML_Tag_Processor( PageController::get_suspend_form( $contract ) );
		$this->assertTrue( $suspend->next_tag( 'form' ) );
		$this->assertSame( sprintf( 'This suspends subscription #%d immediately. It will not renew while it is suspended.', $contract->get_id() ), $suspend->get_attribute( 'data-wcsl-confirm' ) );
		$this->assertSame( 'Suspend subscription', $suspend->get_attribute( 'data-wcsl-confirm-button' ) );
		$this->assertTrue( $suspend->next_tag( 'button' ) );
		$this->assertSame( sprintf( 'Suspend: subscription #%d', $contract->get_id() ), $suspend->get_attribute( 'aria-label' ) );

		$cancel = new WP_HTML_Tag_Processor( PageController::get_cancel_form( $contract ) );
		$this->assertTrue( $cancel->next_tag( 'form' ) );
		$this->assertSame( sprintf( 'Cancel subscription #%d immediately? This cannot be undone.', $contract->get_id() ), $cancel->get_attribute( 'data-wcsl-confirm' ) );
		$this->assertSame( 'Cancel subscription', $cancel->get_attribute( 'data-wcsl-confirm-button' ) );
		$this->assertTrue( $cancel->next_tag( 'button' ) );
		$this->assertSame( sprintf( 'Cancel: subscription #%d', $contract->get_id() ), $cancel->get_attribute( 'aria-label' ) );
	}

	public function test_stopped_subscriptions_hide_a_stored_next_payment_date(): void {
		foreach ( [ ContractStatus::SUSPENDED, ContractStatus::PAST_DUE ] as $status ) {
			$id   = $this->seed_contract( [ 'status' => $status ] );
			$html = $this->render_detail( $id );

			$this->assertStringContainsString( 'Next payment', $html );
			$this->assertStringNotContainsString( Formatting::date( '2099-01-01 00:00:00' ), $html );
			$this->assertStringNotContainsString( PageController::ACTION_RENEW_NOW, $html );
		}
	}

	public function test_renew_now_targets_the_displayed_cycle_for_active_and_past_due_subscriptions(): void {
		$customer = $this->create_customer();
		$cycles   = [
			ContractStatus::ACTIVE   => CycleStatus::BILLED,
			ContractStatus::PAST_DUE => CycleStatus::FAILED,
		];
		foreach ( $cycles as $status => $cycle_status ) {
			$id = $this->create_contract( $customer, [ 'status' => $status ] );
			if ( ContractStatus::PAST_DUE === $status ) {
				$this->create_renewal_order(
					$id,
					$customer,
					[
						'status'       => OrderStatus::FAILED,
						'cycle_status' => $cycle_status,
					]
				);
			}

			$html = $this->render_detail( $id );
			$head = Cycles::get_latest( $id );
			$this->assertStringContainsString( PageController::ACTION_RENEW_NOW, $html );
			$this->assertStringContainsString( 'name="expected_status" value="' . $status . '"', $html );
			$this->assertStringContainsString( 'name="expected_cycle_id" value="' . $head->get_id() . '"', $html );
			$this->assertStringContainsString( 'name="expected_cycle_status" value="' . $cycle_status . '"', $html );
			$this->assertStringContainsString( 'name="expected_attempt" value="1"', $html );
		}
	}

	public function test_locked_contract_renders_the_in_progress_notice(): void {
		$id   = $this->create_contract( $this->create_customer() );
		$lock = $this->hold_lock( $id, RenewalProcessor::OPERATION );

		try {
			$html = $this->render_detail( $id );
		} finally {
			$lock->release();
		}

		$this->assertStringContainsString( 'wc-subs-lite-lock-notice', $html );
		$this->assertStringContainsString( sprintf( 'Another change to subscription #%d is in progress (renewal). Try again after ', $id ), $html );
	}

	public function test_unlocked_contract_renders_no_in_progress_notice(): void {
		$id = $this->create_contract( $this->create_customer() );

		$html = $this->render_detail( $id );

		$this->assertStringContainsString( 'Subscription #' . $id, $html );
		$this->assertStringNotContainsString( 'wc-subs-lite-lock-notice', $html );
	}

	/**
	 * @testWith [1, true]
	 *           [0, false]
	 *
	 * @param int  $newer_by How much newer than this plugin's the version of the saved terms is.
	 * @param bool $warns    Whether the screen warns.
	 */
	public function test_terms_saved_by_a_newer_version_show_a_warning( int $newer_by, bool $warns ): void {
		$id = $this->create_contract( $this->create_customer() );
		$this->link_terms( $id, Package::EXTENSION_SLUG, PlanSnapshot::SCHEMA_VERSION + $newer_by );

		$html        = $this->render_detail( $id );
		$has_warning = false !== strpos( $html, 'saved by a newer version of the plugin' );

		$this->assertStringContainsString( 'Subscription #' . $id, $html );
		$this->assertSame( $warns, $has_warning );
	}

	public function test_no_terms_show_no_newer_version_warning(): void {
		$id = $this->create_contract( $this->create_customer() );
		$this->remove_terms( $id );

		$this->assertStringNotContainsString( 'newer version', $this->render_detail( $id ) );
	}

	public function test_another_extensions_terms_show_no_newer_version_warning(): void {
		$id = $this->seed_foreign_contract( $this->create_customer() );
		$this->link_terms( $id, self::FOREIGN_EXTENSION_SLUG, PlanSnapshot::SCHEMA_VERSION + 1 );

		$html = $this->render_detail( $id );

		$this->assertStringContainsString( 'Subscription #' . $id, $html );
		$this->assertStringNotContainsString( 'newer version', $html );
	}

	/**
	 * Link terms saved in `$schema_version` to a contract.
	 *
	 * @param int    $id             Contract id.
	 * @param string $extension_slug The contract's owner.
	 * @param int    $schema_version Payload version.
	 */
	private function link_terms( int $id, string $extension_slug, int $schema_version ): void {
		$this->link_plan_snapshot_with_lock(
			$id,
			[
				'extension_slug' => $extension_slug,
				'schema_version' => $schema_version,
				'payload'        => PlanSnapshot::from_plan( $this->make_plan() )->to_payload(),
			]
		);
	}

	public function test_a_collapsed_history_box_opens_while_a_note_outcome_waits(): void {
		$id      = $this->create_contract( $this->create_customer() );
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );
		set_current_screen( 'subscriptions_page_wc-subscriptions-lite' );
		$screen_id = get_current_screen()->id;
		update_user_option( $user_id, 'closedpostboxes_' . $screen_id, [ DetailRenderer::HISTORY_BOX_ID ] );

		$this->assertSame( 'closed', postbox_classes( DetailRenderer::HISTORY_BOX_ID, $screen_id ), 'The box starts collapsed.' );

		set_transient(
			'woocommerce_subscriptions_lite_note_notice_' . $user_id . '_' . $id,
			[
				'type'    => 'success',
				'message' => 'Note added.',
				'invalid' => false,
			],
			60
		);
		DetailRenderer::setup( $id );

		$this->assertSame( '', postbox_classes( DetailRenderer::HISTORY_BOX_ID, $screen_id ) );
		$this->assertSame( [ DetailRenderer::HISTORY_BOX_ID ], get_user_option( 'closedpostboxes_' . $screen_id, $user_id ), 'The saved state is kept.' );
	}

	public function test_a_hidden_history_box_shows_while_a_note_outcome_waits(): void {
		$id      = $this->create_contract( $this->create_customer() );
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $user_id );
		set_current_screen( 'subscriptions_page_wc-subscriptions-lite' );
		$screen = get_current_screen();
		update_user_option( $user_id, 'metaboxhidden_' . $screen->id, [ DetailRenderer::HISTORY_BOX_ID, 'wc-subs-lite-items' ] );

		$this->assertContains( DetailRenderer::HISTORY_BOX_ID, get_hidden_meta_boxes( $screen ), 'The box starts hidden.' );

		set_transient(
			'woocommerce_subscriptions_lite_note_notice_' . $user_id . '_' . $id,
			[
				'type'    => 'error',
				'message' => 'The note is empty. Type a note before adding it.',
				'invalid' => true,
			],
			60
		);
		DetailRenderer::setup( $id );

		$this->assertSame( [ 'wc-subs-lite-items' ], get_hidden_meta_boxes( $screen ), 'Only the History box is shown; other hidden boxes stay hidden.' );
		$this->assertSame( [ DetailRenderer::HISTORY_BOX_ID, 'wc-subs-lite-items' ], get_user_option( 'metaboxhidden_' . $screen->id, $user_id ), 'The saved preference is kept.' );
	}

	/**
	 * Render the detail screen for a contract as an administrator.
	 *
	 * @param int $id Contract id.
	 */
	private function render_detail( int $id ): string {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'subscriptions_page_wc-subscriptions-lite' );

		DetailRenderer::setup( $id );
		ob_start();
		DetailRenderer::render( $id );
		return (string) ob_get_clean();
	}
}
