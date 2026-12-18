<?php
/**
 * Integration tests for the add-to-cart button in lists and in the product form.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Package;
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

	public function test_the_button_of_a_product_sold_only_on_several_plans_opens_its_page(): void {
		$this->make_plan();
		$this->make_plan( 'week' );
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->assertSame( 'Select plan', $product->add_to_cart_text() );
		$this->assertSame( 'Select plan for &ldquo;Coffee Box&rdquo;', $product->add_to_cart_description() );
		$this->assertSame( $product->get_permalink(), $product->add_to_cart_url() );
		$this->assertFalse( $product->supports( 'ajax_add_to_cart' ) );
		$this->assertTrue( $product->has_options(), 'Block buttons and grouped products link to the page.' );
	}

	public function test_the_button_of_a_product_sold_only_on_one_plan_adds_it_on_that_plan(): void {
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->assertSame( 'Sign up', $product->add_to_cart_text() );
		$this->assertSame( 'Sign up: &ldquo;Coffee Box&rdquo;', $product->add_to_cart_description() );
		$this->assertStringContainsString( 'add-to-cart=' . $product->get_id(), $product->add_to_cart_url() );
		$this->assertTrue( $product->supports( 'ajax_add_to_cart' ) );
		$this->assertFalse( $product->has_options() );
	}

	public function test_the_button_of_a_one_plan_product_on_its_own_page_adds_it(): void {
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->go_to( $product->get_permalink() );

		$this->assertSame( 'Sign up', $product->add_to_cart_text() );
		$this->assertStringContainsString( 'add-to-cart=' . $product->get_id(), $product->add_to_cart_url() );
		$this->assertFalse( $product->has_options() );
	}

	public function test_a_one_plan_product_a_container_renders_leads_to_its_page(): void {
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );

		ContainerProducts::open_item_render();
		$text        = $product->add_to_cart_text();
		$has_options = $product->has_options();
		ContainerProducts::close_item_render();

		$this->assertSame( 'Select plan', $text );
		$this->assertTrue( $has_options, 'The grouped form offers no quantity for it.' );
	}

	public function test_a_failed_plans_read_leads_to_the_product_page_and_logs_once(): void {
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );

		$this->assertSame( 'Select plan', $product->add_to_cart_text() );
		$this->assertSame( $product->get_permalink(), $product->add_to_cart_url() );
		$this->assertFalse( $product->supports( 'ajax_add_to_cart' ) );
		$this->assertSame( [ Package::EXTENSION_SLUG ], $this->logged_sources_of( 'AddToCartButton: failed to read the plans' ) );
	}

	public function test_a_one_plan_product_s_button_reads_its_plans_once(): void {
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$reads   = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$reads ) {
				if ( is_string( $query ) && 1 === preg_match( self::plan_read(), $query ) ) {
					++$reads;
				}
				return $query;
			}
		);

		$product->add_to_cart_text();
		$product->add_to_cart_description();
		$product->add_to_cart_url();
		$product->supports( 'ajax_add_to_cart' );
		$product->has_options();
		apply_filters( 'woocommerce_loop_add_to_cart_args', [ 'attributes' => [ 'type' => 'submit' ] ], $product );

		$this->assertSame( 1, $reads );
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
		$this->make_plan();
		$this->make_plan( 'week' );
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

		$this->assertSame( 'Sign up: &ldquo;Coffee Box&rdquo;', $submit['attributes']['aria-label'] );
		$this->assertSame( $label, $link['attributes']['aria-label'] );
	}

	public function test_filters_leave_a_value_that_is_not_a_product_alone(): void {
		$this->assertSame( 'Add to cart', apply_filters( 'woocommerce_product_add_to_cart_text', 'Add to cart', null ) );
		$this->assertSame( 'Add to cart', apply_filters( 'woocommerce_product_single_add_to_cart_text', 'Add to cart', null ) );
		$this->assertSame( 'Add to cart', apply_filters( 'woocommerce_product_add_to_cart_description', 'Add to cart', 'not-a-product' ) );
		$this->assertSame( [ 'x' ], apply_filters( 'woocommerce_loop_add_to_cart_args', [ 'x' ], null ) );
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
		$this->make_plan();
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
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false, 'outofstock' );

		$this->assertSame( 'Read more', $product->add_to_cart_text() );
	}

	/**
	 * @testWith [1]
	 *           [2]
	 *
	 * @param int $plan_count Plans the product is sold on.
	 */
	public function test_the_form_of_a_simple_product_sold_only_on_plans_says_sign_up( int $plan_count ): void {
		for ( $i = 0; $i < $plan_count; $i++ ) {
			$this->make_plan();
		}
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->assertSame( 'Sign up', $product->single_add_to_cart_text() );
	}

	public function test_the_form_of_a_variable_product_sold_only_on_plans_says_sign_up(): void {
		$this->make_plan();
		[ $parent_id, $variation_id ] = $this->make_variable_product();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], false ) );

		$this->assertSame( 'Sign up', wc_get_product( $parent_id )->single_add_to_cart_text() );
		$this->assertSame( 'Sign up', wc_get_product( $variation_id )->single_add_to_cart_text() );
	}

	public function test_the_form_keeps_its_text_for_a_product_sold_both_ways_or_without_a_plan(): void {
		$sold_both_ways = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, true );
		$no_plan_left   = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$without_plans  = $this->make_product( ProductApplicability::MODE_DISABLE, false );

		$this->assertSame( 'Add to cart', $no_plan_left->single_add_to_cart_text(), 'Its add is refused.' );

		$this->make_plan();
		$this->assertSame( 'Add to cart', $sold_both_ways->single_add_to_cart_text() );
		$this->assertSame( 'Add to cart', $without_plans->single_add_to_cart_text() );
	}

	public function test_the_form_keeps_its_text_when_the_plans_cannot_be_read(): void {
		$this->make_plan();
		$product = $this->make_product( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );

		$this->assertSame( 'Add to cart', $product->single_add_to_cart_text() );
		$this->assertSame( [ Package::EXTENSION_SLUG ], $this->logged_sources_of( 'AddToCartButton: failed to read the plans' ) );
	}
}
