<?php
/**
 * PlanOptionFormatter - plan price, frequency, and discount display strings.
 *
 * The single source of truth for how a selling plan reads on the product
 * surfaces: the PDP picker option text (`$21.60 / month (10% off)`) and the
 * admin product-panel table's Frequency and Discount columns, and how a
 * subscription's saved discount reads in its schedule box. Price math lives
 * in {@see PriceCalculator}; this class owns formatting and i18n.
 *
 * Two cadence phrasings, both keyed off the billing interval:
 *  - price cadence (customer price strings): `/ month` at interval 1, else
 *    `every N months` - identical to the customer portal's recurring summary.
 *  - frequency label (the customer-facing plan name): the adjective `Monthly`
 *    at interval 1, else `Every N months`. The admin `format_frequency()`
 *    column stays explicit (`Every 1 month`) so merchants read the exact config.
 *
 * format(), format_discount() and format_terms_discount() carry wc_price()'s
 * inline HTML (the wrapping price span), so callers rendering to HTML escape with
 * wp_kses_post(), never esc_html(). format_frequency() is plain text; escape it with esc_html().
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\Formatter;

defined( 'ABSPATH' ) || exit;

/**
 * Static formatter for plan option and column strings.
 *
 * Discount strings inspect only the FIRST valid pricing entry: Lite's plan
 * UI writes one adjustment per plan, so multi-policy plans render the lead
 * entry's discount only (the price itself always reflects the full chain).
 */
final class PlanOptionFormatter {

	/**
	 * Format a picker option's visible text: `{price} {cadence}` plus an optional
	 * ` ({discount})` suffix (`$21.60 / month (10% off)`). Carries wc_price() HTML.
	 *
	 * @param PlanView $plan       Plan being formatted.
	 * @param float    $base_price Base price the plan applies to.
	 * @return string Option text; escape with wp_kses_post() when rendering.
	 */
	public static function format( PlanView $plan, float $base_price ): string {
		$calculator = PriceCalculator::for_plan( $plan );
		$price      = wc_price( $calculator->unit_price( $base_price, 1 ) );
		$cadence    = self::cadence_suffix( $plan );
		$discount   = self::discount_suffix( $calculator->get_terms(), $base_price );
		$text       = '' === $cadence ? $price : sprintf( '%s %s', $price, $cadence );

		if ( '' === $discount ) {
			return $text;
		}

		return sprintf( '%s (%s)', $text, $discount );
	}

	/**
	 * Price-cadence suffix for a cart/checkout line price (`/ month`, or
	 * `every 2 weeks` above interval 1). Plain text; escape with esc_html().
	 * Matches the customer portal's recurring-summary phrasing.
	 *
	 * @param PlanView $plan Plan being formatted.
	 */
	public static function cadence_suffix( PlanView $plan ): string {
		$terms = BillingTerms::from_plan( $plan );

		return null === $terms ? '' : Formatter::price_cadence( $terms->get_period(), $terms->get_interval() );
	}

	/**
	 * Short customer-facing plan label for a cart line / Store API row: the
	 * frequency read as an adjective (`Monthly`, or `Every 2 weeks` above
	 * interval 1). Post the name/description drop, a plan's identity is its
	 * cadence. Plain text.
	 *
	 * @param PlanView $plan Plan being formatted.
	 */
	public static function plan_label( PlanView $plan ): string {
		$terms = BillingTerms::from_plan( $plan );

		if ( ! $terms ) {
			return '';
		}
		$label = self::format_frequency( $plan );
		if ( $terms->get_max_cycles() ) {
			$label .= sprintf( __( ' for %d payments', 'woocommerce-subscriptions-lite' ), $terms->get_max_cycles() );
		}
		$discount = self::format_terms_discount( PricingTerms::from_plan( $plan ), get_woocommerce_currency() );
		return $discount ? $label . ', ' . html_entity_decode( wp_strip_all_tags( $discount ), ENT_QUOTES, 'UTF-8' ) : $label;
	}

