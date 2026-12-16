<?php
/**
 * PriceCalculator - Lite's single source of plan price math.
 *
 * Applies a plan's one {@see PricingTerms} discount, the same on every payment:
 *  - `percentage`   -> `price * (100 - value) / 100`
 *  - `fixed_amount` -> `max(0, price - value)`
 *  - `price`        -> `value` (replaces the price)
 *
 * One-time fees are not applied here.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;

defined( 'ABSPATH' ) || exit;

/**
 * Price calculator over a set of pricing terms.
 */
final class PriceCalculator {

	/**
	 * Terms the calculator applies.
	 *
	 * @var PricingTerms
	 */
	private $terms;

	/**
	 * Build a calculator for the given terms.
	 *
	 * @param PricingTerms $terms Pricing terms.
	 */
	public function __construct( PricingTerms $terms ) {
		$this->terms = $terms;
	}

	/**
	 * Calculator for a live plan's stored terms.
	 *
	 * @param PlanView $plan Plan.
	 */
	public static function for_plan( PlanView $plan ): self {
		return new self( PricingTerms::from_plan( $plan ) );
	}

	/**
	 * The terms the calculator applies.
	 */
	public function get_terms(): PricingTerms {
		return $this->terms;
	}

	/**
	 * Unit price after the plan's discount; the base price when there is none.
	 *
	 * @param float $base_price Base unit price.
	 */
	public function unit_price( float $base_price ): float {
		$discount = $this->terms->get_discount();
		if ( null === $discount ) {
			return $base_price;
		}

		switch ( $discount['type'] ) {
			case PricingTerms::TYPE_PERCENTAGE:
				return $base_price * ( 100 - $discount['value'] ) / 100;
			case PricingTerms::TYPE_FIXED_AMOUNT:
				return max( 0.0, $base_price - $discount['value'] );
			case PricingTerms::TYPE_PRICE:
				return $discount['value'];
		}

		return $base_price;
	}
}
