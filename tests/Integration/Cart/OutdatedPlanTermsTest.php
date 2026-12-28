<?php
/**
 * Integration tests for cart items whose plan changed: they are updated on page load and on
 * another add.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\OutdatedPlanTerms;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\OutdatedPlanTerms
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan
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
	 * Request URI before the test.
	 *
	 * @var string|null
	 */
	private $request_uri;

	/**
	 * Put a product on a plan in the cart.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored as it was.
		if ( did_action( 'wp_loaded' ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		$this->assertSame( 20, $this->get_hook_priority( 'template_redirect', OutdatedPlanTerms::class ), 'Registered by the plugin itself.' );
		$this->assertSame( 10, $this->get_hook_priority( 'wp_footer', OutdatedPlanTerms::class ) );
		// WordPress redirects and starts output buffers on this hook, so only Lite's handler runs.
		remove_all_actions( 'template_redirect' );
		OutdatedPlanTerms::register();

		[ $this->product_id, $this->plan_id ] = $this->make_product_on_plan();
		$this->key                            = $this->add_product();
		wc_clear_notices();
	}

	/**
	 * Empty the cart and forget the session and the request between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		wc_clear_notices();
		WC()->session->forget_session();
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		$_SERVER['REQUEST_URI'] = $this->request_uri;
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

	public function test_a_notice_the_page_did_not_print_is_dropped(): void {
		$this->change_plan( $this->plan_id, 'edited' );
		$this->load_checkout_page();
		wc_add_notice( 'Another notice', 'notice' );

		( new OutdatedPlanTerms() )->remove_unprinted_notices();

		$this->assertSame( [ 'Another notice' ], array_column( wc_get_notices( 'notice' ), 'notice' ) );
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

	public function test_a_page_load_saves_the_terms_of_a_line_without_them(): void {
		unset( WC()->cart->cart_contents[ $this->key ][ PlanSnapshot::CART_ITEM_DATA_KEY ] );

		$this->load_checkout_page();

		$this->assert_line( 'month', 18.0 );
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
			$_SERVER['REQUEST_URI']                     = '/' . rest_get_url_prefix() . '/wc/store/v1/cart/add-item';
			$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $this->plan_id;
			$response                                   = $this->dispatch_store_api( 'POST', '/cart/add-item', [ 'id' => $this->product_id ] );
			$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		}

		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertSame( 2, (int) WC()->cart->get_cart_item( $this->key )['quantity'] );
		$this->assert_line( 'year', 20.0 );
		$this->assertSame( 'classic' === $how ? 1 : 0, wc_notice_count( 'notice' ), 'The cart block cannot show a notice after a Store API request.' );
	}

	/**
	 * Add the product on its plan, as the product form does.
	 */
	private function add_product(): string {
		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $this->plan_id;

		return (string) WC()->cart->add_to_cart( $this->product_id );
	}

	/**
	 * Run what Lite does before the checkout page is rendered.
	 */
	private function load_checkout_page(): void {
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		do_action( 'template_redirect' );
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
}
