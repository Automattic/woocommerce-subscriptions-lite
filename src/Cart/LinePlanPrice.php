<?php
/**
 * LinePlanPrice - a cart line product's price on its plan.
 *
 * The plan is applied inside WooCommerce's price filters at priority 99, as Premium does: the
 * plan's unit price on the price the earlier filters produced. A filter that runs after
 * 99 applies to the plan price. The stored price is never changed, so every read, before or
 * after the totals, gives the same price, and a price another plugin sets is the new base.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use SplObjectStorage;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * The plans of the cart line products in this request, and the price filter that applies them.
 */
final class LinePlanPrice {

	/**
	 * The plan's price calculator of each cart line product. Keyed by the object, so two lines of
	 * one product keep their own plans, and holding it keeps its id from being reused.
	 *
	 * @var SplObjectStorage<WC_Product, PriceCalculator>
	 */
	private $calculators;

	/**
	 * Start with no cart line products.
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
	 * Price a cart line product on a plan.
	 *
	 * @param WC_Product $line_product The cart line's product object.
	 * @param PlanView   $plan         The line's plan.
	 */
	public function set_plan( WC_Product $line_product, PlanView $plan ): void {
		$this->calculators[ $line_product ] = PriceCalculator::for_plan( $plan );
	}

	/**
	 * Price a cart line product at its own price again.
	 *
	 * @param WC_Product $line_product The cart line's product object.
	 */
	public function remove_plan( WC_Product $line_product ): void {
		unset( $this->calculators[ $line_product ] );
	}

	/**
	 * The plan's unit price for a cart line product on a plan; any other product, and a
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
