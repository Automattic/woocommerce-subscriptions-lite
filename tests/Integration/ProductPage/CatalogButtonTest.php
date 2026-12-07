<?php
/**
 * Integration tests for the shop and product grid button.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;
use WC_Product_Simple;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\CatalogButton
 */
final class CatalogButtonTest extends LiteIntegrationTestCase {

	/**
	 * A saved simple product with the given plan settings.
	 *
	 * @param string $mode           Applicability mode.
	 * @param bool   $allow_one_time Whether the product also sells one-time.
	 * @param string $stock_status   Stock status.
	 */
	private function make_product( string $mode, bool $allow_one_time, string $stock_status = 'instock' ): WC_Product {
		$product = new WC_Product_Simple();
		$product->set_name( 'Coffee Box' );
		$product->set_regular_price( '24.00' );
		$product->set_stock_status( $stock_status );
		$product_id = $product->save();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( $mode, [], $allow_one_time ) );

		return wc_get_product( $product_id );
	}

	public function test_the_button_of_a_subscription_only_product_opens_its_page(): void {
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->assertSame( 'Select plan', $product->add_to_cart_text() );
		$this->assertSame( 'Select plan for &ldquo;Coffee Box&rdquo;', $product->add_to_cart_description() );
		$this->assertSame( $product->get_permalink(), $product->add_to_cart_url() );
		$this->assertFalse( $product->supports( 'ajax_add_to_cart' ) );
	}

	/**
	 * @testWith ["inherit_all", true]
	 *           ["disable", true]
	 *           ["disable", false]
	 *
	 * @param string $mode           Applicability mode.
	 * @param bool   $allow_one_time Whether the product also sells one-time.
	 */
	public function test_the_button_of_a_product_sold_one_time_adds_it( string $mode, bool $allow_one_time ): void {
		$this->make_plan();
		$product = $this->make_product( $mode, $allow_one_time );

		$this->assertSame( 'Add to cart', $product->add_to_cart_text() );
		$this->assertStringContainsString( 'add-to-cart=' . $product->get_id(), $product->add_to_cart_url() );
		$this->assertTrue( $product->supports( 'ajax_add_to_cart' ) );
	}

	public function test_an_out_of_stock_product_keeps_its_button(): void {
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false, 'outofstock' );

		$this->assertSame( 'Read more', $product->add_to_cart_text() );
	}
}
