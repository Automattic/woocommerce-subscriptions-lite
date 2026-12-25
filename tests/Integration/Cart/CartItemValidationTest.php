<?php
/**
 * Integration tests for the cart check: a cart item without a valid plan cannot be checked out.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemValidation
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts
 */
final class CartItemValidationTest extends LiteIntegrationTestCase {

	/**
	 * Initialize the cart, session, and customer for out-of-frontend use, and
	 * start each test from an empty cart with no lingering notices.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( did_action( 'wp_loaded' ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	/**
	 * Empty the cart, forget the session and clear POST/notice state between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		wc_clear_notices();
		// A checkout saves the session, which the test's rollback undoes: start the next test afresh.
		WC()->session->forget_session();
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		parent::tear_down();
	}

	/**
	 * Add a product to the cart with the selected plan in `$_POST`, as the PDP
	 * form submit carries it. This is a trusted programmatic add: it exercises
	 * capture + pricing but not the `woocommerce_add_to_cart_validation` filter
	 * (which only the customer-facing entry points run).
	 *
	 * @param int      $product_id Product to add.
	 * @param int|null $plan_id    Plan id to post, or null for a one-time add.
	 * @return string Cart item key.
	 */
	private function add_to_cart( int $product_id, ?int $plan_id ): string {
		if ( null === $plan_id ) {
			unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		} else {
			$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		}

		return (string) WC()->cart->add_to_cart( $product_id );
	}

	/**
	 * Every error notice, as one string.
	 */
	private static function error_notices(): string {
		return implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
	}

	/**
	 * A cart line that cannot be checked out, by how it came about.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string, 3: string}> Case, whether the product
	 *         also sells one-time when the line is added, expected error code, expected message fragment.
	 */
	public function provide_lines_without_a_valid_plan(): array {
		$required = [ 'woocommerce_subscriptions_lite_plan_required', 'can only be purchased on a subscription plan. Please update your cart' ];
		$gone     = [ 'woocommerce_subscriptions_lite_plan_unavailable', 'is no longer available. Please update your cart' ];

		return [
			'added directly without a plan'        => [ 'direct', false, ...$required ],
			'added before one-time was off'        => [ 'one_time_off', true, ...$required ],
			'plan deleted, subscription-only'      => [ 'deleted', false, ...$gone ],
			'plan deleted, product sold both ways' => [ 'deleted', true, ...$gone ],
		];
	}

