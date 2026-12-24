<?php
/**
 * Integration tests for plan display prices: the plan applied to the current price at
 * the tax display price, and the base plan, its saving, discount and "savings differ"
 * answers worked out on the raw prices.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanDisplayPrice;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanDisplayPrice
 */
final class PlanDisplayPriceTest extends LiteIntegrationTestCase {

	public function test_each_discount_type_applies_to_the_regular_price(): void {
		$product = $this->make_priced_product( '20.00' );

		$this->assertEqualsWithDelta( 18.0, ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) )->get_base_plan_price(), 0.0001 );
		$this->assertEqualsWithDelta( 15.0, ( new PlanDisplayPrice( [ $this->make_policy_plan( 'fixed_amount', 5 ) ], $product ) )->get_base_plan_price(), 0.0001 );
		$this->assertEqualsWithDelta( 20.0, ( new PlanDisplayPrice( [ $this->make_policy_plan( null ) ], $product ) )->get_base_plan_price(), 0.0001 );
	}

	public function test_the_plan_applies_to_the_sale_price_during_a_sale(): void {
		$product = $this->make_priced_product( '20.00', '12.00' );

		$this->assertEqualsWithDelta( 10.8, ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) )->get_base_plan_price(), 0.0001 );
	}

	public function test_shown_amounts_follow_the_tax_display_including_tax(): void {
		$this->enable_taxes( 'incl' );
		$prices = new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ) ], $this->make_priced_product( '20.00' ) );

		$this->assertEqualsWithDelta( 19.8, $prices->get_base_plan_price(), 0.0001 );
		$this->assertEqualsWithDelta( 18.0, $prices->get_base_plan_unit_price(), 0.0001, 'Before tax display.' );
		$this->assertEqualsWithDelta( 2.2, $prices->get_base_plan_saving(), 0.0001 );
	}

	public function test_shown_amounts_follow_the_tax_display_excluding_tax(): void {
		$this->enable_taxes( 'excl' );
		$prices = new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ) ], $this->make_priced_product( '20.00' ) );

		$this->assertEqualsWithDelta( 18.0, $prices->get_base_plan_price(), 0.0001 );
		$this->assertEqualsWithDelta( 2.0, $prices->get_base_plan_saving(), 0.0001 );
	}

	public function test_the_plan_applies_to_the_filtered_price(): void {
		$product = $this->make_priced_product( '20.00' );
		add_filter(
			'woocommerce_product_get_price',
			static function () {
				return '30.00';
			}
		);

		$this->assertEqualsWithDelta( 27.0, ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ) ], $product ) )->get_base_plan_price(), 0.0001 );
	}

	public function test_a_saving_is_never_negative(): void {
		// A negative percentage the plan form would refuse raises the price.
		$prices = new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', -10 ) ], $this->make_priced_product( '20.00' ) );

		$this->assertSame( 0.0, $prices->get_base_plan_saving() );
	}

	public function test_percentage_and_fixed_amount_plans_are_discounts(): void {
		$prices = new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'fixed_amount', 5 ) ], $this->make_priced_product( '20.00' ) );

		$this->assertTrue( $prices->has_only_discounts() );
	}

	public function test_other_plans_are_not_discounts(): void {
		$product = $this->make_priced_product( '20.00' );
		$ten     = $this->make_policy_plan( 'percentage', 10 );

		$this->assertFalse( ( new PlanDisplayPrice( [ $this->make_policy_plan( null ), $ten ], $product ) )->has_only_discounts(), 'No pricing policy, first.' );
		$this->assertFalse( ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 0 ), $ten ], $product ) )->has_only_discounts(), 'A zero-value discount, first.' );
		$this->assertFalse( ( new PlanDisplayPrice( [ $ten, $this->make_policy_plan( 'fixed_amount', 0 ) ], $product ) )->has_only_discounts(), 'A zero-value discount, last.' );
	}

	public function test_the_base_plan_is_the_cheapest(): void {
		$cheapest = $this->make_policy_plan( 'fixed_amount', 5 );
		$prices   = new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ), $cheapest, $this->make_policy_plan( 'fixed_amount', 1 ) ], $this->make_priced_product( '20.00' ) );

		$this->assertSame( $cheapest->get_id(), $prices->get_base_plan()->get_id() );
		$this->assertEqualsWithDelta( 15.0, $prices->get_base_plan_price(), 0.0001 );
	}

	public function test_the_base_plan_is_the_first_on_a_tie(): void {
		$product = $this->make_priced_product( '20.00' );
		$first   = $this->make_policy_plan( 'percentage', 25 );
		$second  = $this->make_policy_plan( 'fixed_amount', 5 );

		$this->assertSame( $first->get_id(), ( new PlanDisplayPrice( [ $first, $second ], $product ) )->get_base_plan()->get_id() );
		$this->assertSame( $second->get_id(), ( new PlanDisplayPrice( [ $second, $first ], $product ) )->get_base_plan()->get_id() );
	}

	public function test_the_base_plan_saving_is_the_cheapest_plan_s(): void {
		$cheapest = $this->make_policy_plan( 'fixed_amount', 5 );
		$prices   = new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ), $cheapest ], $this->make_priced_product( '20.00' ) );

		$this->assertSame( $cheapest->get_id(), $prices->get_base_plan()->get_id() );
		$this->assertEqualsWithDelta( 5.0, $prices->get_base_plan_saving(), 0.0001 );
	}

	public function test_has_differing_savings_compares_the_saved_amounts(): void {
		$product = $this->make_priced_product( '20.00' );

		$this->assertFalse( ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'percentage', 10 ) ], $product ) )->has_differing_savings(), 'Equal percentages.' );
		$this->assertFalse( ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 25 ), $this->make_policy_plan( 'fixed_amount', 5 ) ], $product ) )->has_differing_savings(), 'A percentage and a fixed amount saving the same.' );
		$this->assertTrue( ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 10 ), $this->make_policy_plan( 'fixed_amount', 5 ) ], $product ) )->has_differing_savings() );
	}

	public function test_has_differing_savings_ignores_differences_below_the_shown_decimals(): void {
		$product = $this->make_priced_product( '10.00' );

		// 1/3 of 10.00 and a 3.33 fixed amount both show as a 3.33 saving.
		$this->assertFalse( ( new PlanDisplayPrice( [ $this->make_policy_plan( 'percentage', 100 / 3 ), $this->make_policy_plan( 'fixed_amount', 3.33 ) ], $product ) )->has_differing_savings() );
	}

	public function test_the_comparisons_give_the_same_answers_with_tax_shown(): void {
		$this->enable_taxes( 'incl' );
		$product = $this->make_priced_product( '20.00' );
		$first   = $this->make_policy_plan( 'percentage', 25 );
		$second  = $this->make_policy_plan( 'fixed_amount', 5 );
		$prices  = new PlanDisplayPrice( [ $first, $second ], $product );

		$this->assertSame( $first->get_id(), $prices->get_base_plan()->get_id() );
		$this->assertFalse( $prices->has_differing_savings() );
		$this->assertEqualsWithDelta( 5.5, $prices->get_base_plan_saving(), 0.0001 );
	}

	public function test_is_lower_display_price_needs_a_lower_shown_price(): void {
		$this->assertTrue( PlanDisplayPrice::is_lower_display_price( 17.99, 18.0 ), 'Lower by a cent.' );
		$this->assertFalse( PlanDisplayPrice::is_lower_display_price( 18.0, 18.0 ), 'Equal.' );
		$this->assertFalse( PlanDisplayPrice::is_lower_display_price( 18.01, 18.0 ), 'Higher.' );
	}

	public function test_is_lower_display_price_ignores_float_noise_below_the_store_decimals(): void {
		$this->assertFalse( PlanDisplayPrice::is_lower_display_price( 17.999999, 18.0 ) );
	}

	public function test_is_lower_display_price_rounds_at_the_store_decimals(): void {
		add_filter(
			'wc_get_price_decimals',
			static function () {
				return 0;
			}
		);

		$this->assertFalse( PlanDisplayPrice::is_lower_display_price( 17.6, 18.0 ), 'Both show as 18.' );
	}
}
