<?php
/**
 * Integration tests for cart items whose plan changed: they are updated on page load and on
 * another add, and an order on outdated terms is refused.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Cart\OutdatedPlanTerms;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\OutdatedPlanTerms
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlanTerms
 */
final class OutdatedPlanTermsTest extends LiteIntegrationTestCase {

	private const CHANGED = 'The subscription terms for "Coffee Box" have changed.';

	/**
	 * Plan of the product in the cart: monthly with 10% off, so $18.00. `change_plan()` makes it
	 * yearly without a discount, so $20.00.
	 *
	 * @var int
	 */
	private $plan_id;

	/**
	 * The product in the cart.
	 *
	 * @var int
	 */
	private $product_id;

	/**
	 * Key of the only cart item.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Put a product on a plan in the cart of a customer who can check out.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( did_action( 'wp_loaded' ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );

		[ $this->product_id, $this->plan_id ] = $this->make_product_on_plan();
		$this->make_virtual( $this->product_id );
		$this->key = $this->add_product();
		wc_clear_notices();
	}

	/**
	 * Empty the cart and forget the session, the posted plan and the page between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		wc_clear_notices();
		WC()->session->forget_session();
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
		remove_all_filters( 'woocommerce_is_checkout' );
		parent::tear_down();
	}

	public function test_a_page_load_moves_the_line_to_the_current_terms_and_warns_once(): void {
		$this->change_plan( $this->plan_id, 'edited' );

		$this->load_checkout_page();

		$this->assert_line( 'year', 20.0 );
		$this->assertSame( 20.0, (float) WC()->cart->get_total( 'edit' ), 'The totals are recalculated.' );
		$this->assertSame( 1, wc_notice_count( 'notice' ) );
		$this->assertStringContainsString( self::CHANGED, wc_get_notices( 'notice' )[0]['notice'] );
		$this->assertSame( 0, wc_notice_count( 'error' ), 'Checkout is not blocked.' );

		$this->load_checkout_page();

		$this->assertSame( 1, wc_notice_count( 'notice' ), 'The same change is not announced again.' );
	}

	public function test_a_renamed_plan_is_not_a_change_of_terms(): void {
		$this->update_plan_unvalidated( $this->plan_id, [ 'name' => 'Another name' ] );

		$this->load_checkout_page();

		$this->assertSame( 0, wc_notice_count( 'notice' ) );
	}

	public function test_a_page_load_leaves_a_line_on_a_deleted_plan(): void {
		$this->change_plan( $this->plan_id, 'deleted' );

		$this->load_checkout_page();

		$this->assert_line( 'month', 18.0 );
		$this->assertSame( 0, wc_notice_count( 'notice' ) );
	}

	/**
	 * @testWith ["classic"]
	 *           ["store_api"]
	 *
	 * @param string $how How the product is added again.
	 */
	public function test_adding_the_product_again_raises_the_quantity_and_moves_the_line_to_the_current_terms( string $how ): void {
		$this->change_plan( $this->plan_id, 'edited' );

		if ( 'classic' === $how ) {
			$this->add_product();
		} else {
			$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $this->plan_id;
			$response                                    = $this->dispatch_store_api( 'POST', '/cart/add-item', [ 'id' => $this->product_id ] );
			$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		}

		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertSame( 2, (int) WC()->cart->get_cart_item( $this->key )['quantity'] );
		$this->assert_line( 'year', 20.0 );
		$this->assertStringContainsString( self::CHANGED, wc_get_notices( 'notice' )[0]['notice'] ?? '' );
	}

	// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress names the hook after the block.
	public function test_a_waiting_notice_is_printed_above_the_block_and_only_once(): void {
		$this->change_plan( $this->plan_id, 'edited' );
		$this->assertSame( '<div></div>', apply_filters( 'render_block_woocommerce/cart', '<div></div>' ), 'Nothing to print yet.' );
		$this->add_product();

		$html = apply_filters( 'render_block_woocommerce/cart', '<div></div>' );

		$this->assertStringContainsString( self::CHANGED, html_entity_decode( $html ) );
		$this->assertStringEndsWith( '<div></div>', $html );
		$this->assertSame( '<div></div>', apply_filters( 'render_block_woocommerce/checkout', '<div></div>' ) );
	}
	// phpcs:enable

	/**
	 * How the plan changed since the page was shown, and whether the page sent the terms it showed.
	 *
	 * @return array<string, array{0: bool, 1: bool}> Whether another tab updated the cart, whether the page sends hashes.
	 */
	public function provide_outdated_checkouts(): array {
		return [
			'the page sends its terms'             => [ false, true ],
			'the page sends nothing'               => [ false, false ],
			'another tab already updated the cart' => [ true, true ],
		];
	}

