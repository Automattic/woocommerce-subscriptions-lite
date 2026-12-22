<?php
/**
 * PlanDisplayPrice - plan prices on a product as the store displays them, and comparisons
 * between the plans.
 *
 * A plan applies to the product's current price in the view context (`get_price()`, the sale
 * price during a sale, other plugins' price filters included). Plans are compared on these raw
 * prices: tax display scales all of one product's prices by the same rate, so the answers are
 * the same, and only the amounts shown go through `wc_get_price_to_display()`.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * The plans of one product, priced once: the base (cheapest) plan and its saving, and whether
 * the savings differ.
 */
final class PlanDisplayPrice {

	/**
	 * Product the plans apply to.
	 *
	 * @var WC_Product
	 */
	private $product;

	/**
	 * The plans in display order.
	 *
	 * @var array<int, PlanView>
	 */
	private $plans;

	/**
	 * Each plan's unit price before tax display, keyed like the plans.
	 *
	 * @var array<int, float>
	 */
	private $unit_prices = [];

	/**
	 * Each plan's saving on the product's price before tax display, never below zero.
	 *
	 * @var array<int, float>
	 */
	private $savings = [];

	/**
	 * The key of the cheapest plan, the first one on a tie.
	 *
	 * @var int
	 */
	private $base_key = 0;

	/**
	 * Price every plan once on the product's current price.
	 *
	 * @param array<int, PlanView> $plans   Plans in display order; not empty.
	 * @param WC_Product           $product Product the plans apply to.
	 */
	public function __construct( array $plans, WC_Product $product ) {
		$this->product = $product;
		$this->plans   = array_values( $plans );
		$product_price = (float) $product->get_price();
		foreach ( $this->plans as $key => $plan ) {
			$this->unit_prices[ $key ] = PriceCalculator::for_plan( $plan )->unit_price( $product_price );
			$this->savings[ $key ]     = max( 0.0, $product_price - $this->unit_prices[ $key ] );
			if ( $this->unit_prices[ $key ] < $this->unit_prices[ $this->base_key ] ) {
				$this->base_key = $key;
			}
		}
	}

	/**
	 * One plan's unit price on the product's current price, at the tax display price.
	 *
	 * @param PlanView   $plan    Plan.
	 * @param WC_Product $product Product the plan applies to.
	 */
	public static function get( PlanView $plan, WC_Product $product ): float {
		return ( new self( [ $plan ], $product ) )->get_base_plan_price();
	}

	/**
	 * Whether a plan's display price is lower than the one-time display price, compared at the
	 * store's price decimals so float noise never reads as a saving.
	 *
	 * @param float $plan_price     The plan's display price.
	 * @param float $one_time_price The one-time display price.
	 */
	public static function is_lower_display_price( float $plan_price, float $one_time_price ): bool {
		$decimals = wc_get_price_decimals();

		return round( $plan_price, $decimals ) < round( $one_time_price, $decimals );
	}

	/**
	 * The plan with the lowest price; a tie keeps the earlier plan in display order.
	 */
	public function get_base_plan(): PlanView {
		return $this->plans[ $this->base_key ];
	}

	/**
	 * The base plan's unit price at the tax display price.
	 */
	public function get_base_plan_price(): float {
		return $this->to_display( $this->unit_prices[ $this->base_key ] );
	}

	/**
	 * The base plan's unit price before tax display, which WooCommerce's price suffix
	 * placeholders work on.
	 */
	public function get_base_plan_unit_price(): float {
		return $this->unit_prices[ $this->base_key ];
	}

	/**
	 * Whether every plan saves something on this product. A plan without a discount, or with
	 * one worth nothing here, saves nothing.
	 */
	public function has_only_discounts(): bool {
		foreach ( $this->savings as $saving ) {
			if ( $saving <= 0.0 ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The base plan's saving at the tax display price.
	 */
	public function get_base_plan_saving(): float {
		return $this->to_display( $this->savings[ $this->base_key ] );
	}

	/**
	 * Whether the plans save different amounts, compared at the store's price decimals so
	 * float noise never reads as a difference.
	 */
	public function has_differing_savings(): bool {
		$shown = [];
		foreach ( $this->savings as $saving ) {
			$shown[ (string) round( $saving, wc_get_price_decimals() ) ] = true;
		}

		return count( $shown ) > 1;
	}

	/**
	 * An amount on this product at the tax display price.
	 *
	 * @param float $amount Amount before tax display.
	 */
	private function to_display( float $amount ): float {
		return (float) wc_get_price_to_display( $this->product, [ 'price' => $amount ] );
	}
}
