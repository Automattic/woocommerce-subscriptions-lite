<?php
/**
 * Integration tests for the product page plan choices: each plan's price HTML rendered through
 * WooCommerce's price chain on a clone of the product, and whether the plan makes it cheaper.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanChoicePrices;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use RuntimeException;
use WC_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanChoicePrices
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanPriceFilter
 */
final class PlanChoicePricesTest extends LiteIntegrationTestCase {

	public function test_the_choices_are_keyed_by_plan_id_in_display_order(): void {
		$product = $this->make_priced_product( '20.00' );
		$ten     = $this->make_policy_plan( 'percentage', 10 );
		$none    = $this->make_policy_plan( null );

		$choices = PlanChoicePrices::get_plan_choices( [ $ten, $none ], $product );

		$this->assertSame( [ $ten->get_id(), $none->get_id() ], array_keys( $choices ) );
		$this->assertSame( '$20.00 $18.00', self::shown_text( $choices[ $ten->get_id() ]['price_html'] ) );
		$this->assertStringContainsString( '<del', $choices[ $ten->get_id() ]['price_html'] );
		$this->assertTrue( $choices[ $ten->get_id() ]['saves'] );
	}

	public function test_a_plan_without_a_discount_shows_its_price_alone(): void {
		$product = $this->make_priced_product( '20.00' );
		$plan    = $this->make_policy_plan( null );

		$choice = PlanChoicePrices::get_plan_choices( [ $plan ], $product )[ $plan->get_id() ];

		$this->assertSame( '$20.00', self::shown_text( $choice['price_html'] ) );
		$this->assertStringNotContainsString( '<del', $choice['price_html'] );
		$this->assertFalse( $choice['saves'] );
	}

	public function test_a_product_on_sale_crosses_out_the_sale_price(): void {
		$product = $this->make_priced_product( '20.00', '12.00' );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $product );

