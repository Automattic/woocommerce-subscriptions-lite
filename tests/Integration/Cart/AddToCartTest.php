<?php
/**
 * Integration tests for putting a product in the cart on a plan, through the real add-to-cart paths.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\AddToCart;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Form_Handler;
use WC_Order_Item_Product;
use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_REST_Response;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\AddToCart
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts
 */
final class AddToCartTest extends LiteIntegrationTestCase {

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
	 * Empty the cart and clear POST/notice state between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		wc_clear_notices();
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

	public function test_add_to_cart_with_a_valid_plan_captures_the_plan_id(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_id    = (int) $this->make_plan()->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$key  = $this->add_to_cart( $product_id, $plan_id );
		$item = WC()->cart->get_cart_item( $key );

		$this->assertSame( $plan_id, $item[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
	}

	public function test_the_same_product_on_two_plans_is_two_cart_rows(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_a     = (int) $this->make_plan( 'month' )->get_id();
		$plan_b     = (int) $this->make_plan( 'week' )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$this->add_to_cart( $product_id, $plan_a );
		$this->add_to_cart( $product_id, $plan_b );

		$this->assertCount( 2, WC()->cart->get_cart() );
	}

	public function test_a_one_time_add_carries_no_plan(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$this->make_plan();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$key  = $this->add_to_cart( $product_id, null );
		$item = WC()->cart->get_cart_item( $key );

		$this->assertArrayNotHasKey( CartItemPlan::SELLING_PLAN_ID_KEY, $item );
	}

	public function test_validation_rejects_a_plan_that_does_not_apply(): void {
		// The customer-facing add-to-cart paths (form handler, AJAX, Store API,
		// order again) run this filter; `WC_Cart::add_to_cart()` itself does
		// not, so validation is exercised through the filter as those paths do.
		$product_id  = $this->make_priced_product( '20.00' )->get_id();
		$attached_id = (int) $this->make_plan( 'month' )->get_id();
		$other_id    = (int) $this->make_plan( 'week' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id ] )
		);

		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $other_id;
		$passed                                     = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );

