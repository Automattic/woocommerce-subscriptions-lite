<?php
/**
 * Integration tests for the cart item plan price: a product object given a plan reads the plan's
 * price through WooCommerce's price filters.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlanPrice;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlanPrice
 */
final class CartItemPlanPriceTest extends LiteIntegrationTestCase {

	public function test_a_variation_with_a_plan_reads_the_plan_price(): void {
		[ , $variation_id ] = $this->make_variable_product();
		$variation          = wc_get_product( $variation_id );
		$this->assertInstanceOf( WC_Product::class, $variation );
		$prices = new CartItemPlanPrice();
		$prices->register();

		$prices->set_terms( $variation, PricingTerms::from_plan( $this->make_policy_plan( 'percentage', 10 ) ) );

		$this->assertEqualsWithDelta( 27.0, (float) $variation->get_price(), 0.0001 );
	}

	public function test_a_non_numeric_price_is_returned_as_is(): void {
		$product = $this->make_priced_product( '20.00' );
		$prices  = new CartItemPlanPrice();
		$prices->set_terms( $product, PricingTerms::from_plan( $this->make_policy_plan( 'percentage', 10 ) ) );

		$this->assertSame( '', $prices->get_price( '', $product ) );
	}
}
