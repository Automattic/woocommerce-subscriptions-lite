<?php
/**
 * A cart for tests, filled the way the product page fills it.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;

trait FillsCart {

	/**
	 * Start each test from an initialized, empty cart with no notices.
	 */
	public function set_up(): void {
		parent::set_up();
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	/**
	 * Clear the cart, the notices, the session and the add-to-cart request between tests.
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
	 * Add a product to the cart with the selected plan in `$_POST`, as the product form does. The
	 * checks that run only for a customer's request (`woocommerce_add_to_cart_validation`) do not run.
	 *
	 * @param int      $product_id Product.
	 * @param int|null $plan_id    Plan, or null for a one-time purchase.
	 * @return string Cart item key; empty when the add was refused.
	 */
	private function add_to_cart( int $product_id, ?int $plan_id ): string {
		if ( null === $plan_id ) {
			unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		} else {
			$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		}

		return (string) WC()->cart->add_to_cart( $product_id );
	}

	/**
	 * Add a new product, sold on every plan, to the cart.
	 *
	 * @param int|null $plan_id Plan, or null for a one-time purchase.
	 * @param string   $price   Price of the product.
	 * @return string Cart item key.
	 */
	private function add_new_product_to_cart( ?int $plan_id, string $price = '20.00' ): string {
		$product_id = $this->make_priced_product( $price )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		$cart_item_key = $this->add_to_cart( $product_id, $plan_id );
		$this->assertNotSame( '', $cart_item_key, 'The product is in the cart.' );

		return $cart_item_key;
	}
}
