<?php
/**
 * Integration tests for the price of a cart item on its plan, read through WooCommerce's price filters.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlanPrice;
use Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\StoreApiExtension;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Cart_Session;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlanPrice
 */
final class CartItemPlanPriceTest extends LiteIntegrationTestCase {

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

		// Registered after CartItemPlanPrice at the same priority, so it runs after the plan is attached.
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

	public function test_a_line_keeps_the_terms_it_was_shown_with_when_its_plan_is_edited_or_deleted(): void {
		[ $product_id, $plan_id ] = $this->make_product_on_plan();
		$key                      = $this->add_to_cart( $product_id, $plan_id );

		foreach ( [ 'edited', 'deleted' ] as $change ) {
			$this->change_plan( $plan_id, $change );
			WC()->cart->calculate_totals();
			$cart_item = WC()->cart->get_cart_item( $key );

			$this->assertSame( 18.0, self::line_price( $key ), $change );
			$this->assertStringContainsString( '/ month', apply_filters( 'woocommerce_cart_item_price', '', $cart_item, $key ), $change );
		}
	}

	public function test_a_variation_is_priced_on_its_plan(): void {
		[ $parent_id, $variation_id ] = $this->make_variable_product();
		$plan_id                      = (int) $this->make_policy_plan( 'percentage', 10 )->get_id();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan_id;

		$key = (string) WC()->cart->add_to_cart( $parent_id, 1, $variation_id );

		$this->assertEqualsWithDelta( 27.0, self::line_price( $key ), 0.0001 );
	}

	public function test_a_non_numeric_price_is_returned_as_is(): void {
		$product = WC()->cart->get_cart_item( $this->add_product_on_five_off_plan() )['data'];

		$this->assertSame( '', apply_filters( 'woocommerce_product_get_price', '', $product ) );
	}

	public function test_the_plan_is_applied_at_the_steps_premium_uses(): void {
		$this->assertSame( 19, $this->get_hook_priority( 'woocommerce_add_to_cart', CartItemPlanPrice::class ) );
		$this->assertSame( 5, $this->get_hook_priority( 'woocommerce_cart_loaded_from_session', CartItemPlanPrice::class ) );
	}
}
