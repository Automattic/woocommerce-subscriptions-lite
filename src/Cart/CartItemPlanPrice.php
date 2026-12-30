<?php
/**
 * CartItemPlanPrice - a cart item's price on its plan.
 *
 * The plan is applied inside WooCommerce's price filters at priority 99, as Premium does: the
 * plan's unit price on the price the earlier filters produced. A filter that runs after
 * 99 applies to the plan price. The stored price is never changed, so every read, before or
 * after the totals, gives the same price, and a price another plugin sets is the new base. The
 * one exception is {@see CartItemPlanPrice::get_one_time_price()}, which reads the price without
 * the plan.
 *
 * The filter gets only the product, and a cart item keeps its plan's terms beside its product,
 * not on it. So this class maps each cart item's product object to a calculator. Premium stores
 * the plan on the product object instead; Lite keeps it off the object, which needs no dynamic
 * property and no meta that a save could write.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use SplObjectStorage;
use WC_Cart;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * The plans of the cart item products in this request, and the price filter that applies them.
 */
final class CartItemPlanPrice {

	/**
	 * The plan's price calculator of each cart item's product. Keyed by the object, as each cart item
	 * has its own, so two cart items of one product keep their own plans; holding it keeps its id
	 * from being reused.
	 *
	 * @var SplObjectStorage<WC_Product, PriceCalculator>
	 */
	private $calculators;

	/**
	 * Whether the price being read is the one-time price ({@see self::get_one_time_price()}).
	 *
	 * @var bool
	 */
	private static $is_one_time_read = false;

	/**
	 * Start with no cart item products.
	 */
	public function __construct() {
		$this->calculators = new SplObjectStorage();
	}

	/**
	 * Wire the hooks. Called once from the Lite bootstrap. A cart item is put on its plan at the
	 * steps Premium uses, after the per-item filters of other plugins, so a price they set is the
	 * base the plan applies to.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_add_to_cart', [ $instance, 'update_added_cart_item_plan' ], 19 );
		add_action( 'woocommerce_cart_loaded_from_session', [ $instance, 'update_cart_plans' ], 5 );
		add_action( 'woocommerce_before_calculate_totals', [ $instance, 'update_cart_plans' ] );
		add_filter( 'woocommerce_product_get_price', [ $instance, 'get_price' ], 99, 2 );
		add_filter( 'woocommerce_product_variation_get_price', [ $instance, 'get_price' ], 99, 2 );
	}

	/**
	 * Put a cart item just added on its plan.
	 *
	 * The argument is untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 */
	public function update_added_cart_item_plan( $cart_item_key ): void {
		$cart = WC()->cart;
		if ( $cart instanceof WC_Cart && is_string( $cart_item_key ) ) {
			$this->update_plan_on_cart_item( $cart->cart_contents[ $cart_item_key ] ?? [] );
		}
	}

	/**
	 * Put every cart item on its plan: when the cart is loaded from the session, which does not
	 * recalculate the totals, and before the totals, which covers updated terms and a cart item
	 * restored after its removal, which has a new product object.
	 *
	 * The argument is untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $cart Cart.
	 */
	public function update_cart_plans( $cart ): void {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart_contents() as $cart_item ) {
			$this->update_plan_on_cart_item( $cart_item );
		}
	}

	/**
	 * Remember the saved terms of a cart item for its product, for {@see self::get_price()} to apply.
	 * Without saved terms the product keeps its own price.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	private function update_plan_on_cart_item( array $cart_item ): void {
		$product = $cart_item['data'] ?? null;
		$terms   = PlanSnapshot::from_cart_item( $cart_item );
		if ( $product instanceof WC_Product && null !== $terms ) {
			$this->calculators[ $product ] = new PriceCalculator( $terms->get_pricing_terms() );
		}
	}

	/**
	 * The current one-time price of a cart item's product, the sale price during a sale: the price
	 * the plan applies to, with the prices of other plugins.
	 *
	 * @param WC_Product $product Cart item's product.
	 */
	public static function get_one_time_price( WC_Product $product ): float {
		self::$is_one_time_read = true;
		try {
			return (float) $product->get_price();
		} finally {
			self::$is_one_time_read = false;
		}
	}

	/**
	 * The plan's unit price for a cart item's product on a plan; any other product, and a
	 * product without a price, keeps the filtered price. So does every read made while
	 * {@see self::get_one_time_price()} runs.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $price   The price the earlier filters produced.
	 * @param mixed $product The product whose price is read.
	 * @return mixed
	 */
	public function get_price( $price, $product = null ) {
		if ( self::$is_one_time_read || ! $product instanceof WC_Product || ! isset( $this->calculators[ $product ] ) || ! is_numeric( $price ) ) {
			return $price;
		}

		return $this->calculators[ $product ]->unit_price( (float) $price );
	}
}
