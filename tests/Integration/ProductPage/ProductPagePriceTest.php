<?php
/**
 * Integration tests for the product page price: the price under a simple product's name on its
 * own page, marked for the plan picker, and a subscription-only product's first plan price.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\ProductPagePrice;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\ProductPagePrice
 */
final class ProductPagePriceTest extends LiteIntegrationTestCase {

	/**
	 * A saved simple product with plan settings, read back fresh.
	 *
	 * @param string $mode           Applicability mode.
	 * @param bool   $allow_one_time Whether the product also sells one-time.
	 * @param string $regular_price  Regular price.
	 */
	private function product_on_plans( string $mode, bool $allow_one_time, string $regular_price = '20.00' ): WC_Product {
		$product_id = $this->make_priced_product( $regular_price )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( $mode, [], $allow_one_time ) );

		return wc_get_product( $product_id );
	}

	/**
	 * WooCommerce's price HTML of a product, with the product page filter lifted for the call.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function unmarked_price_html( WC_Product $product ): string {
		remove_all_filters( 'woocommerce_get_price_html', PHP_INT_MAX );
		$html = $product->get_price_html();
		ProductPagePrice::register();

		return $html;
	}

	/**
	 * The text a sighted shopper reads: as_text() without WooCommerce's screen reader text.
	 *
	 * @param string $html Price HTML.
	 */
	private static function shown_text( string $html ): string {
		return self::as_text( (string) preg_replace( '#<span class="screen-reader-text">.*?</span>#s', '', $html ) );
	}

	public function test_register_wires_the_filter_last(): void {
		$this->assertSame( PHP_INT_MAX, $this->get_hook_priority( 'woocommerce_get_price_html', ProductPagePrice::class ) );
	}

	public function test_a_product_sold_both_ways_keeps_woocommerce_s_price_inside_one_marker(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );
		$this->go_to( $product->get_permalink() );

		$html = $product->get_price_html();

		$this->assertSame(
			sprintf( '<span class="wc-subscriptions-lite-product-price" data-wcsl-product-id="%d" aria-live="polite">%s</span>', $product->get_id(), self::unmarked_price_html( $product ) ),
			$html
		);
	}

	public function test_a_subscription_only_product_shows_its_first_plan_s_price(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$this->make_policy_plan( 'percentage', 20 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->go_to( $product->get_permalink() );

		$html = $product->get_price_html();

		$this->assertSame( '$20.00 $18.00', self::shown_text( $html ), 'The first plan, not the cheapest, and no cadence.' );
		$this->assertStringContainsString( '<del', $html );
		$this->assertSame( 1, substr_count( $html, 'wc-subscriptions-lite-product-price' ), 'One marker, none nested.' );
	}

	public function test_a_later_price_html_filter_runs_once_on_the_plan_price(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->go_to( $product->get_permalink() );
		add_filter(
			'woocommerce_get_price_html',
			static function ( $html ) {
				return $html . ' X';
			},
			100
		);

		$html = $product->get_price_html();

		$this->assertSame( 1, substr_count( $html, ' X' ) );
		$this->assertSame( '$20.00 $18.00 X', self::shown_text( $html ) );
	}

	public function test_another_page_is_left_alone(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );
		$this->go_to( home_url( '/' ) );

		$this->assertStringNotContainsString( 'wc-subscriptions-lite-product-price', $product->get_price_html() );
	}

	public function test_a_variable_product_is_left_alone(): void {
		$this->make_policy_plan( 'percentage', 10 );
		[ $parent_id ] = $this->make_variable_product();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], true ) );
		$product = wc_get_product( $parent_id );
		$this->go_to( $product->get_permalink() );

		$this->assertStringNotContainsString( 'wc-subscriptions-lite-product-price', $product->get_price_html() );
	}

	public function test_a_product_without_plans_is_left_alone(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_DISABLE, true );
		$this->go_to( $product->get_permalink() );

		$this->assertSame( self::unmarked_price_html( $product ), $product->get_price_html() );
	}

	public function test_a_product_with_no_price_is_left_alone(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false, '' );
		$this->go_to( $product->get_permalink() );
		add_filter(
			'woocommerce_empty_price_html',
			static function () {
				return 'Call for price';
			}
		);

		$this->assertSame( 'Call for price', $product->get_price_html() );
	}

	public function test_a_hidden_price_stays_hidden(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$subscription_only = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->go_to( $subscription_only->get_permalink() );
		add_filter( 'woocommerce_get_price_html', '__return_empty_string', 50 );

		$this->assertSame( '', $subscription_only->get_price_html() );
	}

	public function test_a_container_s_items_are_left_alone(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );
		$this->go_to( $product->get_permalink() );

		ContainerProducts::open_item_render();
		$html = $product->get_price_html();
		ContainerProducts::close_item_render();

		$this->assertStringNotContainsString( 'wc-subscriptions-lite-product-price', $html );
	}

	public function test_a_plan_read_failure_leaves_the_price_and_logs(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->go_to( $product->get_permalink() );
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );
		$html = $product->get_price_html();

		$this->assertStringNotContainsString( 'wc-subscriptions-lite-product-price', $html );
		$this->assertSame( '$20.00', self::as_text( $html ) );
		$this->assertTrue( $this->has_logged( sprintf( 'ProductPagePrice: failed to read the plans for product %d:', $product->get_id() ) ) );
		$this->assertSame( [ Package::EXTENSION_SLUG ], array_values( array_unique( $this->logged_sources_of( 'ProductPagePrice:' ) ) ) );
	}

	public function test_arguments_other_than_a_string_and_a_product_come_back_unchanged(): void {
		$filter = new ProductPagePrice();

		$this->assertNull( $filter->get_price_html( null, $this->make_priced_product( '20.00' ) ) );
		$this->assertSame( '<span>x</span>', $filter->get_price_html( '<span>x</span>', null ) );
	}
}