	/**
	 * @dataProvider provide_outdated_checkouts
	 *
	 * @param bool $other_tab    Whether another tab updated the cart.
	 * @param bool $sends_hashes Whether the page sends the terms it showed.
	 */
	public function test_classic_checkout_on_outdated_terms_is_refused_once( bool $other_tab, bool $sends_hashes ): void {
		$fields = $sends_hashes ? [ OutdatedPlanTerms::HASHES_FIELD => $this->get_hashes() ] : [];
		$this->change_plan( $this->plan_id, 'edited' );
		if ( $other_tab ) {
			$this->load_checkout_page();
			wc_clear_notices();
		}

		$refused = $this->submit_classic_checkout( $fields );

		$this->assertSame( 'failure', $refused['result'] ?? null, (string) wp_json_encode( $refused ) );
		$this->assertStringContainsString( self::CHANGED, html_entity_decode( (string) $refused['messages'] ) );
		$this->assertTrue( $refused['refresh'], 'The page reloads its order review.' );
		$this->assertSame( [], wc_get_orders( [ 'customer_id' => get_current_user_id() ] ), 'No order exists.' );
		$this->assert_line( 'year', 20.0 );
		wc_clear_notices();

		$accepted = $this->submit_classic_checkout( $sends_hashes ? [ OutdatedPlanTerms::HASHES_FIELD => $this->get_hashes() ] : [] );

		$this->assertSame( 'success', $accepted['result'] ?? null, (string) wp_json_encode( $accepted ) );
		$this->assert_order_terms( $this->get_only_order(), 'year', 20.0 );
	}

	/**
	 * @dataProvider provide_outdated_checkouts
	 *
	 * @param bool $other_tab    Whether another tab updated the cart.
	 * @param bool $sends_hashes Whether the page sends the terms it showed.
	 */
	public function test_block_checkout_on_outdated_terms_is_refused_once( bool $other_tab, bool $sends_hashes ): void {
		$body = $sends_hashes ? $this->get_hashes_body() : [];
		$this->change_plan( $this->plan_id, 'edited' );
		if ( $other_tab ) {
			$this->load_checkout_page();
			wc_clear_notices();
		}

		$refused = $this->place_store_api_order( 'cod', $body );
		$data    = json_decode( (string) wp_json_encode( $refused->get_data() ), true );

		$this->assertSame( 409, $refused->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'woocommerce_subscriptions_lite_plan_terms_changed', $data['code'] );
		$this->assertStringContainsString( self::CHANGED, $data['message'] );
		$this->assertSame( '/ year', $data['data']['cart']['items'][0]['extensions'][ Package::EXTENSION_SLUG ]['price_cadence'], 'The response carries the updated cart.' );
		$this->assertSame( [], wc_get_orders( [ 'customer_id' => get_current_user_id() ] ), 'No order exists.' );

		$accepted = $this->place_store_api_order( 'cod', $sends_hashes ? $this->get_hashes_body() : [] );

		$this->assertSame( 200, $accepted->get_status(), (string) wp_json_encode( $accepted->get_data() ) );
		$this->assert_order_terms( $this->get_only_order(), 'year', 20.0 );
	}

	public function test_a_refusal_names_every_product_that_changed(): void {
		[ $other_product_id, $other_plan_id ]        = $this->make_product_on_plan();
		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $other_plan_id;
		$other_product                               = wc_get_product( $other_product_id );
		$other_product->set_name( 'Tea "Box"' );
		$other_product->save();
		WC()->cart->add_to_cart( $other_product_id );
		$this->change_plan( $this->plan_id, 'edited' );
		$this->change_plan( $other_plan_id, 'edited' );

		$body = (string) wp_json_encode( $this->place_store_api_order( 'cod' )->get_data(), JSON_UNESCAPED_SLASHES );

		$this->assertStringContainsString( 'terms for \"Coffee Box\" have changed', $body );
		$this->assertStringContainsString( 'terms for \"Tea \"Box\"\" have changed', $body );
	}

	public function test_a_plan_change_after_the_check_does_not_reach_the_order(): void {
		add_action(
			'woocommerce_checkout_create_order',
			function (): void {
				$this->change_plan( $this->plan_id, 'edited' );
			}
		);
		add_action(
			'woocommerce_after_checkout_validation',
			function (): void {
				$this->change_plan( $this->plan_id, 'edited' );
			},
			20
		);

		$response = $this->submit_classic_checkout( [ OutdatedPlanTerms::HASHES_FIELD => $this->get_hashes() ] );

		$this->assertSame( 'success', $response['result'] ?? null, (string) wp_json_encode( $response ) );
		$this->assert_order_terms( $this->get_only_order(), 'month', 18.0 );
	}