	public static function display_data( PlanView $plan, \WC_Product $product ): array {
		$base = (float) $product->get_price();
		$unit = PriceCalculator::for_plan( $plan )->unit_price( $base, 1 );
		$price = wc_price( wc_get_price_to_display( $product, [ 'price' => $unit ] ) );
		$saves = $unit < $base;
		$terms = BillingTerms::from_plan( $plan );
		return [
			'label' => $saves ? __( 'Subscribe & save', 'woocommerce-subscriptions-lite' ) : __( 'Subscribe', 'woocommerce-subscriptions-lite' ),
			'price' => wp_kses_post( $saves ? wc_format_sale_price( wc_price( wc_get_price_to_display( $product, [ 'price' => $base ] ) ), $price ) : $price ),
			'renewal' => \Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement::wording( 'renewal' ) . ( $terms && $terms->get_max_cycles() ? ' ' . __( 'Your subscription ends after the last payment.', 'woocommerce-subscriptions-lite' ) : '' ),
		];
	}

	/**
	 * Format a plan's billing cadence for the admin panel table's Frequency
	 * column (`Every 3 months`). Plain text.
	 *
	 * @param PlanView $plan Plan being formatted.
	 */
	public static function format_frequency( PlanView $plan ): string {
		$terms = BillingTerms::from_plan( $plan );

		return null === $terms ? '' : Formatter::explicit_cadence( $terms->get_period(), $terms->get_interval() );
	}

	/**
	 * Format a plan's discount for the admin panel table's Discount column.
	 * Returns the placeholder when the plan carries no discount to show.
	 * Carries wc_price() HTML for amount-based discounts.
	 *
	 * @param PlanView $plan       Plan being formatted.
	 * @param float    $base_price Base price the plan applies to.
	 * @return string Discount text; escape with wp_kses_post() when rendering.
	 */
	public static function format_discount( PlanView $plan, float $base_price ): string {
		$suffix = self::discount_suffix( PricingTerms::from_plan( $plan ), $base_price );

		return '' === $suffix ? Formatter::PLACEHOLDER : $suffix;
	}

	/**
	 * Format the discount of saved terms for the admin subscription screen: `10% off`,
	 * `$5.00 off`, or a fixed price as the amount alone, then its limit (`(first cycle)`,
	 * `(3 cycles)`) and a later start (`(from cycle 2)`). '' when there is no discount, or for
	 * BOGO. Carries wc_price() HTML for amounts.
	 *
	 * @param PricingTerms $terms    Saved pricing terms.
	 * @param string       $currency Currency code of the subscription.
	 * @return string Discount text; escape with wp_kses_post() when rendering.
	 */
	public static function format_terms_discount( PricingTerms $terms, string $currency ): string {
		$first = $terms->get_policies()[0] ?? null;
		if ( null === $first ) {
			return '';
		}

		$discount = self::format_adjustment( $first, null, $currency );
		if ( '' === $discount ) {
			return '';
		}

		$starting_cycle = $first['starting_cycle'] ?? 1;
		if ( isset( $first['duration_cycles'] ) ) {
			$discount = self::add_limit( $discount, $first['duration_cycles'], $starting_cycle );
		}

		return self::add_start( $discount, $starting_cycle );
	}

	/**
	 * The frequency read as a customer-facing label: the adjective `Monthly` at
	 * interval 1, else `Every N months`. Unknown periods at interval 1 fall back
	 * to the explicit `Every 1 {period}` form.
	 *
	 * @param string $period   Billing period.
	 * @param int    $interval Periods per cycle.
	 */
	private static function frequency_label( string $period, int $interval ): string {
		if ( 1 === $interval ) {
			switch ( $period ) {
				case 'day':
					return __( 'Daily', 'woocommerce-subscriptions-lite' );
				case 'week':
					return __( 'Weekly', 'woocommerce-subscriptions-lite' );
				case 'month':
					return __( 'Monthly', 'woocommerce-subscriptions-lite' );
				case 'year':
					return __( 'Yearly', 'woocommerce-subscriptions-lite' );
			}
		}

		return sprintf(
			/* translators: 1: billing interval count, 2: pluralized billing period (e.g. "month", "months"). */
			__( 'Every %1$d %2$s', 'woocommerce-subscriptions-lite' ),
			$interval,
			Formatter::period_label( $period, $interval )
		);
	}

