<?php
/**
 * Integration tests for the product page plan choices: each plan's price HTML, calculated from the
 * product's current price and the plan, and whether the plan makes it cheaper.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanChoicePrices;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanChoicePrices
 */
final class PlanChoicePricesTest extends LiteIntegrationTestCase {

	public function tear_down(): void {
		WC()->cart->empty_cart();
		parent::tear_down();
	}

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

	public function test_an_earlier_price_filter_sets_the_base_of_a_variation_s_plan_price(): void {
		[ , $variation_id ] = $this->make_variable_product();
		$variation          = wc_get_product( $variation_id );
		$this->assertInstanceOf( WC_Product::class, $variation );
		add_filter(
			'woocommerce_product_variation_get_price',
			static function () {
				return '40.00';
			}
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $variation );

		$this->assertSame( '$40.00 $36.00', self::shown_text( $html ) );
	}

	public function test_the_product_keeps_its_own_price_while_its_plans_are_priced(): void {
		$this->enable_taxes( 'excl' );
		update_option( 'woocommerce_price_display_suffix', 'per item' );
		$product = $this->make_priced_product( '20.00' );
		$seen    = [];
		add_filter(
			'woocommerce_get_price_suffix',
			static function ( $suffix, $suffixed_product ) use ( &$seen ) {
				$seen[] = $suffixed_product->get_price();
				return $suffix;
			},
			10,
			2
		);

		PlanChoicePrices::get_plan_choices( [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'fixed_amount', 5 ) ], $product );

		$this->assertSame( [ '20.00', '20.00' ], $seen, 'A callback reads the product\'s own price for every plan.' );
		$this->assertSame( '20.00', $product->get_price() );
	}

	public function test_the_product_price_html_filter_is_not_applied_to_plan_prices(): void {
		add_filter(
			'woocommerce_get_price_html',
			static function ( $html ) {
				return $html . ' X';
			}
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( '$20.00 $18.00', self::shown_text( $html ) );
	}

	public function test_the_plan_price_is_the_price_the_cart_shows(): void {
		$this->enable_taxes( 'incl' );
		$plan       = $this->make_policy_plan( 'percentage', 15 );
		$product_id = $this->make_priced_product( '20.00', '12.99' )->get_id();
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
		add_filter(
			'woocommerce_product_get_price',
			static function ( $price ) {
				return (string) ( (float) $price + 1 );
			}
		);

		$key  = (string) WC()->cart->add_to_cart( $product_id, 1, 0, [], [ CartPlanHooks::SELLING_PLAN_ID_KEY => $plan->get_id() ] );
		$html = PlanChoicePrices::get_plan_price_html( $plan, wc_get_product( $product_id ) );

		$cart_price = self::as_text( WC()->cart->get_product_price( WC()->cart->get_cart_item( $key )['data'] ) );
		$this->assertSame( '$13.08', $cart_price );
		$this->assertStringEndsWith( ' ' . $cart_price, self::shown_text( $html ) );
	}

	/**
	 * A suffix filter may return anything; it reads as WooCommerce would print it, or as no suffix.
	 *
	 * @dataProvider provide_non_string_suffixes
	 *
	 * @param mixed  $suffix   What the filter returns.
	 * @param string $expected The shown price.
	 */
	public function test_a_suffix_filter_may_return_a_value_that_is_not_a_string( $suffix, string $expected ): void {
		add_filter(
			'woocommerce_get_price_suffix',
			static function () use ( $suffix ) {
				return $suffix;
			}
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertSame( $expected, self::shown_text( $html ) );
	}

	/**
	 * Suffix filter results that are not strings, with the price they show.
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public static function provide_non_string_suffixes(): array {
		$stringable = new class() {
			/**
			 * The suffix as a string.
			 */
			public function __toString(): string {
				return ' per kg';
			}
		};

		return [
			'false'               => [ false, '$20.00 $18.00' ],
			'an array'            => [ [], '$20.00 $18.00' ],
			'a stringable object' => [ $stringable, '$20.00 $18.00 per kg' ],
		];
	}

	public function test_the_price_html_passes_kses(): void {
		add_filter(
			'woocommerce_get_price_suffix',
			static function ( $suffix ) {
				return $suffix . '<script>alert(1)</script>';
			}
		);

		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( 'percentage', 10 ), $this->make_priced_product( '20.00' ) );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '<del', $html, 'The price markup stays.' );
	}

	public function test_the_price_html_keeps_woocommerce_s_text_direction_and_translate_markup(): void {
		$html = PlanChoicePrices::get_plan_price_html( $this->make_policy_plan( null ), $this->make_priced_product( '20.00' ) );

		$this->assertStringContainsString( '<bdi>', $html );
		$this->assertStringContainsString( 'translate="no"', $html );
		$this->assertStringContainsString( 'dir="auto"', $html );
	}

	public function test_every_plan_is_priced_on_the_same_one_time_price(): void {
		$product = $this->make_priced_product( '20.00' );
		$ten     = $this->make_policy_plan( 'percentage', 10 );
		$five    = $this->make_policy_plan( 'fixed_amount', 5 );

		$choices = PlanChoicePrices::get_plan_choices( [ $ten, $five ], $product );

		$this->assertSame( '$20.00 $18.00', self::shown_text( $choices[ $ten->get_id() ]['price_html'] ) );
		$this->assertSame( '$20.00 $15.00', self::shown_text( $choices[ $five->get_id() ]['price_html'] ) );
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
		$plan = $this->make_policy_plan( 'percentage', 10 );

		$choice = PlanChoicePrices::get_plan_choices( [ $plan ], $this->make_priced_product( '20.00' ), false )[ $plan->get_id() ];

		$this->assertSame(
			[
				'price_html' => '',
				'saves'      => true,
			],
			$choice
		);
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
