<?php
/**
 * Integration tests for the plan option formatter.
 *
 * The formatter turns an engine plan view into the PDP option text and the admin
 * panel's Frequency / Discount column strings. It runs against the real
 * wc_price(): the assertions compare the tag-stripped, entity-decoded text so
 * the expected strings stay readable while the real price HTML still flows
 * through the formatter.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\Formatter;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter
 */
final class PlanOptionFormatterTest extends LiteIntegrationTestCase {

	/**
	 * Create a plan with the given discount and cadence, unvalidated:
	 * the formatter reads whatever a plan stores.
	 *
	 * @param array<string, mixed>|null $discount Discount, or null for no pricing policy.
	 * @param string                    $period   Billing period unit.
	 * @param int                       $interval Billing interval count.
	 */
	private function make_priced_plan( ?array $discount = null, string $period = 'month', int $interval = 1 ): PlanView {
		return $this->make_unvalidated_plan(
			$period,
			$interval,
			null,
			[
				'pricing_policy' => null === $discount ? null : [
					'discount' => $discount,
				],
			]
		);
	}

	public function test_percentage_discount_matches_the_spec_example_shape(): void {
		$plan = $this->make_priced_plan(
			[
				'type'  => 'percentage',
				'value' => 10.0,
			]
		);

		$this->assertSame( '$21.60 / month (10% off)', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '24.00' ) ) ) );
	}

	public function test_the_price_carries_real_wc_price_markup(): void {
		$plan = $this->make_priced_plan( null );

		$this->assertStringContainsString( 'woocommerce-Price-amount', PlanOptionFormatter::format( $plan, $this->make_priced_product( '24.00' ) ) );
	}

	public function test_non_whole_percentage_keeps_its_precision(): void {
		$plan = $this->make_priced_plan(
			[
				'type'  => 'percentage',
				'value' => 12.5,
			]
		);

		$this->assertStringEndsWith( '(12.5% off)', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '100.00' ) ) ) );
	}

	public function test_fixed_amount_discount(): void {
		$plan = $this->make_priced_plan(
			[
				'type'  => 'fixed_amount',
				'value' => 5.0,
			]
		);

		$this->assertSame( '$15.00 / month ($5.00 off)', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '20.00' ) ) ) );
	}

	public function test_a_stored_set_price_reads_as_no_discount(): void {
		$plan = $this->make_priced_plan(
			[
				'type'  => 'price',
				'value' => 12.0,
			]
		);

		$this->assertSame( '$20.00 / month', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '20.00' ) ) ) );
		$this->assertSame( Formatter::PLACEHOLDER, PlanOptionFormatter::format_discount( $plan ) );
	}

	public function test_an_unknown_discount_type_renders_price_and_frequency_only(): void {
		$plan = $this->make_priced_plan(
			[
				'type'  => 'tiered',
				'value' => 50.0,
			]
		);

		$this->assertSame( '$24.00 / month', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '24.00' ) ) ) );
		$this->assertSame( Formatter::PLACEHOLDER, PlanOptionFormatter::format_discount( $plan ) );
	}

	public function test_no_pricing_policy_renders_price_and_frequency_only(): void {
		$plan = $this->make_priced_plan( null );

		$this->assertSame( '$24.00 / month', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '24.00' ) ) ) );
	}

	public function test_zero_value_adjustments_produce_no_suffix(): void {
		$percentage = $this->make_priced_plan(
			[
				'type'  => 'percentage',
				'value' => 0.0,
			]
		);
		$fixed      = $this->make_priced_plan(
			[
				'type'  => 'fixed_amount',
				'value' => 0.0,
			]
		);

		$this->assertSame( '$24.00 / month', self::as_text( PlanOptionFormatter::format( $percentage, $this->make_priced_product( '24.00' ) ) ) );
		$this->assertSame( '$24.00 / month', self::as_text( PlanOptionFormatter::format( $fixed, $this->make_priced_product( '24.00' ) ) ) );
	}

	public function test_format_shows_prices_and_amounts_at_the_tax_display_price(): void {
		$this->enable_taxes( 'incl' );
		$plan = $this->make_priced_plan(
			[
				'type'  => 'fixed_amount',
				'value' => 5.0,
			]
		);

		$this->assertSame( '$16.50 / month ($5.50 off)', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '20.00' ) ) ) );
		$this->assertSame( '$5.00 off', self::as_text( PlanOptionFormatter::format_discount( $plan ) ), 'The admin column keeps the configured amount.' );
	}

	public function test_format_applies_the_plan_to_the_sale_price(): void {
		$plan = $this->make_priced_plan(
			[
				'type'  => 'percentage',
				'value' => 10.0,
			]
		);

		$this->assertSame( '$10.80 / month (10% off)', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '20.00', '12.00' ) ) ) );
	}

	public function test_plural_frequency(): void {
		$plan = $this->make_priced_plan( null, 'month', 3 );

		$this->assertSame( '$24.00 every 3 months', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '24.00' ) ) ) );
	}

	public function test_format_frequency_is_capitalized_and_pluralized(): void {
		$this->assertSame( 'Every 1 month', PlanOptionFormatter::format_frequency( $this->make_priced_plan( null ) ) );
		$this->assertSame( 'Every 2 weeks', PlanOptionFormatter::format_frequency( $this->make_priced_plan( null, 'week', 2 ) ) );
	}

	public function test_plan_label_reads_a_single_interval_as_an_adjective(): void {
		$this->assertSame( 'Daily', PlanOptionFormatter::plan_label( $this->make_priced_plan( null, 'day', 1 ) ) );
		$this->assertSame( 'Weekly', PlanOptionFormatter::plan_label( $this->make_priced_plan( null, 'week', 1 ) ) );
		$this->assertSame( 'Monthly', PlanOptionFormatter::plan_label( $this->make_priced_plan( null, 'month', 1 ) ) );
		$this->assertSame( 'Yearly', PlanOptionFormatter::plan_label( $this->make_priced_plan( null, 'year', 1 ) ) );
	}

	public function test_plan_label_reads_a_multi_interval_as_a_count(): void {
		$this->assertSame( 'Every 2 weeks', PlanOptionFormatter::plan_label( $this->make_priced_plan( null, 'week', 2 ) ) );
		$this->assertSame( 'Every 3 months', PlanOptionFormatter::plan_label( $this->make_priced_plan( null, 'month', 3 ) ) );
	}

	public function test_cadence_suffix_uses_the_slash_form_at_interval_one(): void {
		$this->assertSame( '/ month', PlanOptionFormatter::cadence_suffix( $this->make_priced_plan( null, 'month', 1 ) ) );
		$this->assertSame( '/ week', PlanOptionFormatter::cadence_suffix( $this->make_priced_plan( null, 'week', 1 ) ) );
	}

	public function test_cadence_suffix_uses_the_every_form_above_interval_one(): void {
		$this->assertSame( 'every 2 weeks', PlanOptionFormatter::cadence_suffix( $this->make_priced_plan( null, 'week', 2 ) ) );
		$this->assertSame( 'every 3 months', PlanOptionFormatter::cadence_suffix( $this->make_priced_plan( null, 'month', 3 ) ) );
	}

	public function test_format_discount_returns_the_placeholder_when_there_is_nothing_to_show(): void {
		$this->assertSame( Formatter::PLACEHOLDER, PlanOptionFormatter::format_discount( $this->make_priced_plan( null ) ) );
		$this->assertSame( Formatter::PLACEHOLDER, PlanOptionFormatter::format_discount( $this->make_priced_plan( [] ) ) );
	}

	public function test_format_discount_returns_the_discount_string(): void {
		$plan = $this->make_priced_plan(
			[
				'type'  => 'percentage',
				'value' => 10.0,
			]
		);

		$this->assertSame( '10% off', PlanOptionFormatter::format_discount( $plan ) );
	}

	public function test_a_plan_without_usable_billing_formats_the_price_only(): void {
		$plan = $this->make_unvalidated_plan(
			'month',
			1,
			null,
			[
				'billing_policy' => null,
				'pricing_policy' => [
					'discount' => [
						'type'  => 'percentage',
						'value' => 10.0,
					],
				],
			]
		);

		$this->assertSame( '$21.60 (10% off)', self::as_text( PlanOptionFormatter::format( $plan, $this->make_priced_product( '24.00' ) ) ) );
		$this->assertSame( '', PlanOptionFormatter::cadence_suffix( $plan ) );
		$this->assertSame( '', PlanOptionFormatter::plan_label( $plan ) );
		$this->assertSame( '', PlanOptionFormatter::format_frequency( $plan ) );
	}

	/**
	 * @dataProvider provide_saved_discounts
	 *
	 * @param array<string, mixed>|null $discount Stored discount.
	 * @param string                    $expected Discount text.
	 */
	public function test_format_terms_discount( ?array $discount, string $expected ): void {
		$terms = PricingTerms::from_array( [ 'discount' => $discount ] );

		$this->assertSame( $expected, self::as_text( PlanOptionFormatter::format_terms_discount( $terms, 'USD' ) ) );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>|null, 1: string}>
	 */
	public function provide_saved_discounts(): array {
		return [
			'percentage'       => [
				[
					'type'  => 'percentage',
					'value' => 10,
				],
				'10% off',
			],
			'amount'           => [
				[
					'type'  => 'fixed_amount',
					'value' => 5,
				],
				'$5.00 off',
			],
			'stored set price' => [
				[
					'type'  => 'price',
					'value' => 8,
				],
				'',
			],
			'no discount'      => [ null, '' ],
			'a zero discount'  => [
				[
					'type'  => 'percentage',
					'value' => 0,
				],
				'',
			],
		];
	}

	public function test_format_terms_discount_uses_the_given_currency(): void {
		$terms = PricingTerms::from_array(
			[
				'discount' => [
					'type'  => 'fixed_amount',
					'value' => 5,
				],
			]
		);

		$this->assertSame( 'USD', get_woocommerce_currency() );
		$this->assertSame( "\u{20AC}5.00 off", self::as_text( PlanOptionFormatter::format_terms_discount( $terms, 'EUR' ) ) );
	}

	/**
	 * The catalog suffix of a product on the given plans, as text.
	 *
	 * @param array<int, PlanView> $plans   Plans.
	 * @param WC_Product           $product Product.
	 */
	private static function suffix_text( array $plans, WC_Product $product ): string {
		return self::as_text( PlanOptionFormatter::format_catalog_suffix( $plans, $product ) );
	}

	public function test_format_catalog_price_shows_one_plan_price_and_cadence(): void {
		$product = $this->make_priced_product( '20.00' );

		$this->assertSame( '$18.00 / month', self::as_text( PlanOptionFormatter::format_catalog_price( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) ) );
	}

	public function test_format_catalog_price_leads_with_from_for_several_plans(): void {
		$product = $this->make_priced_product( '20.00' );
		$plans   = [ $this->make_policy_plan( 'fixed_amount', 1 ), $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'fixed_amount', 1.5 ) ];
		$text    = self::as_text( PlanOptionFormatter::format_catalog_price( $plans, $product ) );

		$this->assertSame( 'From: $18.00 / month', $text, 'The cheapest plan leads.' );
	}

	public function test_format_catalog_price_appends_the_price_display_suffix(): void {
		// WooCommerce shows the price display suffix only with taxes enabled.
		$this->enable_taxes( 'incl' );
		update_option( 'woocommerce_price_display_suffix', 'incl. VAT' );
		$product = $this->make_priced_product( '20.00' );

		$this->assertSame( '$19.80 / month incl. VAT', self::as_text( PlanOptionFormatter::format_catalog_price( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) ) );
	}

	public function test_format_catalog_price_gives_the_suffix_the_plan_price_before_tax(): void {
		$this->enable_taxes( 'incl' );
		update_option( 'woocommerce_price_display_suffix', '({price_excluding_tax} excl. VAT)' );
		$product = $this->make_priced_product( '20.00' );

		$this->assertSame( '$19.80 / month ($18.00 excl. VAT)', self::as_text( PlanOptionFormatter::format_catalog_price( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) ) );
	}

	public function test_format_catalog_price_shows_the_taxed_price(): void {
		$this->enable_taxes( 'incl' );
		$product = $this->make_priced_product( '20.00' );

		$this->assertSame( '$19.80 / month', self::as_text( PlanOptionFormatter::format_catalog_price( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) ) );
	}

	public function test_format_catalog_suffix_with_one_plan_without_a_discount(): void {
		$this->assertSame( 'or $20.00 / month', self::suffix_text( [ $this->make_policy_plan( null ) ], $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_with_one_discount_plan_shows_its_price(): void {
		$this->assertSame( 'or $18.00 / month', self::suffix_text( [ $this->make_policy_plan( 'percentage', 10 ) ], $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_with_several_plans_when_one_has_no_discount(): void {
		$plans = [ $this->make_policy_plan( null ), $this->make_policy_plan( 'fixed_amount', 3 ) ];

		$this->assertSame( 'available on subscription from $17.00 / month', self::suffix_text( $plans, $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_with_equal_percentage_discounts(): void {
		$plans = [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'percentage', 10 ) ];

		$this->assertSame( 'or subscribe to save 10%', self::suffix_text( $plans, $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_with_different_percentage_discounts(): void {
		$plans = [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'percentage', 20 ) ];

		$this->assertSame( 'or subscribe to save up to 20%', self::suffix_text( $plans, $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_shows_a_larger_fixed_saving_as_money(): void {
		$plans = [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'fixed_amount', 5 ) ];

		$this->assertSame( 'or subscribe to save up to $5.00', self::suffix_text( $plans, $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_with_equal_fixed_amount_savings(): void {
		$plans = [ $this->make_policy_plan( 'fixed_amount', 5 ), $this->make_policy_plan( 'fixed_amount', 5 ) ];

		$this->assertSame( 'or subscribe to save $5.00', self::suffix_text( $plans, $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_with_a_percentage_and_a_fixed_amount_saving_the_same(): void {
		$plans = [ $this->make_policy_plan( 'percentage', 25 ), $this->make_policy_plan( 'fixed_amount', 5 ) ];

		$this->assertSame( 'or subscribe to save 25%', self::suffix_text( $plans, $this->make_priced_product( '20.00' ) ), 'The first plan wins the tie.' );
	}

	public function test_format_catalog_suffix_does_not_count_a_discount_worth_nothing(): void {
		$plans = [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'percentage', 0 ) ];

		$this->assertSame( 'available on subscription from $18.00 / month', self::suffix_text( $plans, $this->make_priced_product( '20.00' ) ) );
	}

	public function test_format_catalog_suffix_measures_savings_on_the_sale_price(): void {
		$product = $this->make_priced_product( '20.00', '12.00' );

		$this->assertSame( 'or subscribe to save up to $5.00', self::suffix_text( [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'fixed_amount', 5 ) ], $product ) );
		$this->assertSame( 'or $10.80 / month', self::suffix_text( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) );
	}

	public function test_format_catalog_suffix_is_wrapped_and_has_no_dash(): void {
		$html = PlanOptionFormatter::format_catalog_suffix( [ $this->make_policy_plan( null ) ], $this->make_priced_product( '20.00' ) );

		$this->assertStringStartsWith( '<small class="wc-subscriptions-lite-catalog-price-suffix"> ', $html );
		$this->assertStringEndsWith( '</small>', $html );
		$this->assertStringNotContainsString( "\u{2014}", $html );
		$this->assertStringNotContainsString( '&mdash;', $html );
	}

	public function test_format_plan_price_without_a_crossed_out_price(): void {
		$html = PlanOptionFormatter::format_plan_price( 18.0, null, '' );

		$this->assertSame( '$18.00', self::as_text( $html ) );
		$this->assertStringContainsString( 'woocommerce-Price-amount', $html );
		$this->assertStringNotContainsString( '<del', $html );
	}

	public function test_format_plan_price_crosses_out_the_given_price(): void {
		$html = PlanOptionFormatter::format_plan_price( 18.0, 20.0, '' );

		$this->assertSame( wc_format_sale_price( 20.0, 18.0 ), $html );
		$this->assertMatchesRegularExpression( '#<del[^>]*>.*20\.00.*</del>#s', $html );
		$this->assertMatchesRegularExpression( '#<ins[^>]*>.*18\.00.*</ins>#s', $html );
	}

	public function test_format_plan_price_appends_the_suffix(): void {
		$suffix = ' <small class="woocommerce-price-suffix">incl. VAT</small>';

		$html = PlanOptionFormatter::format_plan_price( 18.0, 20.0, $suffix );

		$this->assertStringEndsWith( $suffix, $html );
	}
}