	/**
	 * Discount string from the first valid pricing entry, or '' when there is
	 * nothing to show (no entry, zero adjustment, or a price increase).
	 *
	 * Shapes: percentage -> `10% off`; fixed_amount -> `$5.00 off`; price ->
	 * `$8.00 off` only when the replacement price undercuts the base. A
	 * `starting_cycle > 1` appends the `(from cycle N)` qualifier.
	 *
	 * @param PricingTerms $terms      The plan's pricing terms.
	 * @param float        $base_price Base price the plan applies to.
	 */
	private static function discount_suffix( PricingTerms $terms, float $base_price ): string {
		$policies = $terms->get_policies();
		if ( empty( $policies ) ) {
			return '';
		}

		$first  = $policies[0];
		$suffix = self::format_adjustment( $first, $base_price );

		return '' === $suffix ? '' : self::add_start( $suffix, $first['starting_cycle'] ?? 1 );
	}

	/**
	 * One price adjustment: `10% off`, `$5.00 off`, or a fixed price. With a base price, a fixed
	 * price reads as what it takes off the base (nothing for an increase); without one, as the
	 * amount itself. '' for BOGO or an adjustment of nothing.
	 *
	 * @param array{type: string, value: float} $policy     The adjustment.
	 * @param float|null                        $base_price Base price it applies to, if known.
	 * @param string                            $currency   Currency code; '' for the store's.
	 */
	private static function format_adjustment( array $policy, ?float $base_price, string $currency = '' ): string {
		switch ( $policy['type'] ) {
			case PricingTerms::TYPE_PERCENTAGE:
				return self::percentage_off( $policy['value'] );
			case PricingTerms::TYPE_FIXED_AMOUNT:
				return self::amount_off( $policy['value'], $currency );
			case PricingTerms::TYPE_PRICE:
				return null === $base_price
					? wc_price( $policy['value'], [ 'currency' => $currency ] )
					: self::amount_off( $base_price - $policy['value'], $currency );
			default:
				return '';
		}
	}

	/**
	 * Add how many cycles a discount covers: `(first cycle)`, or `(3 cycles)`.
	 *
	 * @param string $discount        Discount text.
	 * @param int    $duration_cycles Cycles it covers.
	 * @param int    $starting_cycle  Cycle it starts at.
	 */
	private static function add_limit( string $discount, int $duration_cycles, int $starting_cycle ): string {
		if ( 1 === $duration_cycles && 1 === $starting_cycle ) {
			/* translators: %s: discount (e.g. "10% off"). */
			return sprintf( __( '%s (first cycle)', 'woocommerce-subscriptions-lite' ), $discount );
		}

		return sprintf(
			/* translators: 1: discount (e.g. "10% off"), 2: number of billing cycles it covers. */
			_n( '%1$s (%2$d cycle)', '%1$s (%2$d cycles)', $duration_cycles, 'woocommerce-subscriptions-lite' ),
			$discount,
			$duration_cycles
		);
	}

	/**
	 * Add the cycle a discount starts at, when that is not the first: `(from cycle 2)`.
	 *
	 * @param string $discount       Discount text.
	 * @param int    $starting_cycle Cycle it starts at.
	 */
	private static function add_start( string $discount, int $starting_cycle ): string {
		if ( $starting_cycle <= 1 ) {
			return $discount;
		}

		return sprintf(
			/* translators: 1: discount (e.g. "10% off"), 2: cycle number the discount starts at. */
			__( '%1$s (from cycle %2$d)', 'woocommerce-subscriptions-lite' ),
			$discount,
			$starting_cycle
		);
	}

	/**
	 * `N% off`, or '' for a zero adjustment. Whole percentages drop their
	 * decimals (`10%`, not `10.0%`); non-whole values keep precision (`12.5%`).
	 *
	 * @param float $value Percentage value.
	 */
	private static function percentage_off( float $value ): string {
		if ( $value <= 0.0 ) {
			return '';
		}

		$formatted = floor( $value ) === $value
			? (string) (int) $value
			: rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );

		return sprintf(
			/* translators: %s: percentage value (e.g. "10" or "12.5"). */
			__( '%s%% off', 'woocommerce-subscriptions-lite' ),
			$formatted
		);
	}

	/**
	 * `{wc_price(amount)} off`, or '' when the amount is not a discount.
	 *
	 * @param float  $amount   Discount amount.
	 * @param string $currency Currency code; the store's when empty.
	 */
	private static function amount_off( float $amount, string $currency = '' ): string {
		if ( $amount <= 0.0 ) {
			return '';
		}

		return sprintf(
			/* translators: %s: wc_price()-formatted discount amount. */
			__( '%s off', 'woocommerce-subscriptions-lite' ),
			wc_price( $amount, [ 'currency' => $currency ] )
		);
	}
}
