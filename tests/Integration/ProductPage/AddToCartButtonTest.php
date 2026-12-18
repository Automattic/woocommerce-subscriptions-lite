<?php
/**
 * Integration tests for the add-to-cart button in lists and in the product form.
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
use WC_Product_Variable;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\AddToCartButton
 */
final class AddToCartButtonTest extends LiteIntegrationTestCase {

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
		$this->assertTrue( $product->has_options(), 'Block buttons and grouped products link to the page.' );
	}

	public function test_a_button_on_the_product_s_own_page_scrolls_to_the_form(): void {
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->go_to( $product->get_permalink() );

		$this->assertSame( 'Select plan', $product->add_to_cart_text() );
		$this->assertSame( $product->get_permalink() . '#top', $product->add_to_cart_url() );
		$this->assertFalse( $product->supports( 'ajax_add_to_cart' ) );
		$this->assertFalse( $product->has_options(), 'The form starts valid.' );
	}

	public function test_a_button_on_another_product_s_page_opens_the_product_page(): void {
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->go_to( $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false )->get_permalink() );

		$this->assertTrue( is_product() );
		$this->assertSame( $product->get_permalink(), $product->add_to_cart_url() );
		$this->assertTrue( $product->has_options() );
	}

	public function test_only_the_form_s_submit_button_is_labelled_as_an_add(): void {
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$label   = $product->add_to_cart_description();

		$submit = apply_filters(
			'woocommerce_loop_add_to_cart_args',
			[
				'attributes' => [
					'type'       => 'submit',
					'aria-label' => $label,
				],
			],
			$product
		);
		$link   = apply_filters( 'woocommerce_loop_add_to_cart_args', [ 'attributes' => [ 'aria-label' => $label ] ], $product );

		$this->assertSame( 'Add to cart: &ldquo;Coffee Box&rdquo;', $submit['attributes']['aria-label'] );
		$this->assertSame( $label, $link['attributes']['aria-label'] );
	}

	public function test_filters_leave_a_value_that_is_not_a_product_alone(): void {
		$this->assertSame( 'Add to cart', apply_filters( 'woocommerce_product_add_to_cart_text', 'Add to cart', null ) );
		$this->assertSame( '/?add-to-cart=1', apply_filters( 'woocommerce_product_add_to_cart_url', '/?add-to-cart=1', 'not-a-product' ) );
		$this->assertFalse( apply_filters( 'woocommerce_product_has_options', false, null ) );
		$this->assertTrue( apply_filters( 'woocommerce_product_supports', true, 'ajax_add_to_cart', null ) );
	}

	public function test_a_variable_product_keeps_its_button(): void {
		[ $parent_id ] = $this->make_variable_product();
		// The parent is purchasable once it has its variations' price.
		WC_Product_Variable::sync( $parent_id );
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], false ) );

		$this->assertSame( 'Select options', wc_get_product( $parent_id )->add_to_cart_text() );
	}

	public function test_a_product_without_a_price_keeps_its_button(): void {
		$unpriced = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$unpriced->set_regular_price( '' );
		$unpriced->set_price( '' );

		$this->assertSame( 'Read more', $unpriced->add_to_cart_text(), 'Not purchasable.' );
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
		$this->assertFalse( $product->has_options() );
	}

	public function test_an_out_of_stock_product_keeps_its_button(): void {
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false, 'outofstock' );

		$this->assertSame( 'Read more', $product->add_to_cart_text() );
	}
}
