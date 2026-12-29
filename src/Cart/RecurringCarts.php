<?php
/**
 * RecurringCarts - works out what the subscription in the cart renews for, and when.
 *
 * After the shopper's cart is calculated, a clone of it is marked with `recurring_cart_key` and
 * calculated by WooCommerce too, so the price, tax and shipping hooks of other plugins run for the
 * renewal and can tell it from the first order. While that runs `WC()->cart` is the clone, so
 * WooCommerce checks coupons, free shipping and local pickup against it, and a plugin that changes
 * the current cart does not reach the shopper's. Everything the calculation touches outside the
 * clone is put back.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use DateTimeImmutable;
use DateTimeZone;
use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the recurring carts of the shopper's cart and gives them to readers.
 */
final class RecurringCarts {

	/**
	 * Session values WooCommerce keeps for each shipping package, by package key.
	 */
	private const PACKAGE_SESSION_KEYS = [ 'chosen_shipping_methods', 'shipping_method_counts', 'previous_shipping_methods' ];

	/**
	 * Session values of the cart. Calculating the clone makes WooCommerce save the shopper's cart
	 * again, which would store empty totals for a cart that has not been calculated yet.
	 */
	private const CART_SESSION_KEYS = [ 'cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'removed_cart_contents' ];

	/**
	 * The last recurring carts built, by schedule key.
	 *
	 * @var array<string, RecurringCart>
	 */
	private static $recurring_carts = [];

	/**
	 * The cart they were built from.
	 *
	 * @var WC_Cart|null
	 */
	private static $source_cart = null;

	/**
	 * The state that cart was in ({@see self::get_state()}).
	 *
	 * @var string
	 */
	private static $source_state = '';

	/**
	 * The recurring cart being calculated and the cart it is a clone of; null when none is.
	 *
	 * @var array{recurring_cart: WC_Cart, source_cart: WC_Cart}|null
	 */
	private static $calculation = null;

	/**
	 * Wire the hooks. Called once from the Lite bootstrap. The carts are built after other plugins
	 * are done with the totals and before WooCommerce saves the session at 1000. Packages are
	 * marked last, after a plugin has split them.
	 */
	public static function register(): void {
		add_action( 'woocommerce_after_calculate_totals', [ self::class, 'build_after_totals' ], 999 );
		add_filter( 'woocommerce_cart_shipping_packages', [ self::class, 'mark_shipping_packages' ], PHP_INT_MAX );
		add_filter( 'woocommerce_shipping_chosen_method', [ self::class, 'keep_chosen_shipping_method' ], 10, 3 );
	}

	/**
	 * The recurring carts of a cart as it is now, by schedule key; empty when it does not hold a
	 * subscription on its own. They are built here when the last ones are not of this cart, as
	 * when its totals came from the session or it changed since.
	 *
	 * @param WC_Cart $cart The shopper's cart.
	 * @return array<string, RecurringCart>
	 */
	public static function get_for( WC_Cart $cart ): array {
		if ( null !== self::$calculation || isset( $cart->recurring_cart_key ) || ! SubscriptionAloneValidation::is_subscription_alone( $cart ) ) {
			return [];
		}
		if ( self::$source_cart !== $cart || self::get_state( $cart ) !== self::$source_state ) {
			self::build( $cart );
		}

		return self::$recurring_carts;
	}

	/**
	 * Build the recurring carts once the shopper's cart is calculated. While a recurring cart is
	 * being calculated nothing is built, so a plugin that recalculates a cart cannot start a loop.
	 *
	 * The argument is untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $cart The calculated cart.
	 */
	public static function build_after_totals( $cart ): void {
		if ( null !== self::$calculation || ! $cart instanceof WC_Cart || WC()->cart !== $cart ) {
			return;
		}

		self::forget();
		if ( SubscriptionAloneValidation::is_subscription_alone( $cart ) ) {
			self::build( $cart );
		}
	}

	/**
	 * Mark the recurring cart's shipping packages and give them their own keys, so WooCommerce
	 * keeps its stored rates for the shopper's packages.
	 *
	 * The argument is untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $packages Shipping packages.
	 * @return mixed
	 */
	public static function mark_shipping_packages( $packages ) {
		if ( null === self::$calculation || ! is_array( $packages ) ) {
			return $packages;
		}

		$recurring_cart_key = self::$calculation['recurring_cart']->recurring_cart_key;
		$marked             = [];
		foreach ( $packages as $index => $package ) {
			if ( ! is_array( $package ) || self::is_package_of( $package, self::$calculation['source_cart'] ) ) {
				$marked[ $index ] = $package;
				continue;
			}
			$package['recurring_cart_key']                                  = $recurring_cart_key;
			$marked[ self::get_package_key( $recurring_cart_key, $index ) ] = $package;
		}

		return $marked;
	}

	/**
	 * Ship the renewal with the method chosen for the first order while its package offers it.
	 * WooCommerce would pick its default when the renewal's rates differ from the first order's.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $default_method Method WooCommerce picked.
	 * @param mixed $rates          Rates of the package, by rate id.
	 * @param mixed $chosen_method  Method chosen before.
	 * @return mixed
	 */
	public static function keep_chosen_shipping_method( $default_method, $rates = [], $chosen_method = '' ) {
		if ( null === self::$calculation || ! is_array( $rates ) || ! is_string( $chosen_method ) || ! isset( $rates[ $chosen_method ] ) ) {
			return $default_method;
		}

		return $chosen_method;
	}

	/**
	 * Build the recurring cart of a cart that holds one subscription on its own. A cart without
	 * readable billing terms gets none; checkout refuses it.
	 *
	 * @param WC_Cart $cart The shopper's cart.
	 */
	private static function build( WC_Cart $cart ): void {
		self::forget();

		$billing_terms = self::get_billing_terms( $cart );
		if ( null === $billing_terms ) {
			return;
		}

		// Read before the calculation: if a plugin changes the shopper's cart during it, the
		// recurring cart does not match and is built again for the next reader.
		$state          = self::get_state( $cart );
		$key            = self::get_schedule_key( $billing_terms );
		$recurring_cart = self::calculate( $cart, $key );

		self::$recurring_carts = [ $key => new RecurringCart( $recurring_cart, $billing_terms, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ) ];
		self::$source_cart     = $cart;
		self::$source_state    = $state;
	}

	/**
	 * Drop the recurring carts built before.
	 */
	private static function forget(): void {
		self::$recurring_carts = [];
		self::$source_cart     = null;
		self::$source_state    = '';
	}

	/**
	 * Clone a cart and calculate the clone as a recurring cart. An error thrown by another
	 * plugin's hook is not caught, as in any totals calculation: WooCommerce stops the checkout.
	 *
	 * @param WC_Cart $cart               The shopper's cart.
	 * @param string  $recurring_cart_key Schedule key.
	 * @return WC_Cart The calculated clone.
	 */
	private static function calculate( WC_Cart $cart, string $recurring_cart_key ): WC_Cart {
		$recurring_cart                     = clone $cart;
		$recurring_cart->recurring_cart_key = $recurring_cart_key;
		foreach ( $recurring_cart->cart_contents as $cart_item_key => $cart_item ) {
			// Its own product, so a price set for the renewal does not reach the shopper's cart.
			$recurring_cart->cart_contents[ $cart_item_key ]['data'] = clone $cart_item['data'];
		}

		$current_cart = WC()->cart;
		$packages     = WC()->shipping()->packages;
		$session      = [];
		foreach ( array_merge( self::PACKAGE_SESSION_KEYS, self::CART_SESSION_KEYS ) as $session_key ) {
			$session[ $session_key ] = WC()->session->get( $session_key );
		}

		self::$calculation = [
			'recurring_cart' => $recurring_cart,
			'source_cart'    => $cart,
		];
		try {
			WC()->cart = $recurring_cart;
			self::copy_package_session( $recurring_cart_key );
			$recurring_cart->calculate_totals();
		} finally {
			WC()->cart                 = $current_cart;
			WC()->shipping()->packages = $packages;
			foreach ( $session as $session_key => $value ) {
				WC()->session->set( $session_key, $value );
			}
			self::$calculation = null;
		}

		return $recurring_cart;
	}

	/**
	 * Give the recurring cart's packages what the session holds for the shopper's packages, so
	 * they use the chosen method. They go first: WooCommerce reads the pickup location that sets
	 * the tax address from the first chosen method.
	 *
	 * @param string $recurring_cart_key Schedule key.
	 */
	private static function copy_package_session( string $recurring_cart_key ): void {
		foreach ( self::PACKAGE_SESSION_KEYS as $session_key ) {
			$values = WC()->session->get( $session_key );
			if ( ! is_array( $values ) ) {
				continue;
			}
			$copies = [];
			foreach ( $values as $index => $value ) {
				$copies[ self::get_package_key( $recurring_cart_key, $index ) ] = $value;
			}
			WC()->session->set( $session_key, $copies + $values );
		}
	}

	/**
	 * Key of a recurring cart's shipping package.
	 *
	 * @param string     $recurring_cart_key Schedule key.
	 * @param int|string $index              Key of the package in the shopper's cart.
	 */
	private static function get_package_key( string $recurring_cart_key, $index ): string {
		return $recurring_cart_key . '_' . $index;
	}

	/**
	 * Whether a shipping package holds a product of a cart. The filter does not say which cart a
	 * package is for, but each cart has its own product objects.
	 *
	 * @param array<string, mixed> $package_data Shipping package.
	 * @param WC_Cart              $cart         Cart.
	 */
	private static function is_package_of( array $package_data, WC_Cart $cart ): bool {
		$products = array_column( $cart->cart_contents, 'data' );
		foreach ( (array) ( $package_data['contents'] ?? [] ) as $cart_item ) {
			if ( in_array( $cart_item['data'] ?? null, $products, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Billing terms of the cart's subscription. Several lines of it share the first line's terms,
	 * as the subscription does.
	 *
	 * @param WC_Cart $cart A cart that holds a subscription on its own.
	 */
	private static function get_billing_terms( WC_Cart $cart ): ?BillingTerms {
		foreach ( $cart->get_cart() as $cart_item ) {
			$plan_snapshot = PlanSnapshot::from_cart_item( $cart_item );

			return null === $plan_snapshot ? null : $plan_snapshot->get_billing_terms();
		}

		return null;
	}

	/**
	 * Key of a billing schedule: `1_month`, or `1_month_12` with a limit of 12 payments.
	 *
	 * @param BillingTerms $billing_terms Billing terms.
	 */
	private static function get_schedule_key( BillingTerms $billing_terms ): string {
		$key        = $billing_terms->get_interval() . '_' . $billing_terms->get_period();
		$max_cycles = $billing_terms->get_max_cycles();

		return null === $max_cycles ? $key : $key . '_' . $max_cycles;
	}

	/**
	 * Hash of a cart's items, coupons and totals. Unlike `WC_Cart::get_cart_hash()` it covers the
	 * coupons and every total, and no plugin filters it.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	private static function get_state( WC_Cart $cart ): string {
		$items = array_map(
			static function ( array $cart_item ): array {
				unset( $cart_item['data'] );
				return $cart_item;
			},
			$cart->get_cart()
		);

		return md5( (string) wp_json_encode( [ $items, $cart->get_applied_coupons(), $cart->get_totals() ] ) );
	}
}
