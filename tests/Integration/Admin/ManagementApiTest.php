<?php
/** Integration checks for the merchant REST application. */
declare( strict_types=1 );
namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Admin\ManagementApi;
use Automattic\WooCommerce\SubscriptionsLite\Admin\SubscriptionList;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WP_REST_Request;
use WP_REST_Response;

final class ManagementApiTest extends LiteIntegrationTestCase {
	private $manager;

	public function set_up(): void {
		parent::set_up();
		$this->manager = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $this->manager );
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		SubscriptionList::clear_cache();
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		SubscriptionList::clear_cache();
		parent::tear_down();
	}

	private function request( string $method, string $path, array $data = [], bool $nonce = true ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . ManagementApi::NAMESPACE . $path );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( 'GET' === $method ) {
			$request->set_query_params( $data );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $data ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function fixture(): int {
		return $this->create_contract( $this->create_customer(), [ 'date_paid' => '2099-01-15 10:00:00', 'payment_method' => 'cod', 'with_saved_method' => true ] );
	}

	private function review( array $ids, string $action = 'cancel', array $input = [ 'timing' => 'now' ] ): array {
		$response = $this->request( 'POST', '/review', compact( 'ids', 'action', 'input' ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}

	public function test_all_management_requests_require_capability_and_rest_nonce(): void {
		$id = $this->fixture();
		foreach ( [ [ 'GET', '/subscriptions' ], [ 'GET', '/products' ], [ 'GET', '/subscriptions/' . $id ], [ 'POST', '/subscriptions/' . $id . '/notes' ] ] as [ $method, $path ] ) {
			$this->assertSame( 403, $this->request( $method, $path, [ 'text' => 'Private note' ], false )->get_status() );
		}
		wp_set_current_user( $this->get_contract( $id )->get_customer_id() );
		$this->assertSame( 403, $this->request( 'GET', '/subscriptions/' . $id )->get_status() );
		$this->assertSame( 403, $this->request( 'POST', '/review', [ 'ids'=>[$id], 'action'=>'cancel', 'input'=>['timing'=>'now'] ] )->get_status() );
	}

	public function test_list_filters_pagination_analytics_and_detail_are_complete(): void {
		$id = $this->fixture();
		$this->fixture();
		$foreign = $this->seed_foreign_contract( $this->create_customer() );
		$response = $this->request( 'GET', '/subscriptions', [ 'per_page' => 1 ] );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 2, $data['total_pages'] );
		$this->assertCount( 1, $data['items'] );
		$this->assertSame( 30, $data['analytics']['period'] );
		$this->assertArrayHasKey( 'new', $data['analytics']['counts'] );
		$this->assertNotEmpty( $data['filters']['products'] );
		$this->assertNotContains( $foreign, array_column( $data['items'], 'id' ) );
		$detail = $this->request( 'GET', '/subscriptions/' . $id );
		$this->assertSame( 200, $detail->get_status(), wp_json_encode( $detail->get_data() ) );
		foreach ( [ 'items', 'addresses', 'billing', 'history', 'orders', 'countries', 'states', 'actions', 'flags', 'coupon_codes' ] as $key ) {
			$this->assertArrayHasKey( $key, $detail->get_data() );
		}
		$this->assertSame( 1, $detail->get_data()['billing']['payments'] );
		$this->assertSame( 404, $this->request( 'GET', '/subscriptions/' . $foreign )->get_status() );
		$search = $this->request( 'GET', '/subscriptions', [ 'search' => '#' . $id, 'status' => 'active' ] )->get_data();
		$this->assertSame( [ $id ], array_column( $search['items'], 'id' ) );
		$this->assertStringContainsString( 'status=active', $search['export_url'] );
		$this->assertStringNotContainsString( '&amp;', $search['export_url'] );
		$empty = $this->request( 'GET', '/subscriptions', [ 'status' => 'expired' ] )->get_data();
		$this->assertSame( 0, $empty['total'] );
		$this->assertNotEmpty( $empty['filters']['products'] );
		$this->assertNotEmpty( $empty['filters']['gateways'] );
	}

	public function test_review_has_no_effect_and_confirmation_is_single_use(): void {
		$id = $this->fixture();
		$review = $this->review( [ $id ] );
		$this->assertSame( 'active', $this->get_contract( $id )->get_status() );
		$this->assertSame( 1, $review['eligible_count'] );
		$this->assertSame( $id, $review['reviews'][0]['id'] );
		$this->assertNotEmpty( $review['reviews'][0]['summary'] );
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( [ $id ], $result->get_data()['changed'] );
		$this->assertSame( 'cancelled', $this->get_contract( $id )->get_status() );
		$this->assertSame( 409, $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_status() );
	}

	public function test_stale_review_and_held_contract_are_unchanged(): void {
		$id = $this->fixture();
		$review = $this->review( [ $id ] );
		Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'billing_total' => '32.00' ] );
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_data();
		$this->assertSame( [], $result['changed'] );
		$this->assertStringContainsString( 'changed since the review', $result['results'][0]['message'] );
		$this->assertSame( 'active', $this->get_contract( $id )->get_status() );
		$review = $this->review( [ $id ] );
		$lock = $this->hold_lock( $id, 'concurrent-renewal' );
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_data();
		$this->assertSame( [], $result['changed'] );
		$this->assertSame( 'active', $this->get_contract( $id )->get_status() );
		$lock->release();
	}

	public function test_review_is_user_bound_and_expired_reviews_are_refused(): void {
		$id = $this->fixture();
		$review = $this->review( [ $id ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		$this->assertSame( 409, $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_status() );
		wp_set_current_user( $this->manager );
		$key = 'wcsl_manage_' . $this->manager . '_' . $review['token'];
		$draft = get_transient( $key );
		$draft['expires'] = time() - 1;
		set_transient( $key, $draft, MINUTE_IN_SECONDS );
		$this->assertSame( 409, $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_status() );
		$this->assertSame( 'active', $this->get_contract( $id )->get_status() );
	}

	public function test_an_in_progress_confirmation_claim_blocks_a_duplicate(): void {
		$id = $this->fixture();
		$review = $this->review( [ $id ] );
		$key = 'wcsl_manage_' . $this->manager . '_' . $review['token'] . '_claim';
		add_option( $key, time(), '', false );
		try {
			$this->assertSame( 409, $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_status() );
			$this->assertSame( 'active', $this->get_contract( $id )->get_status() );
		} finally {
			delete_option( $key );
		}
		$this->assertSame( [ $id ], $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_data()['changed'] );
	}

	public function test_bulk_review_and_confirmation_keep_ineligible_subscriptions_unchanged(): void {
		$first = $this->fixture();
		$second = $this->fixture();
		$foreign = $this->seed_foreign_contract( $this->create_customer() );
		$review = $this->review( [ $first, $second, $foreign, $first ] );
		$this->assertSame( 2, $review['eligible_count'] );
		$this->assertSame( $foreign, $review['skipped'][0]['id'] );
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_data();
		$this->assertSame( [ $first, $second ], $result['changed'] );
		$this->assertSame( 'active', $this->get_contract( $foreign )->get_status() );
		$this->assertCount( 1, $this->get_history( $first, 'bulk-action' ) );
	}

	public function test_a_change_between_preview_check_and_lock_acquisition_is_refused(): void {
		$id = $this->fixture();
		$review = $this->review( [ $id ] );
		$raced = false;
		$change = null;
		$change = static function ( $query ) use ( $id, &$change, &$raced ) {
			if ( ! $raced && str_contains( $query, 'SET lock_token =' ) && str_contains( $query, 'reviewed-action' ) ) {
				$raced = true;
				remove_filter( 'query', $change );
				Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'billing_total' => '43.00' ] );
			}
			return $query;
		};
		add_filter( 'query', $change );
		try {
			$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_data();
		} finally {
			remove_filter( 'query', $change );
		}
		$this->assertTrue( $raced );
		$this->assertSame( [], $result['changed'] );
		$this->assertStringContainsString( 'changed', $result['results'][0]['message'] );
		$this->assertSame( 'active', $this->get_contract( $id )->get_status() );
		$this->assertSame( '43.00000000', $this->get_contract( $id )->get_billing_total() );
		$this->assertNull( $this->get_contract( $id )->get_lock_state() );
	}

	public function test_reviewed_renewal_charges_once_and_releases_its_lock(): void {
		$this->support_engine_charges( 'cod' );
		$id = $this->fixture();
		$review = $this->review( [ $id ], 'renew', [] );
		$this->assertNotEmpty( $review['totals'] );
		$this->assertSame( 0, $this->charge_count() );
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] );
		$this->assertSame( [ $id ], $result->get_data()['changed'] );
		$this->assertSame( 1, $this->charge_count() );
		$this->assertNull( $this->get_contract( $id )->get_lock_state() );
		$this->assertSame( 409, $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_status() );
		$this->assertSame( 1, $this->charge_count() );
	}

	private function failed_renewal(): int {
		$this->support_engine_charges( 'cod', 'failed' );
		$id = $this->create_contract(
			$this->create_customer(),
			[
				'date_paid'      => gmdate( 'Y-m-d H:i:s', time() - 33 * DAY_IN_SECONDS ),
				'payment_method' => 'cod',
				'price'          => '100',
			]
		);
		( new RenewalProcessor() )->renew_now( $id );
		$this->assertSame( 'past-due', $this->get_contract( $id )->get_status() );
		$this->assertSame( 1, $this->charge_count() );
		$this->support_engine_charges( 'cod' );
		return $id;
	}

	public function test_renew_now_reviews_the_existing_debt_after_a_future_price_edit(): void {
		$id      = $this->failed_renewal();
		$product = wc_get_product( $this->get_contract( $id )->get_items()[0]['product_id'] );
		$product->set_virtual( true );
		$product->save();
		$edit = $this->review( [ $id ], 'edit', [ 'qty' => [ 1 ], 'price' => [ 80 ] ] );
		$this->request( 'POST', '/confirm', [ 'token' => $edit['token'] ] );
		$this->assertEquals( 80, $this->get_contract( $id )->get_billing_total() );
		$order_id = Contracts::get_cycles( $id, 1 )[0]->get_order_id();
		$review   = $this->review( [ $id ], 'renew', [] );
		$this->assertStringContainsString( '$100.00', $review['reviews'][0]['summary'] );
		$this->assertEquals( 100, $review['totals']->USD );
		$sent = [];
		add_action(
			'woocommerce_subscriptions_engine_scheduled_payment_cod',
			static function ( $order ) use ( &$sent ) {
				$sent[] = [ $order->get_id(), $order->get_currency(), (float) $order->get_total() ];
			},
			5
		);
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] );
		$this->assertSame( [ $id ], $result->get_data()['changed'] );
		$this->assertSame( [ [ $order_id, 'USD', 100.0 ] ], $sent );
	}

	public function test_renew_now_refuses_a_changed_unpaid_order(): void {
		$id    = $this->failed_renewal();
		$order = wc_get_order( Contracts::get_cycles( $id, 1 )[0]->get_order_id() );
		foreach ( [ 'total', 'currency' ] as $field ) {
			$review = $this->review( [ $id ], 'renew', [] );
			if ( 'total' === $field ) {
				$order->set_total( '110' );
			} else {
				$order->set_currency( 'EUR' );
			}
			$order->save();
			$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] );
			$this->assertSame( [], $result->get_data()['changed'] );
			$this->assertSame( 1, $this->charge_count() );
			$this->assertSame( 'failed', Contracts::get_cycles( $id, 1 )[0]->get_status() );
			$this->assert_lock_released( $id );
		}
		$review = $this->review( [ $id ], 'renew', [] );
		$this->assertEquals( 110, $review['totals']->EUR );
	}

	public function test_renew_now_checks_the_new_order_after_gateway_preparation(): void {
		$this->support_engine_charges( 'cod' );
		$id     = $this->fixture();
		$review = $this->review( [ $id ], 'renew', [] );
		add_action(
			'woocommerce_subscriptions_lite_prepare_renewal_payment',
			static function ( $order ) {
				$order->set_currency( 'EUR' );
			}
		);
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] );
		$this->assertSame( [], $result->get_data()['changed'] );
		$this->assertSame( 0, $this->charge_count() );
		$this->assert_lock_released( $id );
	}

	public function test_item_price_edit_is_previewed_then_applied_without_a_notification_gate(): void {
		$id = $this->fixture();
		$product = wc_get_product( $this->get_contract( $id )->get_items()[0]['product_id'] );
		$product->set_virtual( true );
		$product->save();
		$before = $this->get_contract( $id )->get_billing_total();
		$review = $this->review( [ $id ], 'edit', [ 'qty' => [ 2 ], 'price' => [ 15 ], 'add_product' => '', 'add_qty' => 1, 'add_price' => '', 'next_date' => '' ] );
		$this->assertTrue( $review['notice_required'] );
		$this->assertSame( '30.00', $review['reviews'][0]['quote']['billing_total'] );
		$this->assertSame( $before, $this->get_contract( $id )->get_billing_total() );
		$result = $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_data();
		$this->assertSame( [ $id ], $result['changed'] );
		$this->assertSame( '30.00000000', $this->get_contract( $id )->get_billing_total() );
		$detail = $this->request( 'GET', '/subscriptions/' . $id )->get_data();
		$terms = array_values( array_filter( $detail['history'], static function ( $entry ) { return 'terms-changed' === $entry['type']; } ) );
		$this->assertStringContainsString( '$30.00', $terms[0]['text'] );
		$this->assertStringNotContainsString( '30.00000000', $terms[0]['text'] );
	}

	public function test_a_shipping_choice_requires_an_updated_review_before_confirmation(): void {
		$id = $this->fixture();
		$rates = static function () {
			return [
				'api:standard' => new \WC_Shipping_Rate( 'api:standard', 'Standard', 5, [], 'flat_rate', 1 ),
				'api:express' => new \WC_Shipping_Rate( 'api:express', 'Express', 12, [], 'flat_rate', 2 ),
			];
		};
		add_filter( 'woocommerce_package_rates', $rates );
		try {
			$review = $this->review( [ $id ], 'edit', [] );
			$this->assertTrue( $review['reviews'][0]['choose_rate'] );
			$this->assertSame( 409, $this->request( 'POST', '/confirm', [ 'token' => $review['token'] ] )->get_status() );
			$this->assertSame( '19.99000000', $this->get_contract( $id )->get_billing_total() );
			$updated = $this->review( [ $id ], 'edit', [ 'rates' => [ $id => 'api:express' ] ] );
			$this->assertFalse( $updated['reviews'][0]['choose_rate'] );
			$this->assertSame( '31.99', $updated['reviews'][0]['quote']['billing_total'] );
			$this->assertSame( [ $id ], $this->request( 'POST', '/confirm', [ 'token' => $updated['token'] ] )->get_data()['changed'] );
			$this->assertSame( '31.99000000', $this->get_contract( $id )->get_billing_total() );
		} finally {
			remove_filter( 'woocommerce_package_rates', $rates );
		}
	}

	public function test_notes_preserve_visibility_and_only_the_author_can_change_them(): void {
		$id = $this->fixture();
		$response = $this->request( 'POST', '/subscriptions/' . $id . '/notes', [ 'text' => "  Call back\r\nFriday  ", 'visibility' => 'public' ] );
		$this->assertSame( 200, $response->get_status() );
		$entry = $this->get_history( $id, 'note' )[0];
		$this->assertSame( "Call back\nFriday", $entry->get_payload()['text'] );
		$this->assertSame( 'public', $entry->get_payload()['visibility'] );
		$path = '/subscriptions/' . $id . '/notes/' . $entry->get_id();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		$this->assertSame( 403, $this->request( 'POST', $path, [ 'text' => 'Changed by a colleague' ] )->get_status() );
		$this->assertSame( 403, $this->request( 'DELETE', $path )->get_status() );
		wp_set_current_user( $this->manager );
		$this->assertSame( 200, $this->request( 'POST', $path, [ 'text' => 'Called today' ] )->get_status() );
		$this->assertSame( 'public', $this->get_history( $id, 'note' )[0]->get_payload()['visibility'] );
		$this->assertSame( 200, $this->request( 'DELETE', $path )->get_status() );
		$this->assertCount( 0, $this->get_history( $id, 'note' ) );
	}

	public function test_invalid_notes_and_unreviewed_changes_are_rejected(): void {
		$id = $this->fixture();
		$this->assertSame( 400, $this->request( 'POST', '/subscriptions/' . $id . '/notes', [ 'text' => str_repeat( 'x', 2001 ) ] )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', '/review', [ 'ids' => [$id], 'action' => 'resume', 'input' => [] ] )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', '/confirm', [ 'token' => 'fake' ] )->get_status() );
		$this->assertSame( 400, $this->request( 'POST', '/review', [ 'ids' => [$id], 'action' => 'edit', 'input' => [ 'qty' => [ ['bad'] ] ] ] )->get_status() );
	}
}
