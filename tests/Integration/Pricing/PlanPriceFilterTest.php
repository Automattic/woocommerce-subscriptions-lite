<?php
/**
 * Integration tests for the plan price filter: a product object given a plan reads the plan's
 * price through WooCommerce's price filters, and every other object keeps its own.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanPriceFilter;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanPriceFilter
 */
final class PlanPriceFilterTest extends LiteIntegrationTestCase {

	/**
	 * The filter under test, registered on the price filters.
	 *
	 * @var PlanPriceFilter
	 */
	private $filter;

	public function set_up(): void {
		parent::set_up();
		$this->filter = new PlanPriceFilter();
		$this->filter->register();
	}

	public function test_a_product_object_with_a_plan_reads_the_plan_price(): void {
		$product = $this->make_priced_product( '20.00' );

		$this->filter->set_plan( $product, $this->make_policy_plan( 'percentage', 10 ) );

		$this->assertEqualsWithDelta( 18.0, (float) $product->get_price(), 0.0001 );
		$other = wc_get_product( $product->get_id() );
		$this->assertInstanceOf( WC_Product::class, $other );
		$this->assertSame( '20.00', $other->get_price(), 'Another object of the same product keeps its own price.' );
	}

	public function test_remove_plan_returns_the_object_to_its_own_price(): void {
		$product = $this->make_priced_product( '20.00' );
		$this->filter->set_plan( $product, $this->make_policy_plan( 'percentage', 10 ) );

		$this->filter->remove_plan( $product );

		$this->assertSame( '20.00', $product->get_price() );
	}

	public function test_a_variation_with_a_plan_reads_the_plan_price(): void {
		[ , $variation_id ] = $this->make_variable_product();
		$variation          = wc_get_product( $variation_id );
		$this->assertInstanceOf( WC_Product::class, $variation );

		$this->filter->set_plan( $variation, $this->make_policy_plan( 'percentage', 10 ) );

		$this->assertEqualsWithDelta( 27.0, (float) $variation->get_price(), 0.0001 );
	}

	public function test_a_non_numeric_price_is_returned_as_is(): void {
		$product = $this->make_priced_product( '20.00' );
		$this->filter->set_plan( $product, $this->make_policy_plan( 'percentage', 10 ) );

		$this->assertSame( '', $this->filter->get_price( '', $product ) );
	}
}
