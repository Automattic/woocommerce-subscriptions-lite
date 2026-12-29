<?php
/**
 * Integration tests for the recurring carts.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringCart;
use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringCarts;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Support\SubscriptionCart;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use WC_Cache_Helper;
use WC_Cart;
use WC_Shipping_Rate;
use WC_Tax;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringCarts
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringCart
 */
final class RecurringCartsTest extends LiteIntegrationTestCase {

	use SubscriptionCart;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_cart();
	}

	public function tear_down(): void {
		$this->tear_down_cart();
		parent::tear_down();
	}

	/**
	 * The only recurring cart of the current cart.
	 */
	private function get_recurring_cart(): RecurringCart {
		$recurring_carts = RecurringCarts::get_for( WC()->cart );
		$this->assertCount( 1, $recurring_carts );

		return reset( $recurring_carts );
	}

	/**
	 * What a renewal charges for the current cart.
	 */
	private function get_renewal_total(): string {
		return $this->get_recurring_cart()->get_totals()->get_billing_total();
	}

	/**
	 * Count the totals calculations of recurring carts and of any other cart.
	 *
	 * @param array{recurring: int, other: int} $counts Counts, updated by reference.
	 */
	private function count_calculations( array &$counts ): void {
		$counts = [
			'recurring' => 0,
			'other'     => 0,
		];
		add_action(
			'woocommerce_before_calculate_totals',
			static function ( $cart ) use ( &$counts ): void {
				++$counts[ isset( $cart->recurring_cart_key ) ? 'recurring' : 'other' ];
			}
		);
	}

	/**
	 * Everything of the shopper's that a recurring cart could change.
	 *
	 * @return array<string, mixed>
	 */
	private function get_shopper_state(): array {
		$session = [];
		foreach ( [ 'cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'chosen_shipping_methods', 'shipping_method_counts', 'previous_shipping_methods', 'shipping_for_package_0' ] as $key ) {
			$session[ $key ] = WC()->session->get( $key );
		}

		return [
			'cart'     => spl_object_id( WC()->cart ),
			'items'    => array_map(
				static function ( array $cart_item ): array {
					$cart_item['data'] = [ spl_object_id( $cart_item['data'] ), $cart_item['data']->get_price() ];
					return $cart_item;
				},
				WC()->cart->get_cart()
			),
			'totals'   => WC()->cart->get_totals(),
			'fees'     => array_keys( WC()->cart->get_fees() ),
			'coupons'  => WC()->cart->get_applied_coupons(),
			'shipping' => WC()->cart->get_shipping_methods(),
			'packages' => WC()->shipping()->get_packages(),
			'session'  => $session,
		];
	}

	public function test_a_cart_without_a_subscription_has_none_and_is_calculated_once(): void {
		$counts = [];
		$this->count_calculations( $counts );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), null );

		$this->assertSame( [], RecurringCarts::get_for( WC()->cart ) );
		$this->assertSame( 0, $counts['recurring'] );
	}

	public function test_a_subscription_has_one_listed_by_its_schedule(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan( 'month', 3 ) );
		$recurring_carts = RecurringCarts::get_for( WC()->cart );

		$this->assertSame( [ '3_month' ], array_keys( $recurring_carts ) );
		$this->assertSame( '3_month', $recurring_carts['3_month']->get_cart()->recurring_cart_key );
		$this->assertSame( 3, $recurring_carts['3_month']->get_billing_terms()->get_interval() );
		$this->assertFalse( isset( WC()->cart->recurring_cart_key ) );
	}

	public function test_a_fixed_length_plan_has_its_limit_in_the_schedule(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan( 'month', 1, 12 ) );

		$this->assertSame( [ '1_month_12' ], array_keys( RecurringCarts::get_for( WC()->cart ) ) );
	}

	public function test_a_cart_with_a_subscription_and_another_product_has_none(): void {
		$counts = [];
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$this->assertCount( 1, RecurringCarts::get_for( WC()->cart ) );
		$this->count_calculations( $counts );
		$this->add_to_cart( $this->make_priced_product( '7.00' )->get_id(), null );

		$this->assertSame( [], RecurringCarts::get_for( WC()->cart ) );
		$this->assertSame( 0, $counts['recurring'] );
	}

	public function test_a_product_on_two_plans_has_none(): void {
		$first      = $this->make_plan();
		$second     = $this->make_plan( 'year' );
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$this->add_to_cart( $product_id, $first );
		$this->add_to_cart( $product_id, $second );

		$this->assertCount( 2, WC()->cart->get_cart() );
		$this->assertSame( [], RecurringCarts::get_for( WC()->cart ) );
	}

	public function test_several_lines_of_one_subscription_share_one(): void {
		$plan       = $this->make_plan();
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$this->add_to_cart( $product_id, $plan );
		add_filter(
			'woocommerce_add_cart_item_data',
			static function ( $cart_item_data ) {
				$cart_item_data['engraving'] = 'Ada';
				return $cart_item_data;
			}
		);
		$this->add_to_cart( $product_id, $plan, 2 );

		$this->assertCount( 2, WC()->cart->get_cart() );
		$this->assertSame( '60.00', $this->get_renewal_total() );
	}

	public function test_it_is_built_once_when_the_cart_is_calculated(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$counts = [];
		$this->count_calculations( $counts );
		WC()->cart->calculate_totals();

		$this->assertSame( $this->get_recurring_cart(), $this->get_recurring_cart() );
		$this->assertSame(
			[
				'recurring' => 1,
				'other'     => 1,
			],
			$counts
		);
	}

	public function test_the_plan_discount_applies_once(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_policy_plan( 'percentage', 10.0 ), 2 );

		$this->assertSame( '36.00', $this->get_renewal_total() );
		$this->set_renewal_price( '30.00' );
		WC()->cart->calculate_totals();

		$this->assertSame( '54.00', $this->get_renewal_total(), 'The plan discounts the price set for the renewal, once.' );
		$this->assertSame( 36.0, (float) WC()->cart->get_total( 'edit' ) );
	}

	public function test_an_extension_can_change_only_the_renewal_and_the_shopper_cart_stays(): void {
		$this->enable_taxes();
		$this->add_flat_rate( '5' );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan(), 2 );
		$this->apply_coupon( '10' );
		$before = $this->get_shopper_state();
		$this->assertSame( 45.1, (float) WC()->cart->get_total( 'edit' ), '36 + 5 with 10% tax.' );

		$this->set_renewal_price( '30.00' );
		$this->set_renewal_shipping_cost( '3' );
		add_filter(
			'woocommerce_cart_totals_get_item_tax_rates',
			static function ( $rates, $item, $cart ) {
				return isset( $cart->recurring_cart_key ) ? [] : $rates;
			},
			10,
			3
		);
		add_action(
			'woocommerce_cart_calculate_fees',
			static function ( $cart ): void {
				if ( isset( $cart->recurring_cart_key ) ) {
					$cart->add_fee( 'Renewal fee', 4 );
				}
			}
		);
		WC()->cart->calculate_totals();

		$this->assertSame( '57.00', $this->get_renewal_total(), '54 + 3, without tax or the fee.' );
		$this->assertSame( '6.00', $this->get_recurring_cart()->get_totals()->get_discount_total() );
		$this->assertEquals( $before, $this->get_shopper_state() );
	}

	public function test_a_gift_card_and_a_fee_of_the_cart_do_not_change_it(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		add_filter( 'woocommerce_calculated_total', '__return_zero' );
		add_action(
			'woocommerce_cart_calculate_fees',
			static function ( $cart ): void {
				$cart->add_fee( 'Gift wrap', 2 );
			}
		);
		WC()->cart->calculate_totals();

		$this->assertSame( 0.0, (float) WC()->cart->get_total( 'edit' ) );
		$this->assertSame( '20.00', $this->get_renewal_total() );
	}

	/**
	 * Which cart a plugin recalculates while the recurring cart is calculated.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function provide_recalculated_carts(): array {
		return [
			'the current cart'                   => [ false ],
			'the shopper cart, held by a plugin' => [ true ],
		];
	}

	/**
	 * @dataProvider provide_recalculated_carts
	 *
	 * @param bool $is_held Whether the plugin holds the shopper's cart instead of reading WC()->cart.
	 */
	public function test_a_plugin_that_recalculates_a_cart_meanwhile_starts_no_loop( bool $is_held ): void {
		$this->add_flat_rate( '5' );
		$this->set_renewal_shipping_cost( '3' );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$before       = $this->get_shopper_state();
		$shopper_cart = WC()->cart;
		$nested       = 0;
		add_action(
			'woocommerce_after_calculate_totals',
			static function ( $cart ) use ( $shopper_cart, $is_held, &$nested ): void {
				if ( isset( $cart->recurring_cart_key ) && $nested < 1 ) {
					++$nested;
					( $is_held ? $shopper_cart : WC()->cart )->calculate_totals();
				}
			}
		);
		$counts = [];
		$this->count_calculations( $counts );
		WC()->cart->calculate_totals();

		$this->assertSame( 1, $nested );
		$this->assertSame(
			[
				'recurring' => $is_held ? 1 : 2,
				'other'     => $is_held ? 2 : 1,
			],
			$counts
		);
		$this->assertSame( '23.00', $this->get_renewal_total() );
		$this->assertEquals( $before, $this->get_shopper_state() );
	}

	public function test_a_renewal_ships_with_the_chosen_method(): void {
		$this->add_flat_rate( '5' );
		$chosen = $this->add_flat_rate( '9' );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$this->choose_shipping_method( $chosen );

		$this->assertSame( '29.00', $this->get_renewal_total() );
	}

	public function test_a_renewal_with_other_rates_keeps_the_chosen_method_while_it_is_offered(): void {
		$default = $this->add_flat_rate( '5' );
		$chosen  = $this->add_flat_rate( '9' );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$this->choose_shipping_method( $chosen );
		$removed = '';
		add_filter(
			'woocommerce_package_rates',
			static function ( $rates, $package ) use ( &$removed ) {
				if ( isset( $package['recurring_cart_key'] ) ) {
					$rates['renewal'] = new WC_Shipping_Rate( 'renewal', 'Renewal', '1', [], 'renewal' );
					unset( $rates[ $removed ] );
				}
				return $rates;
			},
			10,
			2
		);

		WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->cart->calculate_totals();
		$this->assertSame( '29.00', $this->get_renewal_total() );

		$removed = $chosen;
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->cart->calculate_totals();
		$this->assertSame( '25.00', $this->get_renewal_total(), 'WooCommerce\'s default when the method is not offered.' );
		$this->assertSame( [ $chosen ], WC()->session->get( 'chosen_shipping_methods' ) );
		$this->assertNotSame( $default, $chosen );
	}

	public function test_free_shipping_by_amount_is_checked_against_the_recurring_cart(): void {
		$free = $this->add_shipping_method(
			'free_shipping',
			[
				'title'      => 'Free',
				'requires'   => 'min_amount',
				'min_amount' => '50',
			]
		);
		$this->add_flat_rate( '5' );
		$offered = [];
		add_filter(
			'woocommerce_package_rates',
			static function ( $rates, $package ) use ( &$offered, $free ) {
				$offered[ isset( $package['recurring_cart_key'] ) ? 'renewal' : 'first' ] = isset( $rates[ $free ] );
				return $rates;
			},
			10,
			2
		);
		$this->set_renewal_price( '60.00' );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		WC()->cart->calculate_totals();

		$this->assertSame(
			[
				'first'   => false,
				'renewal' => true,
			],
			$offered
		);
		$this->assertSame( '65.00', $this->get_renewal_total(), 'The chosen flat rate is still offered.' );
	}

	/**
	 * Add a tax rate for one country, 10% everywhere else having been set before.
	 *
	 * @param string $country Country code.
	 * @param string $rate    Percentage.
	 */
	private function add_country_tax( string $country, string $rate ): void {
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => $country,
				'tax_rate_state'    => '',
				'tax_rate'          => $rate,
				'tax_rate_name'     => $country,
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			]
		);
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	public function test_store_pickup_is_taxed_at_the_store_address(): void {
		update_option( 'woocommerce_default_country', 'US:CA' );
		$this->enable_taxes();
		$this->add_country_tax( 'US', '25.0000' );
		$this->add_flat_rate( '5' );
		$pickup = $this->add_shipping_method( 'local_pickup', [ 'title' => 'Pickup' ] );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$this->assertSame( '27.50', $this->get_renewal_total(), 'Shipped to London at 10%.' );
		$this->choose_shipping_method( $pickup );

		$this->assertSame( 25.0, (float) WC()->cart->get_total( 'edit' ) );
		$this->assertSame( '25.00', $this->get_renewal_total() );
	}

	public function test_a_pickup_location_is_taxed_at_its_address(): void {
		$this->enable_taxes();
		$this->add_country_tax( 'DE', '25.0000' );
		$this->add_flat_rate( '5' );
		$checkout_page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/checkout /-->',
			]
		);
		update_option( 'woocommerce_checkout_page_id', $checkout_page );
		update_option(
			'woocommerce_pickup_location_settings',
			[
				'enabled'    => 'yes',
				'title'      => 'Pickup',
				'tax_status' => 'none',
				'cost'       => '',
			]
		);
		update_option(
			'pickup_location_pickup_locations',
			[
				[
					'name'    => 'Berlin',
					'address' => [
						'address_1' => 'Unter den Linden 1',
						'city'      => 'Berlin',
						'state'     => 'DE-BE',
						'postcode'  => '10117',
						'country'   => 'DE',
					],
					'details' => '',
					'enabled' => true,
				],
			]
		);
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$this->choose_shipping_method( 'pickup_location:0' );

		$this->assertSame( 25.0, (float) WC()->cart->get_total( 'edit' ) );
		$this->assertSame( '25.00', $this->get_renewal_total() );
	}

	public function test_an_emptied_or_changed_cart_does_not_keep_the_old_one(): void {
		$plan = $this->make_plan();
		$key  = $this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $plan );
		$this->assertSame( '20.00', $this->get_renewal_total() );

		WC()->cart->set_quantity( $key, 3, false );
		$this->assertSame( '60.00', $this->get_renewal_total(), 'Changed without calculating the totals.' );

		WC()->cart->empty_cart();
		$this->assertSame( [], RecurringCarts::get_for( WC()->cart ) );

		$this->add_to_cart( $this->make_priced_product( '7.00' )->get_id(), $plan );
		$this->assertSame( '7.00', $this->get_renewal_total() );
	}

	/**
	 * Replace the current cart with one loaded from the session, as a new request does.
	 */
	private function load_cart_from_session(): void {
		WC()->shipping()->packages = [];
		WC()->cart                 = new WC_Cart();
		WC()->cart->get_cart_from_session();
	}

	public function test_totals_loaded_from_the_session_are_enough(): void {
		$this->add_flat_rate( '5' );
		$chosen = $this->add_flat_rate( '9' );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_policy_plan( 'percentage', 10.0 ) );
		$this->choose_shipping_method( $chosen );
		$counts = [];
		$this->count_calculations( $counts );
		$this->load_cart_from_session();
		$before = $this->get_shopper_state();
		$this->assertSame( 0, $counts['other'], 'WooCommerce does not recalculate them.' );

		$this->assertSame( '27.00', $this->get_renewal_total() );
		$this->assertSame(
			[
				'recurring' => 1,
				'other'     => 0,
			],
			$counts
		);
		$this->assertEquals( $before, $this->get_shopper_state() );
	}

	public function test_a_cart_never_calculated_is_still_calculated_when_it_loads(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		WC()->session->set( 'cart_totals', null );
		$total = '';
		add_action(
			'woocommerce_cart_loaded_from_session',
			static function ( $cart ) use ( &$total ): void {
				$recurring_carts = RecurringCarts::get_for( $cart );
				$total           = reset( $recurring_carts )->get_totals()->get_billing_total();
			}
		);
		$this->load_cart_from_session();

		$this->assertSame( '20.00', $total );
		$this->assertSame( 20.0, (float) WC()->cart->get_total( 'edit' ) );
	}

	public function test_an_error_in_a_plugin_s_hook_is_thrown_and_the_shopper_s_state_is_put_back(): void {
		$this->add_flat_rate( '5' );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );
		$before = $this->get_shopper_state();
		$fails  = true;
		add_action(
			'woocommerce_after_calculate_totals',
			static function ( $cart ) use ( &$fails ): void {
				if ( $fails && isset( $cart->recurring_cart_key ) ) {
					throw new Exception( 'The tax service is down.' );
				}
			}
		);

		try {
			WC()->cart->calculate_totals();
			$this->fail( 'The error is not hidden.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'The tax service is down.', $e->getMessage() );
		}
		$this->assertEquals( $before, $this->get_shopper_state() );

		$fails = false;
		$this->assertSame( '25.00', $this->get_renewal_total() );
	}

	public function test_the_dates_count_from_now_by_the_billing_rules(): void {
		$plan   = $this->make_plan( 'month', 1, 12 );
		$terms  = BillingTerms::from_plan( $plan );
		$utc    = new DateTimeZone( 'UTC' );
		$before = new DateTimeImmutable( 'now', $utc );
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $plan );
		$recurring_cart = $this->get_recurring_cart();
		$after          = new DateTimeImmutable( 'now', $utc );

		$this->assertGreaterThanOrEqual( $terms->get_first_renewal_from( $before ), $recurring_cart->get_first_renewal() );
		$this->assertLessThanOrEqual( $terms->get_first_renewal_from( $after ), $recurring_cart->get_first_renewal() );
		$this->assertGreaterThanOrEqual( $terms->get_last_payment_from( $before ), $recurring_cart->get_last_payment() );
		$this->assertLessThanOrEqual( $terms->get_last_payment_from( $after ), $recurring_cart->get_last_payment() );
	}

	public function test_an_open_ended_plan_has_no_last_payment(): void {
		$this->add_to_cart( $this->make_priced_product( '20.00' )->get_id(), $this->make_plan() );

		$this->assertNull( $this->get_recurring_cart()->get_last_payment() );
	}
}
