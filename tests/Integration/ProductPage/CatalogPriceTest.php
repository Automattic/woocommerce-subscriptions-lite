<?php
/**
 * Integration tests for the catalog price: the price HTML of simple products with plans,
 * read through WooCommerce's own `get_price_html()`.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\CatalogPrice;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanChoicePrices;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;
use WC_Product_Grouped;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\CatalogPrice
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanChoicePrices
 */
final class CatalogPriceTest extends LiteIntegrationTestCase {

	/**
	 * List products on the home page, where no product is the queried object.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->go_to( home_url( '/' ) );
	}

	/**
	 * A saved simple product with plan settings, read back fresh.
	 *
	 * @param string          $mode           Applicability mode.
	 * @param bool            $allow_one_time Whether the product also sells one-time.
	 * @param string          $regular_price  Regular price.
	 * @param string          $sale_price     Sale price, or '' for none.
	 * @param array<int, int> $plan_ids       Selected plan ids for the select mode.
	 */
	private function product_on_plans( string $mode, bool $allow_one_time, string $regular_price = '20.00', string $sale_price = '', array $plan_ids = [] ): WC_Product {
		$product_id = $this->make_priced_product( $regular_price, $sale_price )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( $mode, $plan_ids, $allow_one_time ) );

		return wc_get_product( $product_id );
	}

	/**
	 * WooCommerce's price HTML of a product, with the catalog filter (the only one at its
	 * priority) lifted for the call.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function woocommerce_price_html( WC_Product $product ): string {
		remove_all_filters( 'woocommerce_get_price_html', 99 );
		$html = $product->get_price_html();
		CatalogPrice::register();

		return $html;
	}

	public function test_register_wires_the_filter_at_priority_99(): void {
		$this->assertSame( 99, $this->get_hook_priority( 'woocommerce_get_price_html', CatalogPrice::class ) );
	}

	public function test_a_subscription_only_product_with_one_plan_shows_the_plan_price(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->assertSame( '$18.00 / month', self::as_text( $product->get_price_html() ) );
	}

	public function test_a_subscription_only_product_with_several_plans_starts_with_from(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$this->make_policy_plan( 'percentage', 20 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->assertSame( 'From: $16.00 / month', self::as_text( $product->get_price_html() ) );
	}

	public function test_a_subscription_only_product_on_sale_shows_the_plan_price_on_the_sale_price(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false, '20.00', '12.00' );
		$html    = $product->get_price_html();

		$this->assertSame( '$10.80 / month', self::as_text( $html ) );
		$this->assertStringNotContainsString( '<del', $html, 'No struck-through regular price.' );
	}

	public function test_a_product_sold_both_ways_keeps_woocommerce_s_price_and_adds_the_suffix(): void {
		$this->make_policy_plan( 'fixed_amount', 5 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );
		$html    = $product->get_price_html();

		$this->assertStringStartsWith( self::woocommerce_price_html( $product ), $html );
		$this->assertSame( '$20.00 or $15.00 / month', self::as_text( $html ) );
	}

	public function test_a_product_sold_both_ways_on_discount_plans_offers_the_saving(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$this->make_policy_plan( 'percentage', 20 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );

		$this->assertSame( '$20.00 or subscribe to save up to 20%', self::as_text( $product->get_price_html() ) );
	}

	public function test_a_product_sold_both_ways_with_a_plan_without_a_discount_shows_the_lowest(): void {
		$this->make_policy_plan( null );
		$this->make_policy_plan( 'fixed_amount', 5 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );

		$this->assertSame( '$20.00 available on subscription from $15.00 / month', self::as_text( $product->get_price_html() ) );
	}

	public function test_a_product_without_plans_is_unchanged(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_DISABLE, true );

		$this->assertSame( self::woocommerce_price_html( $product ), $product->get_price_html() );
	}

	public function test_a_variable_product_is_unchanged(): void {
		$this->make_policy_plan( 'percentage', 10 );
		[ $parent_id ] = $this->make_variable_product();
		( new ApplicabilityStore() )->set( $parent_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], false ) );
		$product = wc_get_product( $parent_id );

		$this->assertSame( self::woocommerce_price_html( $product ), $product->get_price_html() );
	}

	public function test_a_subscription_only_product_with_no_plan_left_is_unchanged(): void {
		$plan    = $this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_SELECT, false, '20.00', '', [ (int) $plan->get_id() ] );
		$this->delete_plan( (int) $plan->get_id() );

		$this->assertSame( self::woocommerce_price_html( $product ), $product->get_price_html() );
	}

	public function test_a_product_with_no_price_keeps_woocommerce_s_empty_price_html(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$subscription_only = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false, '' );
		$sold_both_ways    = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true, '' );
		add_filter(
			'woocommerce_empty_price_html',
			static function () {
				return 'Call for price';
			}
		);

		$this->assertSame( 'Call for price', $subscription_only->get_price_html() );
		$this->assertSame( 'Call for price', $sold_both_ways->get_price_html() );
	}

	public function test_the_product_s_own_page_is_unchanged_and_related_products_change(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$related = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->go_to( $product->get_permalink() );

		$this->assertSame( self::woocommerce_price_html( $product ), $product->get_price_html() );
		$this->assertSame( '$18.00 / month', self::as_text( $related->get_price_html() ) );
	}

	public function test_a_grouped_product_s_list_leaves_its_items_alone_and_later_prices_change(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$child   = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );
		$grouped = new WC_Product_Grouped();
		$grouped->set_name( 'Coffee set' );
		$grouped->set_children( [ $child->get_id() ] );
		$grouped->save();
		$this->go_to( $grouped->get_permalink() );
		$GLOBALS['product'] = wc_get_product( $grouped->get_id() );

		ob_start();
		woocommerce_grouped_add_to_cart();
		$list = (string) ob_get_clean();

		unset( $GLOBALS['product'] );

		$this->assertStringContainsString( self::woocommerce_price_html( $child ), $list );
		$this->assertStringNotContainsString( '/ month', self::as_text( $list ) );
		$this->assertSame( '$20.00 or $18.00 / month', self::as_text( $child->get_price_html() ), 'Rendered after the list, as related products are.' );
	}

	public function test_a_plan_price_rendered_for_the_product_page_is_left_alone(): void {
		$plan    = $this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );

		$html = PlanChoicePrices::get_plan_price_html( $plan, $product );

		$this->assertStringNotContainsString( 'wc-subscriptions-lite-catalog-price-suffix', $html );
		$this->assertStringNotContainsString( '/ month', self::as_text( $html ) );
	}

	public function test_a_plan_read_failure_leaves_the_price_and_logs(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );
		$html = $product->get_price_html();

		$this->assertSame( self::woocommerce_price_html( $product ), $html );
		$this->assertTrue( $this->has_logged( sprintf( 'CatalogPrice: failed to read the plans for product %d:', $product->get_id() ) ) );
		$this->assertSame( [ Package::EXTENSION_SLUG ], array_values( array_unique( $this->logged_sources_of( 'CatalogPrice:' ) ) ) );
	}

	public function test_the_plan_price_follows_the_tax_display_and_keeps_the_price_suffix(): void {
		$this->enable_taxes( 'incl' );
		update_option( 'woocommerce_price_display_suffix', 'incl. VAT' );
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );

		$this->assertSame( '$19.80 / month incl. VAT', self::as_text( $product->get_price_html() ) );
	}

	public function test_a_price_another_plugin_blanked_stays_blank(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$subscription_only = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$sold_both_ways    = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );
		add_filter( 'woocommerce_get_price_html', '__return_empty_string' );

		$this->assertSame( '', $subscription_only->get_price_html() );
		$this->assertSame( '', $sold_both_ways->get_price_html() );
	}

	public function test_arguments_other_than_a_string_and_a_product_come_back_unchanged(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$filter  = new CatalogPrice();

		$this->assertNull( $filter->get_price_html( null, $product ) );
		$this->assertSame( '<span>x</span>', $filter->get_price_html( '<span>x</span>', null ) );
	}

	public function test_products_that_share_an_applicability_share_one_plans_read(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$first  = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$second = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true );
		$reads  = 0;
		$this->count_plan_reads( $reads );

		$first->get_price_html();
		$second->get_price_html();

		$this->assertSame( 1, $reads );
	}

	public function test_a_repeated_plan_read_failure_is_logged_once(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );
		$this->fail_next_query( self::plan_read() );
		$product->get_price_html();
		$product->get_price_html();

		$this->assertCount( 1, $this->logged_sources_of( 'CatalogPrice:' ) );
	}

	public function test_each_product_whose_plans_cannot_be_read_logs(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$first  = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$second = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );
		$first->get_price_html();
		$second->get_price_html();

		$this->assertCount( 2, $this->logged_sources_of( 'CatalogPrice: failed to read the plans' ) );
	}

	public function test_a_product_whose_plans_cannot_be_read_logs_once_for_its_price_and_button(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );
		$product->get_price_html();
		$product->add_to_cart_text();

		$this->assertCount( 1, $this->logged_sources_of( sprintf( 'failed to read the plans for product %d:', $product->get_id() ) ) );
	}

	public function test_a_read_after_a_failure_shows_the_plan_price(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );
		$product->get_price_html();

		$this->assertSame( '$18.00 / month', self::as_text( $product->get_price_html() ), 'The failure was not cached.' );
	}

	public function test_a_free_product_sold_only_on_plans_shows_its_cheapest_plan_price(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$this->make_policy_plan( 'percentage', 20 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false, '0.00' );

		$this->assertSame( 'From: $0.00 / month', self::as_text( $product->get_price_html() ) );
	}

	public function test_a_free_product_sold_both_ways_offers_no_saving(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$this->make_policy_plan( 'percentage', 20 );
		$product = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, true, '0.00' );

		$this->assertSame( '$0.00 available on subscription from $0.00 / month', self::as_text( $product->get_price_html() ), 'A discount on nothing saves nothing, so the price form shows.' );
	}

	public function test_products_with_different_plan_choices_in_one_request_show_their_own_plans(): void {
		$ten    = (int) $this->make_policy_plan( 'percentage', 10 )->get_id();
		$twenty = (int) $this->make_policy_plan( 'percentage', 20 )->get_id();
		$this->make_policy_plan( 'percentage', 50 );
		$all       = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$ten_only  = $this->product_on_plans( ProductApplicability::MODE_INHERIT_SELECT, false, '20.00', '', [ $ten ] );
		$two       = $this->product_on_plans( ProductApplicability::MODE_INHERIT_SELECT, false, '20.00', '', [ $ten, $twenty ] );
		$reordered = $this->product_on_plans( ProductApplicability::MODE_INHERIT_SELECT, false, '20.00', '', [ $twenty, $ten ] );

		$this->assertSame( 'From: $10.00 / month', self::as_text( $all->get_price_html() ), 'Every plan, the 50% one cheapest.' );
		$this->assertSame( '$18.00 / month', self::as_text( $ten_only->get_price_html() ) );
		$this->assertSame( 'From: $16.00 / month', self::as_text( $two->get_price_html() ) );
		$this->assertSame( 'From: $16.00 / month', self::as_text( $reordered->get_price_html() ), 'The same selection in another order.' );
	}

	/**
	 * The actions that open and close a container's item render.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function provide_container_item_renders(): array {
		return [
			'WooCommerce grouped list' => [ 'woocommerce_grouped_product_list_before', 'woocommerce_grouped_product_list_after' ],
			'Product Bundles'          => [ 'woocommerce_before_bundled_items', 'woocommerce_after_bundled_items' ],
			'Composite Products'       => [ 'woocommerce_composite_products_apply_product_filters', 'woocommerce_composite_products_remove_product_filters' ],
			'Mix and Match'            => [ 'wc_mnm_before_child_items', 'wc_mnm_after_child_items' ],
		];
	}

	/**
	 * @dataProvider provide_container_item_renders
	 *
	 * @param string $open  Action that opens the item render.
	 * @param string $close Action that closes it.
	 */
	public function test_items_a_container_renders_keep_their_price( string $open, string $close ): void {
		$this->make_policy_plan( 'percentage', 10 );
		$item = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );

		do_action( $open );
		$this->assertSame( self::woocommerce_price_html( $item ), $item->get_price_html() );
		do_action( $close );

		$this->assertSame( '$18.00 / month', self::as_text( $item->get_price_html() ), 'Rendered after the items.' );
	}

	public function test_items_of_the_grouped_product_selector_block_keep_their_price(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$item     = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );
		$selector = 'woocommerce/add-to-cart-with-options-grouped-product-selector';

		apply_filters( 'render_block_data', [ 'blockName' => 'core/paragraph' ], [], null );
		$this->assertSame( '$18.00 / month', self::as_text( $item->get_price_html() ), 'Another block opens nothing.' );

		apply_filters( 'render_block_data', [ 'blockName' => $selector ], [], null );
		$this->assertSame( self::woocommerce_price_html( $item ), $item->get_price_html() );
		apply_filters( "render_block_{$selector}", '', [], null );

		$this->assertSame( '$18.00 / month', self::as_text( $item->get_price_html() ), 'Rendered after the block.' );
	}

	public function test_a_container_rendered_inside_another_keeps_the_outer_render_open(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$item = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );

		do_action( 'woocommerce_composite_products_apply_product_filters' );
		do_action( 'woocommerce_before_bundled_items' );
		do_action( 'woocommerce_after_bundled_items' );
		$this->assertSame( self::woocommerce_price_html( $item ), $item->get_price_html(), 'A bundle inside a composite.' );
		do_action( 'woocommerce_composite_products_remove_product_filters' );

		$this->assertSame( '$18.00 / month', self::as_text( $item->get_price_html() ) );
	}

	public function test_a_close_without_an_open_does_not_hide_the_next_render(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$item = $this->product_on_plans( ProductApplicability::MODE_INHERIT_ALL, false );

		do_action( 'woocommerce_after_bundled_items' );
		do_action( 'woocommerce_before_bundled_items' );

		$this->assertSame( self::woocommerce_price_html( $item ), $item->get_price_html() );
	}
}
