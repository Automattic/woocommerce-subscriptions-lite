<?php
/**
 * PlanPriceFilter - a product object's price on a plan.
 *
 * It applies a plan's price to the product objects it was given: cart item products, and the
 * product page clones that `ProductPage\PlanChoicePrices` renders.
 *
 * The plan is applied inside WooCommerce's price filters at priority 99, as Premium does: the
 * plan's unit price on the price the earlier filters produced. A filter that runs after
 * 99 applies to the plan price. The stored price is never changed, so every read, before or
 * after the totals, gives the same price, and a price another plugin sets is the new base.
 *
 * The filter gets only the product, and a cart item keeps its plan id beside its product, not
 * on it. So each caller maps a product object to its plan's calculator here, where it has
 * both. Premium stores the plan on the product object instead; Lite keeps it off the object,
 * which needs no dynamic property and no meta that a save could write.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use SplObjectStorage;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;

defined( 'ABSPATH' ) || exit;

/**
 * The plans of the product objects priced in this request, and the price filter that applies them.
 */
final class PlanPriceFilter {

	/**
	 * The plan's price calculator of each product object. Keyed by the object, as each cart item
	 * or clone has its own, so two objects of one product keep their own plans; holding it keeps
	 * its id from being reused.
	 *
	 * @var SplObjectStorage<WC_Product, PriceCalculator>
	 */
	private $calculators;

	/**
	 * Start with no product objects.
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
	 * Price a product object on a plan.
	 *
	 * @param WC_Product $product The product object.
	 * @param PlanView   $plan    The plan.
	 */
	public function set_plan( WC_Product $product, PlanView $plan ): void {
		$this->calculators[ $product ] = PriceCalculator::for_plan( $plan );
	}

	/**
	 * Price a product object at its own price again.
	 *
	 * @param WC_Product $product The product object.
	 */
	public function remove_plan( WC_Product $product ): void {
		unset( $this->calculators[ $product ] );
	}

	/**
	 * The plan's unit price for a product object on a plan; any other product, and a product
	 * without a price, keeps the filtered price.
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
