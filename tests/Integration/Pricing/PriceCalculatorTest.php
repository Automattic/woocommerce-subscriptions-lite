<?php
/**
 * Integration tests for Lite's price calculator: the plan's one discount, applied to every
 * payment.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator
 */
final class PriceCalculatorTest extends LiteIntegrationTestCase {

	/**
	 * A calculator over the given discount.
	 *
	 * @param string    $type  Discount type.
	 * @param int|float $value Discount value.
	 */
	private static function calculator( string $type, $value ): PriceCalculator {
		return new PriceCalculator(
			PricingTerms::from_array(
				[
					'discount' => [
						'type'  => $type,
						'value' => $value,
					],
				]
			)
		);
	}

	public function test_no_discount_returns_base_price(): void {
		$calculator = new PriceCalculator( PricingTerms::from_array( [] ) );

		$this->assertSame( 25.0, $calculator->unit_price( 25.0 ) );
		$this->assertNull( $calculator->get_terms()->get_discount() );
		$this->assertSame( [], $calculator->get_terms()->get_one_time_fees() );
	}

	public function test_percentage_discount_applies(): void {
		$this->assertSame( 90.0, self::calculator( 'percentage', 10 )->unit_price( 100.0 ) );
	}

	public function test_fixed_amount_is_clamped_at_zero(): void {
		$this->assertSame( 15.0, self::calculator( 'fixed_amount', 5 )->unit_price( 20.0 ) );
		$this->assertSame( 0.0, self::calculator( 'fixed_amount', 30 )->unit_price( 20.0 ) );
	}

	public function test_price_replaces_the_base_price(): void {
		$this->assertSame( 5.0, self::calculator( 'price', 5 )->unit_price( 50.0 ) );
	}

	public function test_for_plan_without_payload_returns_base_price(): void {
		$this->assertSame( 42.0, PriceCalculator::for_plan( $this->make_plan() )->unit_price( 42.0 ) );
	}

	public function test_for_plan_applies_the_stored_discount(): void {
		$plan = $this->make_plan(
			'month',
			1,
			null,
			[
				'pricing_policy' => [
					'discount' => [
						'type'  => 'percentage',
						'value' => 20,
					],
				],
			]
		);

		$this->assertSame( 80.0, PriceCalculator::for_plan( $plan )->unit_price( 100.0 ) );
	}

	public function test_an_unknown_stored_discount_type_leaves_the_price_unchanged(): void {
		$plan = $this->make_unvalidated_plan(
			'month',
			1,
			null,
			[
				'pricing_policy' => [
					'discount' => [
						'type'  => 'tiered',
						'value' => 50,
					],
				],
			]
		);

		$this->assertSame( 100.0, PriceCalculator::for_plan( $plan )->unit_price( 100.0 ) );
	}

	/**
	 * @dataProvider provide_out_of_range_stored_discounts
	 *
	 * @param array<string, mixed> $discount Stored discount a write would reject.
	 */
	public function test_an_out_of_range_stored_discount_leaves_the_price_unchanged( array $discount ): void {
		$plan = $this->make_unvalidated_plan( 'month', 1, null, [ 'pricing_policy' => [ 'discount' => $discount ] ] );

		$this->assertSame( 100.0, PriceCalculator::for_plan( $plan )->unit_price( 100.0 ) );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function provide_out_of_range_stored_discounts(): array {
		return [
			'percentage over 100'   => [
				[
					'type'  => 'percentage',
					'value' => 150,
				],
			],
			'negative percentage'   => [
				[
					'type'  => 'percentage',
					'value' => -10,
				],
			],
			'negative fixed amount' => [
				[
					'type'  => 'fixed_amount',
					'value' => -5,
				],
			],
			'negative price'        => [
				[
					'type'  => 'price',
					'value' => -1,
				],
			],
		];
	}
}
