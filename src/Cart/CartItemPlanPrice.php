<?php
/**
 * CartItemPlanPrice - a cart item's price on its plan.
 *
 * The plan is applied inside WooCommerce's price filters at priority 99, as Premium does: the
 * plan's unit price on the price the earlier filters produced. A filter that runs after
 * 99 applies to the plan price. The stored price is never changed, so every read, before or
 * after the totals, gives the same price, and a price another plugin sets is the new base.
 *
 * The filter gets only the product, and a cart item keeps its plan's terms beside its product,
 * not on it. So {@see CartPlanHooks} maps each cart item's product object to a calculator
 * here, where it has both. Premium stores the plan on the product object instead; Lite keeps
 * it off the object, which needs no dynamic property and no meta that a save could write.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use SplObjectStorage;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;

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
	 * Start with no cart item products.
	 */
	public function __construct() {
		$this->calculators = new SplObjectStorage();
	}

	/**
	 * Apply the plan to the price filters of every product and variation, at priority 99.
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_get_price', [ $this, 'get_price' ], 99, 2 );
		add_filter( 'woocommerce_product_variation_get_price', [ $this, 'get_price' ], 99, 2 );
	}

	/**
	 * Price a cart item's product on its plan's terms.
	 *
	 * @param WC_Product   $product The cart item's product object.
	 * @param PricingTerms $terms   Pricing terms saved on the cart item.
	 */
	public function set_terms( WC_Product $product, PricingTerms $terms ): void {
		$this->calculators[ $product ] = new PriceCalculator( $terms );
	}

	/**
	 * Price a cart item's product at its own price again.
	 *
	 * @param WC_Product $product The cart item's product object.
	 */
	public function remove_terms( WC_Product $product ): void {
		unset( $this->calculators[ $product ] );
	}

	/**
	 * The plan's unit price for a cart item's product on a plan; any other product, and a
	 * product without a price, keeps the filtered price.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $price   The price the earlier filters produced.
	 * @param mixed $product The product whose price is read.
	 * @return mixed
	 */
	public function get_price( $price, $product = null ) {
		if ( ! $product instanceof WC_Product || ! isset( $this->calculators[ $product ] ) || ! is_numeric( $price ) ) {
			return $price;
		}

		return $this->calculators[ $product ]->unit_price( (float) $price );
	}
}
