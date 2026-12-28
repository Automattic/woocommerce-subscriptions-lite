<?php
/**
 * Integration tests for the cart rule: a subscription is bought on its own.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use WC_Product_Grouped;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\SubscriptionAloneValidation
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\CartErrorNotices
 */
final class SubscriptionAloneValidationTest extends LiteIntegrationTestCase {

	private const CODE    = 'woocommerce_subscriptions_lite_subscription_not_alone';
	private const MESSAGE = '"Coffee Box" is in your cart as a subscription and must be bought on its own. To continue, remove products until your cart has one subscription product, or none.';

	/**
	 * Ids of the orders created during a test.
	 *
	 * @var int[]
	 */
	private $created_orders = [];

	/**
	 * Start each test from an empty cart, as a customer who can check out on a plan.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( did_action( 'wp_loaded' ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		wc_clear_notices();
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );
		$this->created_orders = [];
		foreach ( [ 'woocommerce_checkout_order_created', 'woocommerce_store_api_checkout_order_processed' ] as $hook ) {
			add_action(
				$hook,
				function ( $order ): void {
					$this->created_orders[] = $order->get_id();
				}
			);
		}
	}

	/**
	 * Empty the cart, forget the session and clear notices between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		wc_clear_notices();
		// A checkout saves the session, which the test's rollback undoes: start the next test afresh.
		WC()->session->forget_session();
		parent::tear_down();
	}

	/**
	 * Carts that hold a subscription and something else.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_refused_carts(): array {
		return [
			'a subscription and a one-time product' => [ 'one_time' ],
			'the one-time product added first'      => [ 'one_time_first' ],
			'two products on one plan'              => [ 'same_plan' ],
			'two products on two plans'             => [ 'other_plan' ],
			'one product on two plans'              => [ 'two_plans' ],
			'one product on a plan and one-time'    => [ 'both_ways' ],
			'two variations on one plan'            => [ 'variations' ],
		];
	}

	/**
	 * @dataProvider provide_refused_carts
	 *
	 * @param string $contents What the cart holds.
	 */
	public function test_checkout_is_refused_and_nothing_is_removed( string $contents ): void {
		$this->fill_cart( $contents );
		$keys = array_keys( WC()->cart->get_cart() );
		$this->assertCount( 2, $keys, 'Both products are added.' );
		wc_clear_notices();

		$classic = $this->submit_classic_checkout();
		$this->assertSame( 'failure', $classic['result'] ?? null, (string) wp_json_encode( $classic ) );
		$this->assertStringContainsString( self::MESSAGE, self::as_text( (string) ( $classic['messages'] ?? '' ) ) );
		wc_clear_notices();

		$response = $this->place_store_api_order( 'cod' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( [ self::MESSAGE ], self::get_cart_errors( (array) $response->get_data()['data']['cart'] ) );

		$this->assertSame( [], $this->created_orders, 'No order is created, so nothing is charged.' );
		$this->assertSame( $keys, array_keys( WC()->cart->get_cart() ) );
	}

	/**
	 * Carts the rule allows.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_allowed_carts(): array {
		return [
			'one subscription, several units'         => [ 'quantity' ],
			'one subscription on two lines'           => [ 'two_lines' ],
			'one-time products only'                  => [ 'no_plan' ],
			'a bundle of a subscription-only product' => [ 'bundle' ],
		];
	}

	/**
	 * @dataProvider provide_allowed_carts
	 *
	 * @param string $contents What the cart holds.
	 */
	public function test_an_allowed_cart_checks_out( string $contents ): void {
		$this->fill_cart( $contents );
		wc_clear_notices();

		do_action( 'woocommerce_check_cart_items' );
		$this->assertSame( [], wc_get_notices( 'error' ) );

		$response = $this->place_store_api_order( 'cod' );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_a_bundle_next_to_a_subscription_is_refused(): void {
		$this->fill_cart( 'bundle' );
		$this->add_on_plan( ...$this->make_virtual_product_on_plan() );
		wc_clear_notices();

		$this->assertSame( 409, $this->place_store_api_order( 'cod' )->get_status() );
	}

	public function test_a_grouped_add_puts_every_item_in_the_cart_and_checkout_waits_for_the_shopper(): void {
		[ $subscription_only ] = $this->make_virtual_product_on_plan( false );
		$one_time              = $this->make_priced_product( '20.00' )->get_id();
		$grouped               = new WC_Product_Grouped();
		$grouped->set_name( 'Coffee set' );
		$grouped->set_children( [ $subscription_only, $one_time ] );
		$grouped->save();

		// As WooCommerce's grouped form handler adds the items.
		foreach ( $grouped->get_children() as $child_id ) {
			$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, $child_id, 1 ) );
			WC()->cart->add_to_cart( $child_id );
		}
		$this->assertCount( 2, WC()->cart->get_cart() );

		$this->assertSame( [ self::MESSAGE ], self::get_cart_errors( (array) $this->dispatch_store_api( 'GET', '/cart' )->get_data() ) );
	}

