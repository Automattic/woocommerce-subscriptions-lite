<?php
/**
 * Integration tests for the cart-side selling-plan round-trip.
 *
 * The capture, validation, and pricing paths run END TO END through the real
 * WooCommerce cart: a real product with real Lite applicability, the plan read
 * back through the engine catalog, and the hooks firing as a live add-to-cart
 * would fire them. The order-line-item write is exercised directly (the hook
 * WooCommerce fires only during checkout order creation), mirroring the
 * checkout-handler test's approach.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\PlanStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\PlanRepository;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\StoreApiExtension;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Error;
use Exception;
use WC_Cart_Session;
use WC_Form_Handler;
use WC_Order_Item_Product;
use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_REST_Response;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts
 */
final class CartPlanHooksTest extends LiteIntegrationTestCase {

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
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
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
			unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
		} else {
			$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		}

		return (string) WC()->cart->add_to_cart( $product_id );
	}

	public function test_add_to_cart_with_a_valid_plan_captures_the_plan_id(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_id    = (int) $this->make_plan()->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$key  = $this->add_to_cart( $product_id, $plan_id );
		$item = WC()->cart->get_cart_item( $key );

		$this->assertSame( $plan_id, $item[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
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

		$this->assertArrayNotHasKey( CartPlanHooks::SELLING_PLAN_ID_KEY, $item );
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

		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $other_id;
		$passed                                      = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );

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

		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $attached_id;
		$passed                                      = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );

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
		$this->assertArrayNotHasKey( CartPlanHooks::SELLING_PLAN_ID_KEY, $item, 'The non-applicable plan is not attached.' );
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
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );

		$passed = apply_filters(
			'woocommerce_add_to_cart_validation',
			true,
			$product_id,
			1,
			0,
			[],
			[ CartPlanHooks::SELLING_PLAN_ID_KEY => $other_id ]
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
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );

		$result = ( new CartPlanHooks() )->add_cart_item_data(
			[ CartPlanHooks::SELLING_PLAN_ID_KEY => $other_id ],
			$product_id
		);

		$this->assertArrayNotHasKey( CartPlanHooks::SELLING_PLAN_ID_KEY, $result, 'The injected non-applicable plan is stripped.' );
	}

	public function test_capture_keeps_a_valid_store_api_plan(): void {
		$product_id  = $this->make_priced_product( '20.00' )->get_id();
		$attached_id = (int) $this->make_plan( 'month' )->get_id();
		( new ApplicabilityStore() )->set(
			$product_id,
			new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $attached_id ] )
		);
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );

		$result = ( new CartPlanHooks() )->add_cart_item_data(
			[ CartPlanHooks::SELLING_PLAN_ID_KEY => $attached_id ],
			$product_id
		);

		$this->assertSame( $attached_id, $result[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
	}

	public function test_an_array_shaped_plan_id_is_treated_as_one_time_not_fatal(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$this->make_plan();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Simulating a tampered add-to-cart POST.
		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = [ '99' ];
		$key  = (string) WC()->cart->add_to_cart( $product_id );
		$item = WC()->cart->get_cart_item( $key );

		$this->assertNotSame( '', $key, 'The add still succeeds as a one-time purchase.' );
		$this->assertArrayNotHasKey( CartPlanHooks::SELLING_PLAN_ID_KEY, $item );
	}

	public function test_the_line_price_reflects_the_recurring_amount(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_id    = (int) $this->make_policy_plan( 'percentage', 10.0 )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$this->add_to_cart( $product_id, $plan_id );
		WC()->cart->calculate_totals();

		$item = array_values( WC()->cart->get_cart() )[0];
		$this->assertSame( 18.0, (float) $item['data']->get_price(), 'Line price is 10% off $20.' );
	}

	public function test_pricing_is_idempotent_across_recalculations(): void {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_id    = (int) $this->make_policy_plan( 'percentage', 10.0 )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		$this->add_to_cart( $product_id, $plan_id );
		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();

		$item = array_values( WC()->cart->get_cart() )[0];
		$this->assertSame( 18.0, (float) $item['data']->get_price(), 'The discount does not compound.' );
	}

	/**
	 * Add a $20 product on a $12 sale to the cart on a 10% plan.
	 *
	 * @return string Cart item key.
	 */
	private function add_sale_product_on_ten_percent_plan(): string {
		$product_id = $this->make_priced_product( '20.00', '12.00' )->get_id();
		$plan_id    = (int) $this->make_policy_plan( 'percentage', 10.0 )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		return $this->add_to_cart( $product_id, $plan_id );
	}

	/**
	 * The current price of a cart line's product.
	 *
	 * @param string $cart_item_key Cart item key.
	 */
	private static function line_price( string $cart_item_key ): float {
		return (float) WC()->cart->get_cart()[ $cart_item_key ]['data']->get_price();
	}

	public function test_pricing_applies_the_plan_to_the_sale_price(): void {
		$key = $this->add_sale_product_on_ten_percent_plan();
		WC()->cart->calculate_totals();

		$this->assertSame( 10.8, self::line_price( $key ), 'Plan discount applies to the current price, the sale price.' );
	}

	public function test_sale_pricing_does_not_compound_across_recalculations(): void {
		$key = $this->add_sale_product_on_ten_percent_plan();
		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();

		$this->assertSame( 10.8, self::line_price( $key ) );
	}

	public function test_a_price_another_plugin_sets_later_becomes_the_base(): void {
		$key = $this->add_sale_product_on_ten_percent_plan();
		WC()->cart->calculate_totals();

		WC()->cart->get_cart()[ $key ]['data']->set_price( '15.00' );
		WC()->cart->calculate_totals();

		$this->assertSame( 13.5, self::line_price( $key ) );
	}

	/**
	 * Raise every product price by 10% at a filter priority, as a currency or dynamic pricing
	 * plugin does.
	 *
	 * @param int $priority Filter priority.
	 */
	private static function raise_prices_by_ten_percent( int $priority = 10 ): void {
		add_filter(
			'woocommerce_product_get_price',
			static function ( $price ) {
				return '' === $price ? $price : (string) ( (float) $price * 1.1 );
			},
			$priority
		);
	}

	/**
	 * Add a $20 product to the cart on a plan with $5 off.
	 *
	 * @return string Cart item key.
	 */
	private function add_product_on_five_off_plan(): string {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_id    = (int) $this->make_policy_plan( 'fixed_amount', 5.0 )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );

		return $this->add_to_cart( $product_id, $plan_id );
	}

	public function test_the_plan_applies_to_the_price_an_earlier_filter_produced(): void {
		self::raise_prices_by_ten_percent();
		$key = $this->add_product_on_five_off_plan();
		WC()->cart->calculate_totals();

		$item = WC()->cart->get_cart()[ $key ];
		$this->assertEqualsWithDelta( 17.0, self::line_price( $key ), 0.0001, '$5 off the filtered $22.' );
		$this->assertSame( self::line_price( $key ), ( new StoreApiExtension() )->get_item_data( $item )['recurring_amount'], 'The Store API shows the amount the cart charges.' );
		$this->assertEqualsWithDelta( 17.0, (float) WC()->cart->get_total( 'edit' ), 0.0001 );
	}

	public function test_a_filter_after_the_plan_applies_to_the_plan_price(): void {
		self::raise_prices_by_ten_percent( 100 );
		$key = $this->add_product_on_five_off_plan();
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta( 16.5, self::line_price( $key ), 0.0001, '10% on $5 off $20.' );
	}

	public function test_the_filtered_plan_price_is_stable_across_totals_passes(): void {
		self::raise_prices_by_ten_percent();
		$key = $this->add_product_on_five_off_plan();

		for ( $pass = 1; $pass <= 3; $pass++ ) {
			WC()->cart->calculate_totals();
			$this->assertEqualsWithDelta( 17.0, self::line_price( $key ), 0.0001, "Pass {$pass}." );
			$this->assertEqualsWithDelta( 17.0, (float) WC()->cart->get_total( 'edit' ), 0.0001, "Pass {$pass}." );
		}
	}

	public function test_a_line_loaded_from_the_session_is_on_its_plan_before_the_totals(): void {
		$key           = $this->add_sale_product_on_ten_percent_plan();
		$added_product = WC()->cart->get_cart()[ $key ]['data'];
		$totals_so_far = did_action( 'woocommerce_before_calculate_totals' );

		( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session();

		$loaded_product = WC()->cart->get_cart()[ $key ]['data'];
		$this->assertNotSame( $added_product, $loaded_product, 'The session gives the line a new product object.' );
		$this->assertSame( $totals_so_far, did_action( 'woocommerce_before_calculate_totals' ), 'The totals did not run.' );
		$this->assertSame( 10.8, self::line_price( $key ) );
	}

	public function test_the_stored_price_of_a_line_is_never_changed(): void {
		$key = $this->add_sale_product_on_ten_percent_plan();
		WC()->cart->calculate_totals();

		$this->assertSame( 12.0, (float) WC()->cart->get_cart()[ $key ]['data']->get_price( 'edit' ) );
	}

	public function test_a_quantity_change_keeps_the_unit_price(): void {
		$key = $this->add_sale_product_on_ten_percent_plan();
		WC()->cart->calculate_totals();

		WC()->cart->set_quantity( $key, 3 );
		WC()->cart->calculate_totals();

		$this->assertSame( 10.8, self::line_price( $key ) );
		$this->assertEqualsWithDelta( 32.4, (float) WC()->cart->get_cart()[ $key ]['line_subtotal'], 0.0001 );
	}

	public function test_line_price_reflects_a_fixed_amount_discount(): void {
		$key = $this->add_product_on_five_off_plan();
		WC()->cart->calculate_totals();

		$this->assertSame( 15.0, self::line_price( $key ), '$5 off $20.' );
	}

	public function test_a_line_is_on_its_plan_when_the_add_to_cart_action_runs(): void {
		$read = null;
		add_action(
			'woocommerce_add_to_cart',
			static function ( $cart_item_key ) use ( &$read ): void {
				$read = (float) WC()->cart->get_cart_contents()[ $cart_item_key ]['data']->get_price();
			},
			19
		);

		$this->add_product_on_five_off_plan();

		// Registered after CartPlanHooks at the same priority, so it runs after the plan is attached.
		$this->assertSame( 15.0, $read, 'Read after the line is put on its plan, before the totals.' );
	}

	public function test_a_line_is_not_on_its_plan_before_the_add_to_cart_attach_point(): void {
		$read = null;
		add_action(
			'woocommerce_add_to_cart',
			static function ( $cart_item_key ) use ( &$read ): void {
				$read = (float) WC()->cart->get_cart_contents()[ $cart_item_key ]['data']->get_price();
			},
			18
		);

		$this->add_product_on_five_off_plan();

		$this->assertSame( 20.0, $read, 'The plan is attached at priority 19, not earlier.' );
	}

	public function test_a_price_a_per_item_filter_sets_on_add_is_the_base_of_the_plan(): void {
		add_filter(
			'woocommerce_add_cart_item',
			static function ( $cart_item ) {
				$cart_item['data']->set_price( (float) $cart_item['data']->get_price() + 2 );
				return $cart_item;
			},
			20
		);

		$key = $this->add_product_on_five_off_plan();
		WC()->cart->calculate_totals();

		$this->assertSame( 17.0, self::line_price( $key ), '$5 off $20 plus $2, the plan applied once.' );
	}

	public function test_a_price_a_per_item_filter_sets_on_session_load_is_the_base_of_the_plan(): void {
		$key = $this->add_product_on_five_off_plan();
		add_filter(
			'woocommerce_get_cart_item_from_session',
			static function ( $cart_item ) {
				$cart_item['data']->set_price( (float) $cart_item['data']->get_price() + 2 );
				return $cart_item;
			}
		);
		$totals_so_far = did_action( 'woocommerce_before_calculate_totals' );

		( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session();

		$this->assertSame( $totals_so_far, did_action( 'woocommerce_before_calculate_totals' ), 'The totals did not run.' );
		$this->assertSame( 17.0, self::line_price( $key ), '$5 off $20 plus $2, the plan applied once.' );
	}

	public function test_a_cart_item_restored_after_its_removal_is_priced_on_its_plan(): void {
		$key = $this->add_product_on_five_off_plan();
		WC()->cart->remove_cart_item( $key );

		WC()->cart->restore_cart_item( $key );
		WC()->cart->calculate_totals();

		$this->assertSame( 15.0, self::line_price( $key ), 'The new product object is on its plan once the totals run.' );

		( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session();

		$this->assertSame( 15.0, self::line_price( $key ), 'And on the next load from the session.' );
	}

	public function test_a_plan_line_and_a_one_time_line_of_one_product_keep_their_own_prices(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$plan_line                = $this->add_to_cart( $product_id, $plan_id );
		$one_time_line            = $this->add_to_cart( $product_id, null );
		WC()->cart->calculate_totals();

		$this->assertSame( 18.0, self::line_price( $plan_line ) );
		$this->assertSame( 20.0, self::line_price( $one_time_line ) );
	}

	public function test_lines_of_one_product_loaded_from_the_session_do_not_share_a_plan(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$plan_line                = $this->add_to_cart( $product_id, $plan_id );
		$one_time_line            = $this->add_to_cart( $product_id, null );

		( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session();

		$cart = WC()->cart->get_cart();
		$this->assertNotSame( $cart[ $plan_line ]['data'], $cart[ $one_time_line ]['data'], 'Each line has its own product object.' );
		$this->assertSame( 18.0, self::line_price( $plan_line ) );
		$this->assertSame( 20.0, self::line_price( $one_time_line ) );
	}

	public function test_a_line_returns_to_its_own_price_when_its_plan_is_deleted(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$key                      = $this->add_to_cart( $product_id, $plan_id );
		WC()->cart->calculate_totals();
		$this->assertSame( 18.0, self::line_price( $key ) );

		( new PlanRepository() )->delete( $plan_id, Package::EXTENSION_SLUG );
		WC()->cart->calculate_totals();

		$this->assertSame( 20.0, self::line_price( $key ) );
	}

	public function test_copy_to_line_item_meta_skips_an_unresolvable_plan(): void {
		// Money-path safety: a plan id that no longer resolves is priced as
		// one-time, so no plan meta is written (no phantom subscription).
		$item = new WC_Order_Item_Product();

		( new CartPlanHooks() )->copy_to_line_item_meta(
			$item,
			'cart-key',
			[ CartPlanHooks::SELLING_PLAN_ID_KEY => 999999 ]
		);

		$this->assertFalse( $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) );
	}

	public function test_get_item_data_adds_a_plan_label_row(): void {
		// Post the name/description drop, a plan's customer-facing label is its
		// cadence read as an adjective.
		$plan      = $this->make_plan( 'month', 1 );
		$cart_item = [ CartPlanHooks::SELLING_PLAN_ID_KEY => (int) $plan->get_id() ];

		$rows = ( new CartPlanHooks() )->get_item_data( [], $cart_item );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Monthly', $rows[0]['value'] );
	}

	public function test_a_line_on_an_archived_plan_still_resolves(): void {
		$plan = $this->make_plan( 'month', 1 );
		$this->set_plan_status( $plan->get_id(), PlanStatus::ARCHIVED );

		$rows = ( new CartPlanHooks() )->get_item_data( [], [ CartPlanHooks::SELLING_PLAN_ID_KEY => $plan->get_id() ] );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Monthly', $rows[0]['value'] );
	}

	public function test_a_line_on_a_plan_without_usable_billing_reads_as_one_time(): void {
		$plan = $this->make_unvalidated_plan( 'month', 1, null, [ 'billing_policy' => null ] );

		$this->assertSame( [], ( new CartPlanHooks() )->get_item_data( [], [ CartPlanHooks::SELLING_PLAN_ID_KEY => $plan->get_id() ] ) );
	}

	public function test_get_item_data_leaves_one_time_lines_untouched(): void {
		$rows = ( new CartPlanHooks() )->get_item_data( [], [] );

		$this->assertSame( [], $rows );
	}

	public function test_cart_item_price_appends_the_cadence(): void {
		$plan      = $this->make_plan( 'month', 1 );
		$cart_item = [ CartPlanHooks::SELLING_PLAN_ID_KEY => (int) $plan->get_id() ];

		$html = ( new CartPlanHooks() )->cart_item_price( '<span>$18.00</span>', $cart_item );

		$this->assertStringContainsString( '<span class="wc-subscriptions-lite-cadence">/ month</span>', $html, 'The cadence is wrapped so it can be styled.' );
	}

	public function test_copy_to_line_item_meta_saves_the_plan_terms(): void {
		$plan  = $this->make_plan();
		$order = wc_create_order();
		$item  = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		( new CartPlanHooks() )->copy_to_line_item_meta(
			$item,
			'cart-key',
			[ CartPlanHooks::SELLING_PLAN_ID_KEY => (int) $plan->get_id() ]
		);

		$this->assertEquals( PlanSnapshot::from_plan( $plan ), PlanSnapshot::from_order_item( $item ) );
		$this->assertFalse( $item->meta_exists( CartPlanHooks::SELLING_PLAN_ID_KEY ), 'The plan id is in the saved terms.' );
	}

	public function test_copy_to_line_item_meta_skips_one_time_lines(): void {
		$item = new WC_Order_Item_Product();

		( new CartPlanHooks() )->copy_to_line_item_meta( $item, 'cart-key', [] );

		$this->assertFalse( $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) );
	}

	public function test_register_wires_the_default_hooks(): void {
		// The module registers with its real seams (new self()); asserting the
		// hooks are bound verifies the production wiring, not a mocked seam.
		remove_all_filters( 'woocommerce_add_to_cart_validation' );
		remove_all_filters( 'woocommerce_add_cart_item_data' );
		remove_all_actions( 'woocommerce_add_to_cart' );
		remove_all_actions( 'woocommerce_cart_loaded_from_session' );
		remove_all_actions( 'woocommerce_checkout_create_order_line_item' );

		CartPlanHooks::register();

		$this->assertNotFalse( has_filter( 'woocommerce_add_to_cart_validation' ) );
		$this->assertNotFalse( has_filter( 'woocommerce_add_cart_item_data' ) );
		$this->assertSame( 19, $this->get_hook_priority( 'woocommerce_add_to_cart', CartPlanHooks::class ) );
		$this->assertSame( 5, $this->get_hook_priority( 'woocommerce_cart_loaded_from_session', CartPlanHooks::class ) );
		$this->assertNotFalse( has_filter( 'woocommerce_before_calculate_totals' ) );
		$this->assertNotFalse( has_action( 'woocommerce_checkout_create_order_line_item' ) );
	}

	public function test_the_saved_terms_are_not_shown_with_the_order_line(): void {
		$plan  = $this->make_plan();
		$order = $this->create_subscription_order( $this->create_customer() );
		$this->stamp_plan( $order, $plan );
		$items = wc_get_order( $order->get_id() )->get_items();
		$item  = reset( $items );
		$item->add_meta_data( '_visible', 'yes' );
		$item->save();

		// The admin order screen passes '' to show underscored keys too.
		$shown = wp_list_pluck( $item->get_all_formatted_meta_data( '' ), 'key' );

		$this->assertTrue( $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) );
		$this->assertSame( [ '_visible' ], array_values( $shown ) );
	}

	/**
	 * Every error notice, as one string.
	 */
	private static function error_notices(): string {
		return implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
	}

	/**
	 * Make a saved product virtual, so checkout needs no shipping.
	 *
	 * @param int $product_id Product id.
	 */
	private function make_virtual( int $product_id ): void {
		$product = wc_get_product( $product_id );
		$product->set_virtual( true );
		$product->save();
	}

	/**
	 * Submit the classic checkout form as its AJAX request does, paying by cash on delivery.
	 *
	 * @return array<string, mixed> The JSON response.
	 */
	private function submit_classic_checkout(): array {
		// phpcs:disable WordPress.Security.NonceVerification -- The test builds the request; checkout verifies its nonce.
		$post_before    = $_POST;
		$request_before = $_REQUEST;
		$_POST          = [
			'payment_method'                     => 'cod',
			'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
		];
		foreach ( self::BILLING_ADDRESS as $field => $value ) {
			$_POST[ 'billing_' . $field ] = $value;
		}
		$_REQUEST = $_POST;
		// phpcs:enable WordPress.Security.NonceVerification

		// wp_send_json() ends the request through wp_die(). WooCommerce can catch the Error thrown here
		// and answer again, so only the output of the first wp_die() is the response.
		$response = null;
		$stop     = static function () use ( &$response ): callable {
			return static function () use ( &$response ): void {
				$response = $response ?? (string) ob_get_contents();
				throw new Error( 'wp_die' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $stop );
		ob_start();
		try {
			WC()->checkout()->process_checkout();
			$this->fail( 'Checkout must answer with JSON.' );
		} catch ( Error $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		} finally {
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $stop );
			$_POST    = $post_before;
			$_REQUEST = $request_before;
		}

		return (array) json_decode( (string) $response, true );
	}

	/**
	 * A product with plans that apply to it, and the first plan's id. With one plan, a product sold
	 * only on plans gets that plan on a plan-less add; with two, it is refused.
	 *
	 * @param bool $allow_one_time Whether the product also sells one-time.
	 * @param int  $plan_count     Plans the product is sold on: the first one at 10% off, then 20%.
	 * @return array{0: int, 1: int} Product id, first plan id.
	 */
	private function make_product_on_plan( bool $allow_one_time = true, int $plan_count = 1 ): array {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_ids   = [];
		for ( $i = 1; $i <= $plan_count; $i++ ) {
			$plan_ids[] = (int) $this->make_policy_plan( 'percentage', 10.0 * $i )->get_id();
		}
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, $plan_ids, $allow_one_time ) );

		return [ $product_id, $plan_ids[0] ];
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
			$this->set_plan_status( $selected_id, PlanStatus::ARCHIVED );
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

		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $parent_id, 1, $variation_id, $attributes ), 'The product form, with the plan.' );
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $variation_id, 1 ), 'AJAX, with the plan.' );
		$key = (string) WC()->cart->add_to_cart( $parent_id, 1, $variation_id, $attributes );
		$this->assertSame( $plan_id, WC()->cart->get_cart_item( $key )[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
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

	public function test_the_store_api_check_ignores_a_cart_item_that_is_not_an_array(): void {
		do_action( 'woocommerce_store_api_validate_cart_item', null, 'not-a-cart-item' );

		$this->assertSame( '', self::error_notices() );
	}

	public function test_a_subscription_only_product_is_added_with_its_plan(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan( false );

		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		$passed                                      = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );
		$key = $this->add_to_cart( $product_id, $plan_id );

		$this->assertTrue( $passed );
		$this->assertSame( $plan_id, WC()->cart->get_cart_item( $key )[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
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
			( new PlanRepository() )->delete( $plan_id, Package::EXTENSION_SLUG );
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
	}

	public function test_the_cart_check_refuses_a_line_whose_plan_cannot_be_read(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$key                      = $this->add_to_cart( $product_id, $plan_id );
		$cart_item                = WC()->cart->get_cart_item( $key );
		wc_clear_notices();
		$this->capture_log();

		// The totals are not recalculated, so the check itself reads the plan.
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
		$this->assertArrayNotHasKey( CartPlanHooks::SELLING_PLAN_ID_KEY, $child, 'A child gets no default plan.' );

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

	public function test_the_store_api_refuses_a_plan_less_add_of_several_plans_or_a_variation(): void {
		[ $product_id ]     = $this->make_product_on_plan( false, 2 );
		[ , $variation_id ] = $this->make_subscription_only_variable_product();
		$simple_response    = $this->dispatch_store_api(
			'POST',
			'/cart/add-item',
			[
				'id'       => $product_id,
				'quantity' => 1,
			]
		);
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

		$response = $this->dispatch_store_api(
			'POST',
			'/cart/add-item',
			[
				'id'       => $product_id,
				'quantity' => 1,
			]
		);

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_validation_refuses_the_add_when_the_plans_cannot_be_read(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();

		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		$this->fail_next_query( self::plan_read() );
		$passed = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 );

		$this->assertFalse( $passed );
		$this->assertStringContainsString( 'The subscription could not be added right now.', self::error_notices() );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', self::error_notices(), 'The database error is not shown.' );
	}

	public function test_an_add_whose_plans_cannot_be_read_adds_nothing(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();

		$this->fail_next_query( self::plan_read() );
		$key = $this->add_to_cart( $product_id, $plan_id );

		$this->assertSame( '', $key, 'Not added as a one-time purchase either.' );
		$this->assertSame( [], WC()->cart->get_cart() );
		$this->assertStringContainsString( 'The subscription could not be added right now.', self::error_notices() );
		$this->assertStringNotContainsString( 'table_that_does_not_exist', self::error_notices() );
	}

	public function test_checkout_line_item_creation_stops_when_the_plan_cannot_be_read(): void {
		$plan = $this->make_plan();
		$item = new WC_Order_Item_Product();
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );
		try {
			( new CartPlanHooks() )->copy_to_line_item_meta( $item, 'cart-key', [ CartPlanHooks::SELLING_PLAN_ID_KEY => (int) $plan->get_id() ] );
			$this->fail( 'Checkout must stop.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'Your subscription could not be processed right now. Please try again.', $e->getMessage() );
		}

		$this->assertFalse( $item->meta_exists( PlanSnapshot::ORDER_ITEM_META_KEY ) );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	/**
	 * Classic checkout submission calculates the totals before it runs the cart check, which
	 * then refuses it. The cart and checkout page render run the check before their totals.
	 */
	public function test_a_failed_pricing_read_fails_the_cart_check_run_after_the_totals(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$this->add_to_cart( $product_id, $plan_id );
		wc_clear_notices();

		$this->fail_next_query( self::plan_read() );
		WC()->cart->calculate_totals(); // The pricing pass does not throw.

		$this->assertCount( 1, WC()->cart->get_cart() );

		do_action( 'woocommerce_check_cart_items' );

		$this->assertStringContainsString( 'Your subscription could not be processed right now.', self::error_notices() );
	}

	public function test_a_cart_priced_without_a_failure_passes_the_cart_check(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$this->add_to_cart( $product_id, $plan_id );
		WC()->cart->calculate_totals();
		wc_clear_notices();

		do_action( 'woocommerce_check_cart_items' );

		$this->assertStringNotContainsString( 'could not be processed', self::error_notices() );
	}

	public function test_a_later_pricing_pass_that_reads_the_plan_clears_the_refusal(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$key                      = $this->add_to_cart( $product_id, $plan_id );
		wc_clear_notices();

		$this->fail_next_query( self::plan_read() );
		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals(); // The plan reads again in the same request.

		do_action( 'woocommerce_check_cart_items' );

		$this->assertStringNotContainsString( 'could not be processed', self::error_notices() );
		$this->assertSame( 18.0, (float) WC()->cart->get_cart()[ $key ]['data']->get_price(), 'Priced at the plan price.' );
	}

	public function test_a_failed_pricing_read_flags_only_its_own_line(): void {
		[ $failed_product_id, $failed_plan_id ]   = $this->make_product_on_plan();
		[ $healthy_product_id, $healthy_plan_id ] = $this->make_product_on_plan();
		$failed_key                               = $this->add_to_cart( $failed_product_id, $failed_plan_id );
		$healthy_key                              = $this->add_to_cart( $healthy_product_id, $healthy_plan_id );
		$this->assertSame( [ $failed_key, $healthy_key ], array_keys( WC()->cart->get_cart() ), 'The failing line is priced first.' );

		$this->fail_next_query( self::plan_read() );
		WC()->cart->calculate_totals();
		$cart = WC()->cart->get_cart();

		do_action( 'woocommerce_store_api_validate_cart_item', $cart[ $healthy_key ]['data'], $cart[ $healthy_key ] );
		$this->assertSame( 18.0, (float) $cart[ $healthy_key ]['data']->get_price(), 'The healthy line is priced.' );

		$this->expectException( RouteException::class );
		do_action( 'woocommerce_store_api_validate_cart_item', $cart[ $failed_key ]['data'], $cart[ $failed_key ] );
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

	public function test_a_failed_pricing_read_refuses_store_api_checkout(): void {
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

	public function test_the_display_hooks_degrade_when_the_plan_cannot_be_read(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$key                      = $this->add_to_cart( $product_id, $plan_id );
		$cart_item                = WC()->cart->get_cart()[ $key ];
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );

		$this->assertSame( [], apply_filters( 'woocommerce_get_item_data', [], $cart_item ), 'No plan label row.' );
		$this->assertSame( '$18.00', apply_filters( 'woocommerce_cart_item_price', '$18.00', $cart_item, $key ), 'No cadence.' );
		$this->assertSame( '$18.00', apply_filters( 'woocommerce_cart_item_subtotal', '$18.00', $cart_item, $key ), 'No cadence.' );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	public function test_a_failed_plan_read_is_logged_once_per_cart_item_per_request(): void {
		[ $product_id, $plan_id ]  = $this->make_product_on_plan();
		[ $other_id, $other_plan ] = $this->make_product_on_plan();
		$key                       = $this->add_to_cart( $product_id, $plan_id );
		$other_key                 = $this->add_to_cart( $other_id, $other_plan );
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );
		WC()->cart->calculate_totals();
		$logged_by_the_first_pass = $this->count_logged( $key );

		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();
		$cart_item = WC()->cart->get_cart()[ $key ];
		apply_filters( 'woocommerce_get_item_data', [], $cart_item );
		apply_filters( 'woocommerce_cart_item_price', '', $cart_item, $key );
		apply_filters( 'woocommerce_cart_item_subtotal', '', $cart_item, $key );

		$this->assertSame( 1, $logged_by_the_first_pass, 'The first pass logs the line once.' );
		$this->assertSame( 1, $this->count_logged( $key ), 'Later passes and display hooks log nothing more.' );
		$this->assertSame( 1, $this->count_logged( $other_key ), 'The other line logs its own failure once.' );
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
		$this->assertSame( [], $data['items'][0]['item_data'], 'No plan label row.' );
		$this->assertFalse( $data['extensions']['woocommerce-subscriptions-lite']['has_subscriptions'] );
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

	/**
	 * The plan id on the only cart line, or null when it has none.
	 */
	private static function plan_id_of_the_only_line(): ?int {
		$lines = WC()->cart->get_cart();
		self::assertCount( 1, $lines );
		$line = reset( $lines );

		return $line[ CartPlanHooks::SELLING_PLAN_ID_KEY ] ?? null;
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

		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $other_id;
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1 ) );
		$this->assertStringContainsString( 'The selected subscription plan is not available', self::error_notices() );

		$data = ( new CartPlanHooks() )->add_cart_item_data( [], $product_id );
		$this->assertArrayNotHasKey( CartPlanHooks::SELLING_PLAN_ID_KEY, $data );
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
		( new CartPlanHooks() )->copy_to_line_item_meta( $item, (string) $line['key'], $line );

		return [ $line['data']->get_price(), $item->get_meta( PlanSnapshot::ORDER_ITEM_META_KEY ) ];
	}
}