	/**
	 * WooCommerce keeps the lines of the first order while the cart data is the same, so a change
	 * of the terms alone must change the cart data.
	 *
	 * @testWith ["pending"]
	 *           ["failed"]
	 *
	 * @param string $status Status the first attempt left the order in.
	 */
	public function test_a_block_retry_is_placed_on_the_current_terms( string $status ): void {
		$this->set_price_neutral_plan( 'month' );
		$this->load_checkout_page();
		$cart_contents = WC()->cart->get_cart_contents();
		$response      = $this->place_store_api_order( 'cod', $this->get_hashes_body() );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$first = $this->get_only_order();
		$first->set_status( $status );
		$first->save();
		// A payment that fails leaves the cart and the order in the session.
		WC()->cart->set_cart_contents( $cart_contents );
		WC()->cart->calculate_totals();
		WC()->session->set( 'store_api_draft_order', $first->get_id() );
		$this->set_price_neutral_plan( 'year' );

		$this->assertSame( 409, $this->place_store_api_order( 'cod' )->get_status(), 'A retry gets the same check.' );
		$retry = $this->place_store_api_order( 'cod', $this->get_hashes_body() );

		$this->assertSame( 200, $retry->get_status(), (string) wp_json_encode( $retry->get_data() ) );
		$this->assert_order_terms( wc_get_order( $retry->get_data()['order_id'] ), 'year', 20.0 );
	}

	public function test_the_classic_checkout_prints_the_terms_it_shows(): void {
		ob_start();
		do_action( 'woocommerce_review_order_before_submit' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( sprintf( 'name="%s[%s]" value="%s"', OutdatedPlanTerms::HASHES_FIELD, $this->key, $this->get_hashes()[ $this->key ] ), $html );
	}

	public function test_an_order_is_refused_when_the_plan_cannot_be_read_and_the_line_keeps_its_price(): void {
		$this->fail_every_query( self::plan_read() );

		$response = $this->place_store_api_order( 'cod', $this->get_hashes_body() );
		$body     = (string) wp_json_encode( $response->get_data() );

		$this->assertSame( 409, $response->get_status(), $body );
		$this->assertStringContainsString( 'woocommerce_subscriptions_lite_plan_read_failed', $body );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', $body );
		$this->assert_line( 'month', 18.0 );
	}

	/**
	 * Add the product on its plan, as the product form does.
	 */
	private function add_product(): string {
		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $this->plan_id;

		return (string) WC()->cart->add_to_cart( $this->product_id );
	}

	/**
	 * Run what Lite does when the checkout page is opened, without the redirects and output of
	 * the page itself.
	 */
	private function load_checkout_page(): void {
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		( new OutdatedPlanTerms() )->update_cart_on_page_load();
	}

	/**
	 * Bill the plan on another period at the product's own price, so only the terms change.
	 *
	 * @param string $period Billing period.
	 */
	private function set_price_neutral_plan( string $period ): void {
		$this->update_plan_unvalidated(
			$this->plan_id,
			[
				'billing_policy' => [
					'period'   => $period,
					'interval' => 1,
				],
				'pricing_policy' => null,
			]
		);
	}

	/**
	 * The hashes a page showing the current cart sends.
	 *
	 * @return array<string, string>
	 */
	private function get_hashes(): array {
		return [ $this->key => PlanSnapshot::from_cart_item( WC()->cart->get_cart_item( $this->key ) )->get_terms_hash() ];
	}

	/**
	 * The hashes as block checkout sends them.
	 *
	 * @return array<string, mixed>
	 */
	private function get_hashes_body(): array {
		return [ 'extensions' => [ Package::EXTENSION_SLUG => [ 'plan_terms_hashes' => $this->get_hashes() ] ] ];
	}

	/**
	 * The customer's only order.
	 */
	private function get_only_order(): WC_Order {
		$orders = wc_get_orders( [ 'customer_id' => get_current_user_id() ] );
		$this->assertCount( 1, $orders );

		return $orders[0];
	}

	/**
	 * Assert the terms and price of the cart item.
	 *
	 * @param string $period Billing period.
	 * @param float  $price  Unit price.
	 */
	private function assert_line( string $period, float $price ): void {
		$cart_item = WC()->cart->get_cart_item( $this->key );

		$this->assertSame( $period, PlanSnapshot::from_cart_item( $cart_item )->get_billing_terms()->get_period() );
		$this->assertSame( $price, (float) $cart_item['data']->get_price() );
	}

	/**
	 * Assert the terms saved on the order's line, and its total.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $period Billing period.
	 * @param float    $total  Order total.
	 */
	private function assert_order_terms( WC_Order $order, string $period, float $total ): void {
		$items = $order->get_items();
		$this->assertCount( 1, $items );

		$this->assertSame( $period, PlanSnapshot::from_order_item( reset( $items ) )->get_billing_terms()->get_period() );
		$this->assertSame( $total, (float) $order->get_total() );
	}
}