	public function test_the_classic_pages_show_the_message_once_until_the_cart_is_fixed(): void {
		$this->fill_cart( 'one_time' );
		wc_clear_notices();

		$cart_page = self::as_text( do_shortcode( '[woocommerce_cart]' ) );
		$this->assertSame( 1, substr_count( $cart_page, self::MESSAGE ), $cart_page );

		do_action( 'woocommerce_check_cart_items' );
		do_action( 'woocommerce_check_cart_items' );
		$this->assertCount( 1, wc_get_notices( 'error' ), 'A repeated check adds no second notice.' );
		wc_clear_notices();

		// Opened directly: the page shows the message in place of the form.
		$checkout_page = self::as_text( do_shortcode( '[woocommerce_checkout]' ) );
		$this->assertSame( 1, substr_count( $checkout_page, self::MESSAGE ), $checkout_page );
		$this->assertStringNotContainsString( 'Place order', $checkout_page );
		wc_clear_notices();

		foreach ( WC()->cart->get_cart() as $key => $cart_item ) {
			if ( 0 === CartItemPlan::get_plan_id( $cart_item ) ) {
				WC()->cart->remove_cart_item( $key );
			}
		}
		$classic = $this->submit_classic_checkout();
		$this->assertSame( 'success', $classic['result'] ?? null, (string) wp_json_encode( $classic ) );
	}

	public function test_the_checkout_page_of_a_cart_without_a_subscription_keeps_woocommerces_message(): void {
		$this->fill_cart( 'no_plan' );
		wc_clear_notices();
		wc_add_notice( 'An error of another plugin.', 'error' );

		do_action( 'woocommerce_cart_has_errors' );

		$this->expectOutputString( '' );
		$this->assertCount( 1, wc_get_notices( 'error' ) );
	}

	public function test_the_message_names_the_first_subscription_product(): void {
		WC()->cart->add_to_cart( $this->make_priced_product( '20.00' )->get_id() );
		foreach ( [ '<b>Tea</b> & "Honey"', 'Juice' ] as $name ) {
			[ $product_id, $plan_id ] = $this->make_virtual_product_on_plan();
			$product                  = wc_get_product( $product_id );
			$product->set_name( $name );
			$product->save();
			$this->add_on_plan( $product_id, $plan_id );
		}
		wc_clear_notices();

		do_action( 'woocommerce_check_cart_items' );

		$this->assertStringStartsWith( '"Tea & "Honey"" is in your cart', html_entity_decode( wc_get_notices( 'error' )[0]['notice'] ) );
	}

	public function test_the_store_api_check_ignores_arguments_of_other_types(): void {
		do_action( 'woocommerce_store_api_cart_errors', 'not-an-error', 'not-a-cart' );

		$this->assertSame( [], wc_get_notices( 'error' ) );
	}