		$this->assertSame( '$12.00 $10.80', self::shown_text( $html ) );
	}

	public function test_prices_follow_the_tax_display_including_tax(): void {
		$this->enable_taxes( 'incl' );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '$22.00 $19.80', self::shown_text( $html ) );
	}

	public function test_prices_follow_the_tax_display_excluding_tax(): void {
		$this->enable_taxes( 'excl' );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '$20.00 $18.00', self::shown_text( $html ) );
	}

	public function test_the_price_suffix_placeholder_shows_the_plan_price(): void {
		$this->enable_taxes( 'excl' );
		update_option( 'woocommerce_price_display_suffix', 'incl. {price_including_tax}' );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '$20.00 $18.00 incl. $19.80', self::shown_text( $html ) );
	}

	public function test_an_earlier_price_filter_sets_the_base_of_the_plan_price(): void {
		$product = $this->make_priced_product( '20.00' );
		add_filter(
			'woocommerce_product_get_price',
			static function () {
				return '30.00';
			}
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $product );

		$this->assertSame( '$30.00 $27.00', self::shown_text( $html ) );
	}

	public function test_a_later_price_filter_applies_to_the_plan_price(): void {
		$product = $this->make_priced_product( '20.00' );
		add_filter(
			'woocommerce_product_get_price',
			static function ( $price ) {
				return (string) ( (float) $price + 1 );
			},
			100
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $product );

		$this->assertSame( '$21.00 $19.00', self::shown_text( $html ) );
	}

	public function test_price_html_callbacks_see_the_plan_price_and_the_shared_product_is_unchanged(): void {
		$product = $this->make_priced_product( '20.00' );
		$seen    = [];
		add_filter(
			'woocommerce_get_price_html',
			static function ( $html, $filtered_product ) use ( &$seen ) {
				$seen[] = $filtered_product->get_price();
				return $html;
			},
			10,
			2
		);

		PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $product );

		$this->assertCount( 1, $seen );
		$this->assertEqualsWithDelta( 18.0, (float) $seen[0], 0.0001 );
		$this->assertSame( '20.00', $product->get_price() );
	}

	public function test_the_render_mark_is_set_only_while_price_html_callbacks_run(): void {
		$product = $this->make_priced_product( '20.00' );
		$inside  = null;
		add_filter(
			'woocommerce_get_price_html',
			static function ( $html ) use ( &$inside ) {
				$inside = PlanChoicePrices::is_rendering_plan_price();
				return $html;
			}
		);

		PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $product );

		$this->assertTrue( $inside );
		$this->assertFalse( PlanChoicePrices::is_rendering_plan_price() );
	}

	public function test_a_throwing_callback_leaves_no_render_mark(): void {
		$product = $this->make_priced_product( '20.00' );
		$plan    = $this->make_policy_plan( 'percentage', 10 );
		$throw   = static function () {
			throw new RuntimeException( 'Price filter failed.' );
		};
		add_filter( 'woocommerce_get_price_html', $throw );
		try {
			PlanChoicePrices::get_plan_price_html( $plan, $product );
			$this->fail( 'The callback exception was expected.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Price filter failed.', $e->getMessage() );
		}

		$this->assertFalse( PlanChoicePrices::is_rendering_plan_price() );
	}

	public function test_a_suffix_filter_returning_false_shows_no_suffix(): void {
		update_option( 'woocommerce_price_display_suffix', 'per item' );
		add_filter( 'woocommerce_get_price_suffix', '__return_false' );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '$20.00 $18.00', self::shown_text( $html ) );
	}

	public function test_a_stringable_price_html_is_converted_to_its_string(): void {
		add_filter(
			'woocommerce_get_price_html',
			static function () {
				return new class() {
					/**
					 * The price HTML.
					 */
					public function __toString(): string {
						return '<span class="amount">From $9</span>';
					}
				};
			}
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '<span class="amount">From $9</span>', $html );
	}

	public function test_a_non_string_price_html_is_empty(): void {
		add_filter( 'woocommerce_get_price_html', '__return_empty_array' );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '', $html );
	}

	public function test_the_price_html_passes_kses(): void {
		add_filter(
			'woocommerce_get_price_html',
			static function ( $html ) {
				return $html . '<script>alert(1)</script>';
			}
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '<del', $html, 'The price markup stays.' );
	}

	public function test_every_plan_is_priced_on_the_same_one_time_price(): void {
		$product = $this->make_priced_product( '20.00' );
		$ten     = $this->make_policy_plan( 'percentage', 10 );
		$five    = $this->make_policy_plan( 'fixed_amount', 5 );

		$choices = PlanChoicePrices::get_plan_choices( [ $ten, $five ], $product );

		$this->assertSame( '$20.00 $18.00', self::shown_text( $choices[ $ten->get_id() ]['price_html'] ) );
		$this->assertSame( '$20.00 $15.00', self::shown_text( $choices[ $five->get_id() ]['price_html'] ) );
		$this->assertSame( '20.00', $product->get_price(), 'The shared product keeps its price.' );
	}

	public function test_a_hidden_price_stays_hidden(): void {
		add_filter( 'woocommerce_get_price_html', '__return_empty_string' );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '', $html );
	}

	public function test_a_product_without_a_price_has_no_price_html_and_no_saving(): void {
		$plan = $this->make_policy_plan( 'percentage', 10 );

		$choice = PlanChoicePrices::get_plan_choices( [ $plan ], $this->make_priced_product( '' ) )[ $plan->get_id() ];

		$this->assertSame(
			[
				'price_html' => '',
				'saves'      => false,
			],
			$choice
		);
	}

	public function test_without_price_html_the_saving_is_still_worked_out(): void {
		$plan  = $this->make_policy_plan( 'percentage', 10 );
		$calls = 0;
		add_filter(
			'woocommerce_get_price_html',
			static function ( $html ) use ( &$calls ) {
				++$calls;
				return $html;
			}
		);

		$choice = PlanChoicePrices::get_plan_choices( [ $plan ], $this->make_priced_product( '20.00' ), false )[ $plan->get_id() ];

		$this->assertSame( '', $choice['price_html'] );
		$this->assertTrue( $choice['saves'] );
		$this->assertSame( 0, $calls );
	}

	public function test_a_saving_below_the_store_decimals_is_not_a_saving(): void {
		$plan = $this->make_policy_plan( 'fixed_amount', 0.001 );

		$choice = PlanChoicePrices::get_plan_choices( [ $plan ], $this->make_priced_product( '20.00' ) )[ $plan->get_id() ];

		$this->assertFalse( $choice['saves'] );
		$this->assertStringNotContainsString( '<del', $choice['price_html'] );
	}

	public function test_a_variation_is_priced_on_its_plan(): void {
		[ , $variation_id ] = $this->make_variable_product();
		$variation          = wc_get_product( $variation_id );
		$this->assertInstanceOf( WC_Product::class, $variation );

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $variation );

		$this->assertSame( '$30.00 $27.00', self::shown_text( $html ) );
	}

	public function test_the_plan_price_html_matches_the_choice(): void {
		$product = $this->make_priced_product( '20.00' );
		$plan    = $this->make_policy_plan( 'fixed_amount', 5 );

		$this->assertSame(
			PlanChoicePrices::get_plan_choices( [ $plan ], $product )[ $plan->get_id() ]['price_html'],
			PlanChoicePrices::get_plan_price_html( $plan, $product )
		);
	}

	/**
	 * The text a sighted shopper reads: as_text() without WooCommerce's screen reader text.
	 *
	 * @param string $html Price HTML.
	 */
	private static function shown_text( string $html ): string {
		return self::as_text( (string) preg_replace( '#<span class="screen-reader-text">.*?</span>#s', '', $html ) );
	}
}
