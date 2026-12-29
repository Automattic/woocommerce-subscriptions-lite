<?php
/**
 * SubscriptionCart - the WooCommerce cart of a customer who can check out, for cart and checkout tests.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Support;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use WC_Cache_Helper;
use WC_Cart;
use WC_Coupon;
use WC_Shipping_Zone;

/**
 * Fills and empties the cart, and sets up shipping and coupons.
 */
trait SubscriptionCart {

	/**
	 * The cart before the test, which a test may replace.
	 *
	 * @var WC_Cart
	 */
	private $cart_before;

	/**
	 * Log a customer in with an empty cart and an address in London, paying by a gateway that
	 * can renew.
	 */
	private function set_up_cart(): void {
		if ( did_action( 'wp_loaded' ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		$this->cart_before = WC()->cart;
		$this->cart_before->empty_cart();
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );

		// WooCommerce keeps the fields an earlier test built, with that test's required state.
		WC()->checkout()->checkout_fields = null;
		foreach ( [ 'billing', 'shipping' ] as $type ) {
			foreach ( [ 'country', 'city', 'postcode', 'address_1' ] as $field ) {
				WC()->customer->{"set_{$type}_{$field}"}( self::BILLING_ADDRESS[ $field ] );
			}
		}
	}

	/**
	 * Empty the cart and forget the session, the posted plan and the shipping setup.
	 */
	private function tear_down_cart(): void {
		WC()->cart = $this->cart_before;
		WC()->cart->empty_cart();
		wc_clear_notices();
		WC()->session->forget_session();
		WC()->shipping()->reset_shipping();
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
	}

	/**
	 * Let a product sell on a plan and add it to the cart, on that plan or one-time.
	 *
	 * @param int           $product_id   Product, or the parent of a variation.
	 * @param PlanView|null $plan         Plan, or null to add it one-time.
	 * @param int           $quantity     Quantity.
	 * @param int           $variation_id Variation, or 0.
	 * @return string Cart item key.
	 */
	private function add_to_cart( int $product_id, ?PlanView $plan, int $quantity = 1, int $variation_id = 0 ): string {
		if ( null !== $plan ) {
			( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
			$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan->get_id();
		} else {
			unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		}
		$key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id );
		$this->assertIsString( $key );
		wc_clear_notices();

		return $key;
	}

	/**
	 * Offer a shipping method everywhere.
	 *
	 * @param string                $method_id Method id, such as `flat_rate`.
	 * @param array<string, string> $settings  Method settings.
	 * @return string Its rate id.
	 */
	private function add_shipping_method( string $method_id, array $settings ): string {
		$instance_id = ( new WC_Shipping_Zone( 0 ) )->add_shipping_method( $method_id );
		update_option( "woocommerce_{$method_id}_{$instance_id}_settings", $settings );
		WC_Cache_Helper::get_transient_version( 'shipping', true );

		return $method_id . ':' . $instance_id;
	}

	/**
	 * Offer a taxable flat rate everywhere.
	 *
	 * @param string $cost Cost without tax.
	 * @return string Its rate id.
	 */
	private function add_flat_rate( string $cost ): string {
		return $this->add_shipping_method(
			'flat_rate',
			[
				'title'      => 'Flat rate',
				'tax_status' => 'taxable',
				'cost'       => $cost,
			]
		);
	}

	/**
	 * Choose a shipping method for the only package, as the shopper does.
	 *
	 * @param string $rate_id Rate id.
	 */
	private function choose_shipping_method( string $rate_id ): void {
		WC()->session->set( 'chosen_shipping_methods', [ $rate_id ] );
		WC()->cart->calculate_totals();
		$this->assertSame( [ $rate_id ], WC()->session->get( 'chosen_shipping_methods' ) );
	}

	/**
	 * Apply a percentage coupon to the cart.
	 *
	 * @param string $percent Percentage.
	 */
	private function apply_coupon( string $percent ): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'save' . $percent );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( $percent );
		$coupon->save();
		$this->assertTrue( WC()->cart->apply_coupon( 'save' . $percent ) );
		wc_clear_notices();
	}

	/**
	 * Charge `$renewal_price` for a product only while a recurring cart is calculated, as an
	 * extension does.
	 *
	 * @param string $renewal_price Price before the plan's discount.
	 */
	private function set_renewal_price( string $renewal_price ): void {
		add_action(
			'woocommerce_before_calculate_totals',
			static function ( $cart ) use ( $renewal_price ): void {
				if ( ! isset( $cart->recurring_cart_key ) ) {
					return;
				}
				foreach ( $cart->get_cart() as $cart_item ) {
					$cart_item['data']->set_price( $renewal_price );
				}
			}
		);
	}

	/**
	 * Charge `$cost` for shipping only for a recurring cart's packages, as an extension does.
	 *
	 * @param string $cost Cost without tax.
	 */
	private function set_renewal_shipping_cost( string $cost ): void {
		add_filter(
			'woocommerce_package_rates',
			static function ( $rates, $package ) use ( $cost ) {
				if ( isset( $package['recurring_cart_key'] ) ) {
					foreach ( $rates as $rate ) {
						$rate->cost  = $cost;
						$rate->taxes = [];
					}
				}
				return $rates;
			},
			10,
			2
		);
	}
}
