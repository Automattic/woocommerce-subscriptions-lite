<?php
/**
 * A cart for tests, filled the way the product page fills it.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;

trait FillsCart {

	/**
	 * Start each test from an initialized, empty cart.
	 */
	public function set_up(): void {
		parent::set_up();
		wc_load_cart();
		WC()->cart->empty_cart();
	}

	/**
	 * Clear the cart and the add-to-cart request between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		unset( $_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] );
		parent::tear_down();
	}

	/**
	 * Add a new product, sold on every plan, to the cart.
	 *
	 * @param int|null $plan_id Plan, or null for a one-time purchase.
	 * @param string   $price   Price of the product.
	 */
	private function add_to_cart( ?int $plan_id, string $price = '20.00' ): void {
		$product_id = $this->make_priced_product( $price )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$_POST[ CartPlanHooks::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		WC()->cart->add_to_cart( $product_id );
	}
}