	/**
	 * @dataProvider provide_lines_without_a_valid_plan
	 *
	 * @param string $how            How the line came about.
	 * @param bool   $allow_one_time Whether the product also sells one-time when the line is added.
	 * @param string $code           Expected Store API error code.
	 * @param string $message        Expected message fragment.
	 */
	public function test_checkout_is_refused_for_a_line_without_a_valid_plan( string $how, bool $allow_one_time, string $code, string $message ): void {
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );
		[ $product_id, $plan_id ] = $this->make_product_on_plan( $allow_one_time, 'direct' === $how ? 2 : 1 );
		$this->make_virtual( $product_id );
		$this->add_to_cart( $product_id, 'deleted' === $how ? $plan_id : null );
		$this->assertCount( 1, WC()->cart->get_cart(), 'A direct add is not refused.' );
		if ( 'one_time_off' === $how ) {
			( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], false ) );
		}
		if ( 'deleted' === $how ) {
			$this->delete_plan( $plan_id );
		}
		wc_clear_notices();

		$classic = $this->submit_classic_checkout();
		$this->assertSame( 'failure', $classic['result'] ?? null, (string) wp_json_encode( $classic ) );
		$this->assertStringContainsString( $message, (string) ( $classic['messages'] ?? '' ) );
		wc_clear_notices();

		$response = $this->place_store_api_order( 'cod' );
		$body     = (string) wp_json_encode( $response->get_data() );
		$this->assertSame( 409, $response->get_status(), $body );
		$this->assertStringContainsString( $code, $body );
		$this->assertStringContainsString( $message, $body );
		$this->assertStringNotContainsString( '&quot;', $body, 'Block checkout shows the message as text.' );
	}

	public function test_the_cart_check_refuses_a_line_whose_plan_cannot_be_read(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$key                      = $this->add_to_cart( $product_id, $plan_id );
		$cart_item                = WC()->cart->get_cart_item( $key );
		wc_clear_notices();
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );
		do_action( 'woocommerce_check_cart_items' );
		try {
			do_action( 'woocommerce_store_api_validate_cart_item', $cart_item['data'], $cart_item );
			$this->fail( 'The line must be refused.' );
		} catch ( RouteException $e ) {
			$this->assertSame( 'woocommerce_subscriptions_lite_plan_read_failed', $e->getErrorCode() );
			$this->assertSame( 409, $e->getCode() );
		}

		$this->assertStringContainsString( 'Your subscription could not be processed right now.', self::error_notices() );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', self::error_notices() );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	public function test_the_cart_check_passes_lines_that_need_no_plan_or_have_one(): void {
		[ $subscription_only, $plan_id ] = $this->make_product_on_plan( false );
		[ $sold_both_ways ]              = $this->make_product_on_plan();
		$this->add_to_cart( $subscription_only, $plan_id );
		$this->add_to_cart( $sold_both_ways, null );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), null );
		wc_clear_notices();

		do_action( 'woocommerce_check_cart_items' );

		$this->assertCount( 3, WC()->cart->get_cart() );
		$this->assertSame( '', self::error_notices() );
	}

	/**
	 * The data each container plugin needs on a child line, with the key that names the container.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>}>
	 */
	public function provide_container_children(): array {
		return [
			'Product Bundles'    => [
				'bundled_by',
				[
					'bundled_item_id' => 1,
					'stamp'           => [ 1 => [] ],
				],
			],
			'Composite Products' => [
				'composite_parent',
				[
					'composite_item' => '1',
					'composite_data' => [ 1 => [] ],
				],
			],
			'Mix and Match'      => [ 'mnm_container', [] ],
		];
	}

	/**
	 * @dataProvider provide_container_children
	 *
	 * @param string               $parent_key Key that names the container.
	 * @param array<string, mixed> $child_data Other data of a child line.
	 */
	public function test_a_child_needs_no_plan_while_its_container_is_in_the_cart( string $parent_key, array $child_data ): void {
		require_once dirname( __DIR__ ) . '/Compatibility/container-plugin-functions.php';
		$this->enable_only_gateways( [ 'cod' ] );
		wp_set_current_user( $this->create_customer() );
		[ $product_id ] = $this->make_product_on_plan( false );
		$container_id   = $this->make_priced_product( '20.00' )->get_id();
		$this->make_virtual( $product_id );
		$this->make_virtual( $container_id );
		$container_key = (string) WC()->cart->add_to_cart( $container_id );
		$child_key     = (string) WC()->cart->add_to_cart( $product_id, 1, 0, [], [ $parent_key => $container_key ] + $child_data );
		$child         = WC()->cart->get_cart_item( $child_key );
		wc_clear_notices();
		$this->assertArrayNotHasKey( CartItemPlan::SELLING_PLAN_ID_KEY, $child, 'A child gets no default plan.' );

		do_action( 'woocommerce_check_cart_items' );
		$this->assertSame( '', self::error_notices() );
		$response = $this->place_store_api_order( 'cod' );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		// The same line without its container.
		WC()->cart->cart_contents = [ $child_key => $child ];
		do_action( 'woocommerce_check_cart_items' );
		$this->assertStringContainsString( 'can only be purchased on a subscription plan', self::error_notices() );
		wc_clear_notices();
		$response = $this->place_store_api_order( 'cod' );
		$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_the_store_api_check_ignores_a_cart_item_that_is_not_an_array(): void {
		do_action( 'woocommerce_store_api_validate_cart_item', null, 'not-a-cart-item' );

		$this->assertSame( '', self::error_notices() );
	}

	public function test_a_line_without_terms_is_refused(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$key                      = $this->add_to_cart( $product_id, $plan_id );
		unset( WC()->cart->cart_contents[ $key ][ PlanSnapshot::CART_ITEM_DATA_KEY ] );
		wc_clear_notices();

		do_action( 'woocommerce_check_cart_items' );

		$this->assertStringContainsString( 'could not be processed', self::error_notices() );
	}

	public function test_classic_checkout_is_refused_while_a_plan_cannot_be_read_and_goes_through_once_it_can(): void {
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$this->make_virtual( $product_id );
		$this->add_to_cart( $product_id, $plan_id );
		wc_clear_notices();
		$created = [];
		add_action(
			'woocommerce_checkout_order_created',
			static function ( $order ) use ( &$created ): void {
				$created[] = $order->get_id();
			}
		);

		$this->fail_next_query( self::plan_read() );
		$refused = $this->submit_classic_checkout();

		$this->assertSame( 'failure', $refused['result'] ?? null, (string) wp_json_encode( $refused ) );
		$this->assertStringContainsString( 'Your subscription could not be processed right now.', (string) ( $refused['messages'] ?? '' ) );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', (string) ( $refused['messages'] ?? '' ) );
		$this->assertSame( [], $created, 'No order is created, so nothing is charged.' );

		wc_clear_notices();
		$accepted = $this->submit_classic_checkout();

		$this->assertSame( 'success', $accepted['result'] ?? null, (string) wp_json_encode( $accepted ) );
		$this->assertCount( 1, $created );
		$order = wc_get_order( $created[0] );
		$this->assertSame( 18.0, (float) $order->get_total(), 'The order carries the plan price.' );
	}

	public function test_store_api_checkout_is_refused_while_a_plan_cannot_be_read(): void {
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$this->add_to_cart( $product_id, $plan_id );

		$this->fail_next_query( self::plan_read() );
		$response = $this->place_store_api_order( 'cod' );

		$this->assertSame( 409, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( 'woocommerce_subscriptions_lite_plan_read_failed', (string) wp_json_encode( $response->get_data() ), 'Refused by the cart item validation.' );
		$this->assertStringContainsString( 'Your subscription could not be processed right now.', (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_a_failed_plan_read_is_logged_once_per_cart_item_per_request(): void {
		[ $product_id, $plan_id ]  = $this->make_product_on_plan();
		[ $other_id, $other_plan ] = $this->make_product_on_plan();
		$key                       = $this->add_to_cart( $product_id, $plan_id );
		$other_key                 = $this->add_to_cart( $other_id, $other_plan );
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );
		do_action( 'woocommerce_check_cart_items' );
		do_action( 'woocommerce_check_cart_items' );

		$this->assertSame( 1, $this->count_logged( $key ) );
		$this->assertSame( 1, $this->count_logged( $other_key ) );
	}

	public function test_with_every_plan_read_failing_the_store_api_cart_responds_without_the_database_error(): void {
		wp_set_current_user( $this->create_customer() );
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$this->add_to_cart( $product_id, $plan_id );

		$this->fail_every_query( self::plan_read() );
		$response = $this->dispatch_store_api( 'GET', '/cart' );
		$body     = (string) wp_json_encode( $response->get_data() );

		$this->assertSame( 200, $response->get_status(), $body );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $body );
		$data = json_decode( $body, true );
		$this->assertCount( 1, $data['items'] );
		$this->assertSame( 'Monthly', $data['items'][0]['item_data'][0]['value'], 'The line keeps its wording.' );
	}

	public function test_with_every_plan_read_failing_the_classic_cart_and_checkout_render_and_every_checkout_is_refused(): void {
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$this->make_virtual( $product_id );
		$this->add_to_cart( $product_id, $plan_id );
		wc_clear_notices();
		$created = [];
		add_action(
			'woocommerce_checkout_order_created',
			static function ( $order ) use ( &$created ): void {
				$created[] = $order->get_id();
			}
		);

		$this->fail_every_query( self::plan_read() );

		$cart_page = do_shortcode( '[woocommerce_cart]' );
		$this->assertStringContainsString( 'Coffee Box', $cart_page, 'The cart page renders its line.' );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $cart_page );
		wc_clear_notices();

		$checkout_page = do_shortcode( '[woocommerce_checkout]' );
		$this->assertStringContainsString( 'Coffee Box', $checkout_page, 'The checkout page renders its line.' );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $checkout_page );
		wc_clear_notices();

		$classic = $this->submit_classic_checkout();
		$this->assertSame( 'failure', $classic['result'] ?? null, (string) wp_json_encode( $classic ) );
		$this->assertStringContainsString( 'Your subscription could not be processed right now.', (string) ( $classic['messages'] ?? '' ) );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', (string) ( $classic['messages'] ?? '' ) );

		$block = $this->place_store_api_order( 'cod' );
		$this->assertSame( 409, $block->get_status(), (string) wp_json_encode( $block->get_data() ) );
		$this->assertStringContainsString( 'woocommerce_subscriptions_lite_plan_read_failed', (string) wp_json_encode( $block->get_data() ) );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', (string) wp_json_encode( $block->get_data() ) );
		$this->assertSame( [], $created, 'No order is created, so nothing is charged.' );
	}

	/**
	 * How many captured log messages mention `$needle`.
	 *
	 * @param string $needle Text to look for.
	 */
	private function count_logged( string $needle ): int {
		return count(
			array_filter(
				$this->logged_messages,
				static function ( string $message ) use ( $needle ): bool {
					return false !== strpos( $message, $needle );
				}
			)
		);
	}
}