	/**
	 * Fill the cart.
	 *
	 * @param string $contents A case of the data providers.
	 */
	private function fill_cart( string $contents ): void {
		$cart                     = WC()->cart;
		$one_time_id              = $this->make_priced_product( '20.00' )->get_id();
		[ $product_id, $plan_id ] = $this->make_virtual_product_on_plan( true, 2 );
		$this->make_virtual( $one_time_id );
		switch ( $contents ) {
			case 'one_time':
				$this->add_on_plan( $product_id, $plan_id );
				$cart->add_to_cart( $one_time_id );
				break;
			case 'one_time_first':
				$cart->add_to_cart( $one_time_id );
				$this->add_on_plan( $product_id, $plan_id );
				break;
			case 'same_plan':
				( new ApplicabilityStore() )->set( $one_time_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], true ) );
				$this->add_on_plan( $product_id, $plan_id );
				$this->add_on_plan( $one_time_id, $plan_id );
				break;
			case 'other_plan':
				$this->add_on_plan( $product_id, $plan_id );
				$this->add_on_plan( ...$this->make_virtual_product_on_plan() );
				break;
			case 'two_plans':
				$this->add_on_plan( $product_id, $plan_id );
				$this->add_on_plan( $product_id, $this->get_other_plan_id( $product_id, $plan_id ) );
				break;
			case 'both_ways':
				$this->add_on_plan( $product_id, $plan_id );
				$cart->add_to_cart( $product_id );
				break;
			case 'variations':
				$this->add_two_variations( $plan_id );
				break;
			case 'quantity':
				$this->add_on_plan( $product_id, $plan_id, 3 );
				break;
			case 'two_lines':
				$this->add_on_plan( $product_id, $plan_id, 1, [ 'engraving' => 'A' ] );
				$this->add_on_plan( $product_id, $plan_id, 1, [ 'engraving' => 'B' ] );
				$this->assertCount( 2, $cart->get_cart() );
				break;
			case 'no_plan':
				$cart->add_to_cart( $one_time_id );
				$cart->add_to_cart( $product_id );
				break;
			case 'bundle':
				require_once dirname( __DIR__ ) . '/Compatibility/container-plugin-functions.php';
				[ $subscription_only ] = $this->make_virtual_product_on_plan( false );
				$container_key         = (string) $cart->add_to_cart( $one_time_id );
				$cart->add_to_cart(
					$subscription_only,
					1,
					0,
					[],
					[
						'bundled_by'      => $container_key,
						'bundled_item_id' => 1,
						'stamp'           => [ 1 => [] ],
					]
				);
				$this->assertCount( 2, $cart->get_cart() );
				break;
		}
	}

	/**
	 * Add a product on a plan.
	 *
	 * @param int                  $product_id Product id.
	 * @param int                  $plan_id    Plan id.
	 * @param int                  $quantity   Quantity.
	 * @param array<string, mixed> $data       Other cart item data.
	 */
	private function add_on_plan( int $product_id, int $plan_id, int $quantity = 1, array $data = [] ): void {
		WC()->cart->add_to_cart( $product_id, $quantity, 0, [], [ CartItemPlan::SELLING_PLAN_ID_KEY => $plan_id ] + $data );
	}

	/**
	 * Add two variations of one product on the same plan.
	 *
	 * @param int $plan_id Plan id.
	 */
	private function add_two_variations( int $plan_id ): void {
		[ $parent_id, $variation_id ] = $this->make_variable_product();
		$second                       = new \WC_Product_Variation();
		$second->set_parent_id( $parent_id );
		$second->set_regular_price( '30.00' );
		$second_id = $second->save();
		$parent    = wc_get_product( $parent_id );
		$parent->set_name( 'Coffee Box' );
		$parent->save();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, [ $plan_id ], true ) );
		foreach ( [ $variation_id, $second_id ] as $id ) {
			$this->make_virtual( $id );
			WC()->cart->add_to_cart( $parent_id, 1, $id, [], [ CartItemPlan::SELLING_PLAN_ID_KEY => $plan_id ] );
		}
	}

	/**
	 * Create a virtual product on plans.
	 *
	 * @param bool $allow_one_time Whether it also sells one-time.
	 * @param int  $plan_count     Number of plans.
	 * @return array{0: int, 1: int} Product id, first plan id.
	 */
	private function make_virtual_product_on_plan( bool $allow_one_time = true, int $plan_count = 1 ): array {
		$ids = $this->make_product_on_plan( $allow_one_time, $plan_count );
		$this->make_virtual( $ids[0] );

		return $ids;
	}

	/**
	 * The product's plan that is not the given one.
	 *
	 * @param int $product_id Product id.
	 * @param int $plan_id    Plan id.
	 */
	private function get_other_plan_id( int $product_id, int $plan_id ): int {
		$plan_ids = ( new ApplicabilityStore() )->get( $product_id )->get_plan_ids();

		return (int) current( array_diff( $plan_ids, [ $plan_id ] ) );
	}

	/**
	 * The messages of this check in a Store API cart, which has typographic quotation marks.
	 *
	 * @param array<string, mixed> $cart Cart data.
	 * @return string[]
	 */
	private static function get_cart_errors( array $cart ): array {
		$messages = [];
		foreach ( json_decode( (string) wp_json_encode( $cart['errors'] ), true ) as $error ) {
			if ( self::CODE === $error['code'] ) {
				$messages[] = str_replace( [ '“', '”' ], '"', self::as_text( $error['message'] ) );
			}
		}

		return $messages;
	}
}
