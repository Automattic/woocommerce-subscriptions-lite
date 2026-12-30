<?php
/**
 * Integration tests for the History meta box: entry rows (label, local time, actor, escaped
 * note text), paging with one entry past the page, the empty state and the add-note form.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes\History;
use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History as LifecycleHistory;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementRecord;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement\AgreementRecordTest;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes\History
 */
final class HistoryMetaBoxTest extends LiteIntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		unset( $_GET[ History::PAGE_ARG ] );
		parent::tear_down();
	}

	public function test_a_contract_with_no_entries_shows_the_empty_state_and_the_form(): void {
		$contract_id = $this->seed_contract();

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( 'Nothing has been recorded for this subscription yet.', $html );
		$this->assertStringNotContainsString( '<table', $html );
		$this->assertStringContainsString( 'name="action" value="' . PageController::ACTION_ADD_NOTE . '"', $html );
		$this->assertStringContainsString( 'name="contract_id" value="' . $contract_id . '"', $html );
		$this->assertStringContainsString( 'name="wcsl_note"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
	}

	public function test_known_types_show_their_label_and_an_unknown_type_its_slug(): void {
		$contract_id = $this->seed_contract();
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_RENEWAL_FAILED );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_PAST_DUE );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_REACTIVATED );
		$this->add_entry( $contract_id, 'gift-card-applied' );

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( 'Renewal failed', $html );
		$this->assertStringContainsString( 'Subscription became past due', $html );
		$this->assertStringContainsString( 'Subscription reactivated', $html );
		$this->assertStringContainsString( 'gift-card-applied', $html );
	}

	public function test_note_text_is_escaped_and_keeps_its_line_breaks(): void {
		$contract_id = $this->seed_contract();
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_NOTE, [ 'text' => "<script>alert(1)</script>\nSecond line & more" ] );

		$html = $this->render_box( $contract_id );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;<br />', $html );
		$this->assertStringContainsString( 'Second line &amp; more', $html );
	}

	public function test_an_agreement_entry_opens_the_record_as_the_customer_saw_it(): void {
		$contract_id = $this->seed_contract();
		$order       = wc_create_order();
		$this->set_store_timezone( 'Europe/Berlin' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_AGREEMENT, AgreementRecordTest::payload( [ 'order_id' => $order->get_id() ] ), LifecycleHistory::ROLE_CUSTOMER, 1 );

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( 'Subscription terms agreed', $html );
		$this->assertStringContainsString( '<details class="wc-subs-lite-agreement-record">', $html );
		$this->assertStringContainsString( '<dt>Agreed on</dt>', $html );
		$this->assertStringContainsString( '<dd>2026-01-15 11:30</dd>', $html, 'The moment of the agreement, in the site time zone.' );
		$this->assertStringContainsString( '<dd>Checkout</dd>', $html );
		$this->assertMatchesRegularExpression( sprintf( '~<dd><a href="[^"]*page=wc-orders[^"]*id=%1$d">#%1$d</a></dd>~', $order->get_id() ), $html );
		$this->assertStringContainsString( '<dd>Selecting the order button &quot;Pay now&quot;</dd>', $html );
		$this->assertStringContainsString( '<dd>Setting off; the agreement sentence was shown instead</dd>', $html );
		$this->assertStringContainsString( '<dd>$18.00 / month</dd>', $html );
		$this->assertStringContainsString( '<dd>February 15, 2026</dd>', $html );
		$this->assertStringNotContainsString( 'Length shown', $html, 'No end, no length.' );
		$this->assertStringContainsString( '<p>Your cart renews. You can cancel any time from <a href="https://example.com/my-account/subscriptions/">your account</a>.</p>', $html, 'The texts as shown, links included.' );
		$this->assertStringContainsString( '<p>By selecting Pay now, you expressly agree to these charges.</p>', $html );
		$this->assertStringContainsString( '<td>Customer</td>', $html );
	}

	public function test_an_agreement_without_a_reported_label_or_with_an_end_says_so(): void {
		$contract_id = $this->seed_contract();
		$this->add_entry(
			$contract_id,
			LifecycleHistory::TYPE_AGREEMENT,
			AgreementRecordTest::payload(
				[
					'agreed_by.label_from_page' => false,
					'summary.max_cycles'        => 12,
					'summary.final_payment_gmt' => '2027-01-15 10:30:00',
					'summary.shown.length'      => '12 payments, last one on January 15, 2027',
				]
			)
		);

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( 'labelled &quot;Pay now&quot; by the store (the page did not report the label it showed)', $html );
		$this->assertStringContainsString( '<dt>Length shown</dt>', $html );
		$this->assertStringContainsString( '<dd>12 payments, last one on January 15, 2027</dd>', $html );
		$this->assertStringContainsString( '<dd>-</dd>', $html, 'An order the record is not tied to.' );
	}

	public function test_an_agreement_that_cannot_be_read_says_so_without_its_content(): void {
		$contract_id = $this->seed_contract();
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_AGREEMENT, AgreementRecordTest::payload( [ 'page' => '<b>somewhere</b>' ] ) );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_AGREEMENT, AgreementRecordTest::payload( [ 'schema_version' => AgreementRecord::SCHEMA_VERSION + 1 ] ) );

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( 'This record could not be read.', $html );
		$this->assertStringContainsString( 'This record was saved by a newer version of the plugin and cannot be shown by this one.', $html );
		$this->assertStringNotContainsString( '<details', $html );
		$this->assertStringNotContainsString( 'somewhere', $html );
	}

	public function test_an_agreement_of_another_extension_shows_its_slug_only(): void {
		$contract_id = $this->seed_foreign_contract( 1 );
		$entry       = Contracts::add_history_entry(
			$contract_id,
			[
				'extension_slug' => self::FOREIGN_EXTENSION_SLUG,
				'type'           => LifecycleHistory::TYPE_AGREEMENT,
				'payload'        => AgreementRecordTest::payload(),
			]
		);
		$this->assertNotNull( $entry );

		$html = $this->render_box( $contract_id );

		$this->assertStringNotContainsString( '<details', $html );
		$this->assertStringNotContainsString( 'Pay now', $html );
	}

	public function test_a_text_on_an_entry_that_is_not_a_note_is_not_shown(): void {
		$contract_id = $this->seed_contract();
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_PAST_DUE, [ 'text' => 'Not a note' ] );

		$this->assertStringNotContainsString( 'Not a note', $this->render_box( $contract_id ) );
	}

	public function test_the_actor_shows_the_customer_the_store_managers_name_or_the_system(): void {
		$contract_id = $this->seed_contract();
		$manager_id  = self::factory()->user->create(
			[
				'role'         => 'shop_manager',
				'display_name' => 'Morgan Manager',
			]
		);
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_CANCELLED, [], LifecycleHistory::ROLE_CUSTOMER, 1 );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_CANCELLED, [], LifecycleHistory::ROLE_MERCHANT, $manager_id );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_RENEWAL_PAID, [], LifecycleHistory::ROLE_SYSTEM, null );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_REACTIVATED, [], LifecycleHistory::ROLE_MERCHANT, 999999 );

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( '<td>Customer</td>', $html );
		$this->assertStringContainsString( '<td>Morgan Manager</td>', $html );
		$this->assertStringContainsString( '<td>System</td>', $html );
		$this->assertStringContainsString( '<td>Store manager</td>', $html, 'A deleted store manager falls back to the role.' );
	}

	public function test_entries_show_their_time_in_the_site_time_zone_and_formats(): void {
		$this->set_store_timezone( 'Europe/Berlin' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		$contract_id = $this->seed_contract();
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_PAST_DUE );
		$gmt       = Contracts::get_history( $contract_id )[0]->get_date_created_gmt();
		$timestamp = (int) strtotime( $gmt . ' UTC' );

		$html = $this->render_box( $contract_id );

		$local = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) )->format( 'Y-m-d H:i' );
		$this->assertNotSame( gmdate( 'Y-m-d H:i', $timestamp ), $local );
		$this->assertStringContainsString( '<td>' . $local . '</td>', $html );
	}

	public function test_entries_are_listed_newest_first(): void {
		$contract_id = $this->seed_contract();
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_NOTE, [ 'text' => 'First note' ] );
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_NOTE, [ 'text' => 'Second note' ] );

		$html = $this->render_box( $contract_id );

		$this->assertLessThan( strpos( $html, 'First note' ), strpos( $html, 'Second note' ) );
	}

	public function test_a_full_page_with_no_older_entry_shows_no_paging_links(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, History::PER_PAGE );

		$html = $this->render_box( $contract_id );

		$this->assertSame( History::PER_PAGE, substr_count( $html, 'class="wc-subs-lite-contract-history-note"' ) );
		$this->assertStringNotContainsString( 'Older entries', $html );
		$this->assertStringNotContainsString( 'Newer entries', $html );
	}

	public function test_a_21st_entry_adds_an_older_link_to_the_next_page(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, History::PER_PAGE + 1 );

		$html = $this->render_box( $contract_id );

		$this->assertSame( History::PER_PAGE, substr_count( $html, 'class="wc-subs-lite-contract-history-note"' ) );
		$this->assertStringContainsString( '>Note 21<', $html );
		$this->assertStringNotContainsString( '>Note 1<', $html, 'The oldest entry is on the next page.' );
		$this->assertStringContainsString( 'Older entries', $html );
		$this->assertStringContainsString(
			esc_url(
				PageController::page_url(
					[
						'action'          => 'view',
						'id'              => $contract_id,
						History::PAGE_ARG => 2,
					]
				)
			),
			$html
		);
		$this->assertStringNotContainsString( 'Newer entries', $html );
	}

	public function test_the_next_page_starts_after_the_first_page(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, History::PER_PAGE + 1 );
		$_GET[ History::PAGE_ARG ] = '2';

		$html = $this->render_box( $contract_id );

		$this->assertSame( 1, substr_count( $html, 'class="wc-subs-lite-contract-history-note"' ) );
		$this->assertStringContainsString( '>Note 1<', $html );
		$this->assertStringNotContainsString( 'Older entries', $html );
		$this->assertStringContainsString( 'Newer entries', $html );
		$this->assertStringNotContainsString( History::PAGE_ARG . '=1', $html, 'The newest page carries no paging arg.' );
	}

	public function test_an_invalid_page_shows_the_first_page(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, 1 );
		$_GET[ History::PAGE_ARG ] = 'zero';

		$this->assertStringContainsString( '>Note 1<', $this->render_box( $contract_id ) );
	}

	public function test_a_negative_page_shows_the_first_page(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, History::PER_PAGE + 1 );
		$_GET[ History::PAGE_ARG ] = '-3';

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( '>Note 21<', $html );
		$this->assertStringNotContainsString( 'Newer entries', $html );
	}

	public function test_a_huge_page_shows_no_older_entries_without_a_read_error(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, 1 );
		$this->capture_log();
		$_GET[ History::PAGE_ARG ] = '99999999999999999999';

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( 'No older entries.', $html );
		$this->assertStringNotContainsString( 'History could not be loaded.', $html );
		$this->assertFalse( $this->has_logged( 'Admin subscription history entries could not be loaded' ) );
	}

	public function test_a_page_past_the_end_links_back_to_the_newest_entries(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, 1 );
		$_GET[ History::PAGE_ARG ] = '5';

		$html = $this->render_box( $contract_id );

		$this->assertStringContainsString( 'No older entries.', $html );
		$this->assertStringNotContainsString( 'Newer entries', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $this->page_url( $contract_id, 1 ) ) . '">Newest entries</a>', $html );
	}

	public function test_a_middle_page_links_to_the_newer_and_the_older_page(): void {
		$contract_id = $this->seed_contract();
		$this->add_notes( $contract_id, 2 * History::PER_PAGE + 1 );
		$_GET[ History::PAGE_ARG ] = '2';

		$html = $this->render_box( $contract_id );

		$this->assertSame( History::PER_PAGE, substr_count( $html, 'class="wc-subs-lite-contract-history-note"' ) );
		$this->assertStringContainsString( '>Note 21<', $html );
		$this->assertStringContainsString( '>Note 2<', $html );
		$this->assertStringNotContainsString( '>Note 22<', $html );
		$this->assertStringNotContainsString( '>Note 1<', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $this->page_url( $contract_id, 1 ) ) . '">Newer entries</a>', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $this->page_url( $contract_id, 3 ) ) . '">Older entries</a>', $html );
		$this->assertStringContainsString( '#wc-subs-lite-contract-history', $this->page_url( $contract_id, 1 ) );
	}

	public function test_another_extensions_contract_shows_raw_entries_and_no_form(): void {
		$contract_id = $this->seed_foreign_contract( $this->create_customer() );
		$manager_id  = self::factory()->user->create(
			[
				'role'         => 'shop_manager',
				'display_name' => 'Morgan Manager',
			]
		);
		$entry       = Contracts::add_history_entry(
			$contract_id,
			[
				'extension_slug' => self::FOREIGN_EXTENSION_SLUG,
				'type'           => LifecycleHistory::TYPE_NOTE,
				'payload'        => [
					'actor' => [
						'role'    => LifecycleHistory::ROLE_MERCHANT,
						'user_id' => $manager_id,
					],
					'text'  => 'Foreign text',
				],
			]
		);
		$this->assertNotNull( $entry );

		$html = $this->render_box( $contract_id );

		$this->assertMatchesRegularExpression( '#<td>\s*' . LifecycleHistory::TYPE_NOTE . '\s*</td>#', $html, 'The type shows its slug.' );
		$this->assertStringNotContainsString( '>Note<', $html );
		$this->assertStringNotContainsString( 'Foreign text', $html );
		$this->assertStringNotContainsString( 'Morgan Manager', $html );
		$this->assertStringContainsString( '<td>-</td>', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_dates_use_woocommerces_date_and_time_formats(): void {
		$contract_id = $this->seed_contract();
		$this->add_entry( $contract_id, LifecycleHistory::TYPE_PAST_DUE );
		add_filter(
			'woocommerce_date_format',
			static function (): string {
				return '\W\C\D';
			}
		);
		add_filter(
			'woocommerce_time_format',
			static function (): string {
				return '\W\C\T';
			}
		);

		$this->assertStringContainsString( '<td>WCD WCT</td>', $this->render_box( $contract_id ) );
	}

	public function test_a_failed_read_shows_a_notice_logs_and_keeps_the_form(): void {
		$contract_id = $this->seed_contract();
		$this->capture_log();
		$contract = $this->get_contract( $contract_id );
		$this->fail_next_query( '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_HISTORY ), '/' ) . ' /' );

		ob_start();
		History::output( $contract );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'History could not be loaded.', $html );
		$this->assertStringContainsString( 'name="wcsl_note"', $html );
		$this->assertSame( [ Package::EXTENSION_SLUG ], $this->logged_sources_of( 'Admin subscription history entries could not be loaded for #' . $contract_id ) );
	}

	/**
	 * The detail-page URL of a history page, anchored on the box.
	 *
	 * @param int $contract_id Contract id.
	 * @param int $page        1-based page.
	 */
	private function page_url( int $contract_id, int $page ): string {
		$args = [
			'action' => 'view',
			'id'     => $contract_id,
		];
		if ( $page > 1 ) {
			$args[ History::PAGE_ARG ] = $page;
		}

		return PageController::page_url( $args ) . '#wc-subs-lite-contract-history';
	}

	/**
	 * Render the box for a contract.
	 *
	 * @param int $contract_id Contract id.
	 */
	private function render_box( int $contract_id ): string {
		$contract = $this->get_contract( $contract_id );

		ob_start();
		History::output( $contract );
		return (string) ob_get_clean();
	}

	/**
	 * Add `$count` notes, "Note 1" (oldest) to "Note {$count}".
	 *
	 * @param int $contract_id Contract id.
	 * @param int $count       Number of notes.
	 */
	private function add_notes( int $contract_id, int $count ): void {
		for ( $i = 1; $i <= $count; $i++ ) {
			$this->add_entry( $contract_id, LifecycleHistory::TYPE_NOTE, [ 'text' => 'Note ' . $i ] );
		}
	}

	/**
	 * Add a Lite history entry straight through the engine facade.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param string               $type        Entry type.
	 * @param array<string, mixed> $payload     Payload beyond the actor.
	 * @param string               $role        Actor role.
	 * @param int|null             $user_id     Actor user id.
	 */
	private function add_entry( int $contract_id, string $type, array $payload = [], string $role = LifecycleHistory::ROLE_SYSTEM, ?int $user_id = null ): void {
		$entry = Contracts::add_history_entry(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'type'           => $type,
				'payload'        => [
					'actor' => [
						'role'    => $role,
						'user_id' => $user_id,
					],
				] + $payload,
			]
		);
		$this->assertNotNull( $entry );
	}
}