		$this->assertFalse( $passed, 'A non-applicable plan fails add-to-cart validation.' );
		$this->assertNotEmpty( wc_get_notices( 'error' ) );
	}

	public function test_validation_allows_an_applicable_plan(): void {
		$product_id  = $this->make_priced_product( '20.00' )->get_id();
		$attached_id = (int) $this->make_plan( 'month' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id ] )
		);

		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $attached_id;
		$passed                                     = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );

		$this->assertTrue( $passed );
		$this->assertEmpty( wc_get_notices( 'error' ) );
	}

	public function test_defensive_capture_drops_a_non_applicable_plan(): void {
		// A trusted programmatic add bypasses the validation filter, so
		// add_cart_item_data re-checks applicability: the item is added, but the
		// non-applicable plan id is not attached (defense-in-depth).
		$product_id  = $this->make_priced_product( '20.00' )->get_id();
		$attached_id = (int) $this->make_plan( 'month' )->get_id();
		$other_id    = (int) $this->make_plan( 'week' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id ] )
		);

		$key  = $this->add_to_cart( $product_id, $other_id );
		$item = WC()->cart->get_cart_item( $key );

		$this->assertNotSame( '', $key );
		$this->assertArrayNotHasKey( CartItemPlan::SELLING_PLAN_ID_KEY, $item, 'The non-applicable plan is not attached.' );
	}

	public function test_validation_rejects_a_store_api_injected_plan(): void {
		// An extension can fill cart_item_data for the Store API or an order-again
		// item (NOT $_POST); validation must read the plan there too.
		$product_id  = $this->make_priced_product( '20.00' )->get_id();
		$attached_id = (int) $this->make_plan( 'month' )->get_id();
		$other_id    = (int) $this->make_plan( 'week' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id ] )
		);
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );

		$passed = apply_filters(
			'woocommerce_add_to_cart_validation',
			true,
			$product_id,
			1,
			0,
			[],
			[ CartItemPlan::SELLING_PLAN_ID_KEY => $other_id ]
		);

		$this->assertFalse( $passed, 'A plan injected via cart_item_data fails validation.' );
	}

	public function test_capture_strips_a_store_api_injected_non_applicable_plan(): void {
		// Even if validation is bypassed, add_cart_item_data must not trust a
		// client-supplied key: it strips it and only re-adds a validated plan.
		$product_id  = $this->make_priced_product( '20.00' )->get_id();
		$attached_id = (int) $this->make_plan( 'month' )->get_id();
		$other_id    = (int) $this->make_plan( 'week' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id ] )
		);
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );

		$result = ( new AddToCart() )->add_cart_item_data(
			[
				CartItemPlan::SELLING_PLAN_ID_KEY => $other_id,
				PlanSnapshot::CART_ITEM_DATA_KEY  => [ 'any' => 'terms' ],
			],
			$product_id
		);

		$this->assertArrayNotHasKey( CartItemPlan::SELLING_PLAN_ID_KEY, $result, 'The injected non-applicable plan is stripped.' );
		$this->assertArrayNotHasKey( PlanSnapshot::CART_ITEM_DATA_KEY, $result, 'Saved terms come only from the plan.' );
	}

	public function test_capture_keeps_a_valid_store_api_plan(): void {
		$product_id  = $this->make_priced_product( '20.00' )->get_id();
		$attached_id = (int) $this->make_plan( 'month' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id ] )
		);
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );

		$result = ( new AddToCart() )->add_cart_item_data(
			[ CartItemPlan::SELLING_PLAN_ID_KEY => $attached_id ],
			$product_id
		);

		$this->assertSame( $attached_id, $result[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
	}

	public function test_an_array_shaped_plan_id_is_treated_as_one_time_not_fatal(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$this->make_plan();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Simulating a tampered add-to-cart POST.
		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = [ '99' ];
		$key                                        = (string) WC()->cart->add_to_cart( $product_id );
		$item                                       = WC()->cart->get_cart_item( $key );

		$this->assertNotSame( '', $key, 'The add still succeeds as a one-time purchase.' );
		$this->assertArrayNotHasKey( CartItemPlan::SELLING_PLAN_ID_KEY, $item );
	}

	/**
	 * A variable product sold only on a plan, with one variation.
	 *
	 * @return array{0: int, 1: int, 2: int} Parent id, variation id, plan id.
	 */
	private function make_subscription_only_variable_product(): array {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Size' );
		$attribute->set_options( [ 'Small' ] );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Snack crate' );
		$parent->set_attributes( [ $attribute ] );
		$parent_id = (int) $parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_attributes( [ 'size' => 'Small' ] );
		$variation->set_regular_price( '30.00' );
		$variation_id = (int) $variation->save();

		$plan_id = (int) $this->make_plan()->get_id();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], false ) );

		return [ $parent_id, $variation_id, $plan_id ];
	}

	public function test_validation_refuses_a_subscription_only_product_on_several_plans_without_a_plan(): void {
		[ $product_id ] = $this->make_product_on_plan( false, 2 );

		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 ) );
		$this->assertStringContainsString( 'can only be purchased on a subscription plan', self::error_notices() );

		foreach ( ( new ApplicabilityStore() )->get( $product_id )->get_plan_ids() as $selected_id ) {
			$this->delete_plan( $selected_id );
		}
		ProductPlanResolver::reset(); // A later request.
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 ), 'Not sold one-time when no plan is left either.' );
	}

	public function test_validation_of_a_variation_checks_the_plan_of_its_parent(): void {
		[ $parent_id, $variation_id, $plan_id ] = $this->make_subscription_only_variable_product();
		$attributes                             = [ 'attribute_size' => 'Small' ];

		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent_id, 1, $variation_id, $attributes ), 'The product form.' );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $variation_id, 1 ), 'AJAX passes the variation as the product.' );
		wc_clear_notices();

		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent_id, 1, $variation_id, $attributes ), 'The product form, with the plan.' );
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $variation_id, 1 ), 'AJAX, with the plan.' );
		$key = (string) WC()->cart->add_to_cart( $parent_id, 1, $variation_id, $attributes );
		$this->assertSame( $plan_id, WC()->cart->get_cart_item( $key )[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		$this->assertSame( '', self::error_notices() );
	}

	public function test_validation_handles_the_empty_variation_id_of_an_unchosen_variation(): void {
		// The form handler passes '' until the shopper chooses a variation, then shows its own notice.
		[ $parent_id ] = $this->make_subscription_only_variable_product();
		$without_plans = $this->make_priced_product( '20.00' )->get_id();

		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent_id, 1, '', [] ) );
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $without_plans, 1, '', [] ) );
	}

	public function test_validation_accepts_arguments_of_other_types_from_the_filter(): void {
		[ $product_id ] = $this->make_product_on_plan( false, 2 );

		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', 1, (string) $product_id, '1', '', null, null ), 'A numeric string is the product id.' );
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', 1, 'not-a-product', 1 ), 'No product id: the earlier answer stands.' );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', null, 'not-a-product', 1 ), 'No product id: the earlier answer stands.' );
	}

	public function test_a_subscription_only_product_is_added_with_its_plan(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan( false );

		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		$passed                                     = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );
		$key                                        = $this->add_to_cart( $product_id, $plan_id );

		$this->assertTrue( $passed );
		$this->assertSame( $plan_id, WC()->cart->get_cart_item( $key )[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		$this->assertSame( '', self::error_notices() );
	}

	public function test_validation_passes_a_plan_less_add_of_products_sold_one_time(): void {
		[ $sold_both_ways ] = $this->make_product_on_plan();
		$without_plans      = $this->make_priced_product( '20.00' )->get_id();

		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $sold_both_ways, 1 ) );
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $without_plans, 1 ) );
		$this->assertSame( '', self::error_notices() );
	}

	/**
	 * @testWith ["bundled_by"]
	 *           ["composite_parent"]
	 *           ["mnm_container"]
	 *
	 * @param string $parent_key Key that names the container on a child line.
	 */
	public function test_a_container_key_does_not_pass_an_add_without_a_plan( string $parent_key ): void {
		[ $product_id ] = $this->make_product_on_plan( false, 2 );

		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1, 0, [], [ $parent_key => 'x' ] ) );
	}

	public function test_the_store_api_refuses_a_plan_less_add_of_several_plans_or_a_variation(): void {
		[ $product_id ]     = $this->make_product_on_plan( false, 2 );
		[ , $variation_id ] = $this->make_subscription_only_variable_product();
		$simple_response    = $this->add_through_the_store_api( $product_id );
		$variation_response = $this->dispatch_store_api(
			'POST',
			'/cart/add-item',
			[
				'id'        => $variation_id,
				'quantity'  => 1,
				'variation' => [
					[
						'attribute' => 'Size',
						'value'     => 'Small',
					],
				],
			]
		);
		$simple_body        = $simple_response->get_data();
		$variation_body     = $variation_response->get_data();

		$this->assertSame( 400, $simple_response->get_status(), (string) wp_json_encode( $simple_body ) );
		$this->assertStringContainsString( 'can only be purchased on a subscription plan', $simple_body['message'] );
		$this->assertSame( 400, $variation_response->get_status(), (string) wp_json_encode( $variation_body ) );
		$this->assertStringContainsString( 'can only be purchased on a subscription plan', $variation_body['message'] );
		$this->assertSame( [], WC()->cart->get_cart() );
	}

	public function test_the_store_api_adds_a_product_sold_both_ways_without_a_plan(): void {
		[ $product_id ] = $this->make_product_on_plan();

		$response = $this->add_through_the_store_api( $product_id );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_validation_refuses_the_add_when_the_plans_cannot_be_read(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();

		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		$this->fail_next_query( self::plan_read() );
		$passed = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );

		$this->assertFalse( $passed );
		$this->assertStringContainsString( 'The subscription could not be added right now.', self::error_notices() );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', self::error_notices(), 'The database error is not shown.' );
	}

	/**
	 * @testWith [0]
	 *           [1]
	 *
	 * @param int $reads_before Plan reads that succeed: the check of the plan, then the read of its terms.
	 */
	public function test_an_add_whose_plans_cannot_be_read_adds_nothing( int $reads_before ): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();

		$this->fail_next_query( self::plan_read(), $reads_before );
		$key = $this->add_to_cart( $product_id, $plan_id );

		$this->assertSame( '', $key, 'Not added as a one-time purchase either.' );
		$this->assertSame( [], WC()->cart->get_cart() );
		$this->assertStringContainsString( 'The subscription could not be added right now.', self::error_notices() );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', self::error_notices() );
	}

	public function test_an_add_keeps_its_plan_when_another_plugin_returns_no_cart_item_data(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		add_filter( 'woocommerce_add_cart_item_data', '__return_null', 5 );

		$this->add_to_cart( $product_id, $plan_id );

		$this->assertSame( $plan_id, self::plan_id_of_the_only_line() );
	}

	/**
	 * The plan id on the only cart line, or null when it has none.
	 */
	private static function plan_id_of_the_only_line(): ?int {
		$lines = WC()->cart->get_cart();
		self::assertCount( 1, $lines );
		$line = reset( $lines );

		return $line[ CartItemPlan::SELLING_PLAN_ID_KEY ] ?? null;
	}

	/**
	 * Add a product through the Store API without a plan.
	 *
	 * @param int $product_id Product id.
	 */
	private function add_through_the_store_api( int $product_id ): WP_REST_Response {
		return $this->dispatch_store_api(
			'POST',
			'/cart/add-item',
			[
				'id'       => $product_id,
				'quantity' => 1,
			]
		);
	}

	public function test_validation_passes_a_plan_less_add_of_a_product_sold_only_on_one_plan(): void {
		[ $product_id ] = $this->make_product_on_plan( false );

		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 ) );
		$this->assertSame( '', self::error_notices() );
	}

	public function test_a_direct_plan_less_add_of_a_product_sold_only_on_one_plan_gets_that_plan(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan( false );

		$this->add_to_cart( $product_id, null );

		$this->assertSame( $plan_id, self::plan_id_of_the_only_line() );
	}

	public function test_the_store_api_adds_a_product_sold_only_on_one_plan_on_that_plan(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan( false );

		$response = $this->add_through_the_store_api( $product_id );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $plan_id, self::plan_id_of_the_only_line() );
	}

	public function test_an_add_to_cart_link_adds_a_product_sold_only_on_one_plan_on_that_plan(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan( false );
		// phpcs:disable WordPress.Security.NonceVerification -- The test builds the request; add-to-cart links carry no nonce.
		$_REQUEST['add-to-cart'] = (string) $product_id;
		try {
			WC_Form_Handler::add_to_cart_action();
		} finally {
			unset( $_REQUEST['add-to-cart'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification

		$this->assertSame( '', self::error_notices() );
		$this->assertSame( $plan_id, self::plan_id_of_the_only_line() );
	}

	public function test_a_posted_plan_that_does_not_apply_is_not_replaced_by_the_default_plan(): void {
		[ $product_id ] = $this->make_product_on_plan( false );
		[ , $other_id ] = $this->make_product_on_plan( false );

		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $other_id;
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 ) );
		$this->assertStringContainsString( 'The selected subscription plan is not available', self::error_notices() );

		$data = ( new AddToCart() )->add_cart_item_data( [], $product_id );
		$this->assertArrayNotHasKey( CartItemPlan::SELLING_PLAN_ID_KEY, $data );
	}

	public function test_a_direct_plan_less_add_of_a_product_on_several_plans_gets_no_plan(): void {
		[ $product_id ] = $this->make_product_on_plan( false, 2 );

		$this->add_to_cart( $product_id, null );

		$this->assertNull( self::plan_id_of_the_only_line(), 'Checkout refuses it (provide_lines_without_a_valid_plan).' );
	}

	public function test_a_direct_plan_less_add_of_a_variation_on_one_plan_gets_no_plan(): void {
		[ $parent_id, $variation_id ] = $this->make_subscription_only_variable_product();

		WC()->cart->add_to_cart( $parent_id, 1, $variation_id, [ 'attribute_size' => 'Small' ] );

		$this->assertNull( self::plan_id_of_the_only_line() );
	}

	public function test_a_plan_less_add_of_a_product_sold_both_ways_on_one_plan_stays_one_time(): void {
		[ $product_id ] = $this->make_product_on_plan();

		$this->add_to_cart( $product_id, null );

		$this->assertNull( self::plan_id_of_the_only_line() );
	}

	public function test_a_plan_less_add_whose_plans_cannot_be_read_is_refused(): void {
		[ $product_id ] = $this->make_product_on_plan( false );

		$this->fail_next_query( self::plan_read() );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 ) );
		$this->assertStringContainsString( 'The subscription could not be added right now.', self::error_notices() );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', self::error_notices() );
		wc_clear_notices();

		$this->fail_next_query( self::plan_read() );
		$key = $this->add_to_cart( $product_id, null );
		$this->assertSame( '', $key, 'Not added as a one-time purchase either.' );
		$this->assertSame( [], WC()->cart->get_cart() );
	}

	public function test_a_line_on_the_default_plan_is_priced_and_saved_as_if_the_plan_was_chosen(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan( false );

		$this->add_through_the_store_api( $product_id );
		[ $defaulted, $defaulted_terms ] = $this->price_and_terms_of_the_only_line();
		WC()->cart->empty_cart();
		$this->add_to_cart( $product_id, $plan_id );
		[ $chosen, $chosen_terms ] = $this->price_and_terms_of_the_only_line();

		$this->assertSame( '18', (string) $defaulted );
		$this->assertSame( $chosen, $defaulted );
		$this->assertSame( $chosen_terms, $defaulted_terms );
	}

	/**
	 * The price of the only cart line after the totals, and the plan terms its order line would save.
	 *
	 * @return array{0: mixed, 1: mixed}
	 */
	private function price_and_terms_of_the_only_line(): array {
		WC()->cart->calculate_totals();
		$lines = WC()->cart->get_cart();
		$line  = reset( $lines );
		$item  = new WC_Order_Item_Product();
		( new OrderItemPlan() )->copy_to_line_item_meta( $item, (string) $line['key'], $line );

		return [ $line['data']->get_price(), $item->get_meta( PlanSnapshot::ORDER_ITEM_META_KEY ) ];
	}
}
