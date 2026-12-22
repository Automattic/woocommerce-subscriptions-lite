<?php
/**
 * PlanOptionFormatter - plan price, frequency, and discount display strings.
 *
 * The single source of truth for how a selling plan reads on the product
 * surfaces: the PDP picker option text (`$21.60 / month (10% off)`), the
 * catalog price text in product lists (`From: $18.00 / month`, `or subscribe
 * to save 10%`), the admin product-panel table's Frequency and Discount
 * columns, and how a subscription's saved discount reads in its schedule box.
 * Price math and price comparisons live in `Pricing\` ({@see PlanDisplayPrice});
 * this class owns wording, formatting and i18n.
 *
 * Two cadence phrasings, both keyed off the billing interval:
 *  - price cadence (customer price strings): `/ month` at interval 1, else
 *    `every N months` - identical to the customer portal's recurring summary.
 *  - frequency label (the customer-facing plan name): the adjective `Monthly`
 *    at interval 1, else `Every N months`. The admin `format_frequency()`
 *    column stays explicit (`Every 1 month`) so merchants read the exact config.
 *
 * format(), format_discount(), format_terms_discount(), format_catalog_price()
 * and format_catalog_suffix() carry wc_price()'s inline HTML (the wrapping
 * price span), so callers rendering to HTML escape with wp_kses_post(), never
 * esc_html(). format_frequency() is plain text; escape it with esc_html().
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanDisplayPrice;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\Formatter;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Static formatter for plan option and column strings.
 */
final class PlanOptionFormatter {

	/**
	 * Format a picker option's visible text: `{price} {cadence}` plus an optional
	 * ` ({discount})` suffix (`$21.60 / month (10% off)`), priced on the product's
	 * current price at the tax display price. Carries wc_price() HTML.
	 *
	 * @param PlanView   $plan    Plan being formatted.
	 * @param WC_Product $product Product (or variation) the plan applies to.
	 * @return string Option text; escape with wp_kses_post() when rendering.
	 */
	public static function format( PlanView $plan, WC_Product $product ): string {
		$text     = self::price_with_cadence( PlanDisplayPrice::get( $plan, $product ), $plan );
		$discount = self::format_adjustment( PricingTerms::from_plan( $plan )->get_discount(), $product );

		if ( '' === $discount ) {
			return $text;
		}

		return sprintf( '%s (%s)', $text, $discount );
	}

	/**
	 * A plan's price on the product page: the crossed-out price followed by the plan price when a
	 * crossed-out price is given (`wc_format_sale_price()`), else the plan price alone, then the
	 * price suffix as given. No cadence. Unfiltered; the caller decides whether to cross out.
	 * Carries wc_price() HTML.
	 *
	 * @param float      $plan_display_price The plan's price at the tax display price.
	 * @param float|null $crossed_out_price  The one-time price to cross out, or null for none.
	 * @param string     $suffix             The product's price suffix HTML for the plan price.
	 * @return string Price HTML; escape with wp_kses_post() when rendering.
	 */
	public static function format_plan_price( float $plan_display_price, ?float $crossed_out_price, string $suffix ): string {
		$price = null === $crossed_out_price
			? wc_price( $plan_display_price )
			: wc_format_sale_price( $crossed_out_price, $plan_display_price );

		return $price . $suffix;
	}

	/**
	 * Catalog price of a product sold only on plans: the base (cheapest) plan's display price
	 * and cadence (`$18.00 / month`), led by WooCommerce's "From:" text when the product has
	 * several plans, and followed by the store's price display suffix. Carries wc_price() HTML.
	 *
	 * @param array<int, PlanView> $plans   The product's plans in display order; not empty.
	 * @param WC_Product           $product Product the plans apply to.
	 * @return string Price HTML; escape with wp_kses_post() when rendering.
	 */
	public static function format_catalog_price( array $plans, WC_Product $product ): string {
		$prices = new PlanDisplayPrice( $plans, $product );
		$text   = self::price_with_cadence( $prices->get_base_plan_price(), $prices->get_base_plan() );
		if ( count( $plans ) > 1 ) {
			$text = wc_get_price_html_from_text() . $text;
		}

		// WooCommerce's suffix placeholders work on the price before tax display.
		return $text . $product->get_price_suffix( $prices->get_base_plan_unit_price() );
	}

	/**
	 * Catalog suffix of a product sold both ways, after WooCommerce's own price. With two or
	 * more plans that are all discounts: `or subscribe to save 10%` (`up to` when the savings
	 * differ). Otherwise `or $18.00 / month` with one plan, or `available on subscription
	 * from $15.00 / month` with several. Carries wc_price() HTML.
	 *
	 * @param array<int, PlanView> $plans   The product's plans in display order; not empty.
	 * @param WC_Product           $product Product the plans apply to.
	 * @return string Suffix HTML; escape with wp_kses_post() when rendering.
	 */
	public static function format_catalog_suffix( array $plans, WC_Product $product ): string {
		$prices = new PlanDisplayPrice( $plans, $product );
		if ( count( $plans ) > 1 && $prices->has_only_discounts() ) {
			$text = self::saving_text( $prices );
		} else {
			$price = self::price_with_cadence( $prices->get_base_plan_price(), $prices->get_base_plan() );
			$text  = count( $plans ) > 1
				/* translators: %s: wc_price()-formatted plan price, followed by its billing cadence when it has one (e.g. "$15.00 / month"). */
				? sprintf( __( 'available on subscription from %s', 'woocommerce-subscriptions-lite' ), $price )
				/* translators: %s: wc_price()-formatted plan price, followed by its billing cadence when it has one (e.g. "$18.00 / month"). */
				: sprintf( __( 'or %s', 'woocommerce-subscriptions-lite' ), $price );
		}

		return '<small class="wc-subscriptions-lite-catalog-price-suffix"> ' . $text . '</small>';
	}

	/**
	 * `or subscribe to save X`, with `up to` when the savings differ. X is the base plan's
	 * saving: the percentage of a percentage plan, or the saved amount of a fixed amount plan.
	 * When every plan is a discount, the base (cheapest) plan saves the most, so X is the largest.
	 *
	 * @param PlanDisplayPrice $prices The product's plans, all of them discounts.
	 */
	private static function saving_text( PlanDisplayPrice $prices ): string {
		$discount = PricingTerms::from_plan( $prices->get_base_plan() )->get_discount();
		$amount   = null !== $discount && PricingTerms::TYPE_PERCENTAGE === $discount['type']
			/* translators: %s: percentage value (e.g. "10" or "12.5"). */
			? sprintf( __( '%s%%', 'woocommerce-subscriptions-lite' ), self::percentage_number( $discount['value'] ) )
			: wc_price( $prices->get_base_plan_saving() );

		return $prices->has_differing_savings()
			/* translators: %s: largest saving, a percentage (e.g. "20%") or a wc_price()-formatted amount. */
			? sprintf( __( 'or subscribe to save up to %s', 'woocommerce-subscriptions-lite' ), $amount )
			/* translators: %s: saving, a percentage (e.g. "10%") or a wc_price()-formatted amount. */
			: sprintf( __( 'or subscribe to save %s', 'woocommerce-subscriptions-lite' ), $amount );
	}

	/**
	 * `{wc_price(price)} {cadence}`, or the price alone when the plan has no usable cadence.
	 *
	 * @param float    $price Display price.
	 * @param PlanView $plan  Plan whose cadence follows the price.
	 */
	private static function price_with_cadence( float $price, PlanView $plan ): string {
		$formatted = wc_price( $price );
		$cadence   = self::cadence_suffix( $plan );

		return '' === $cadence ? $formatted : sprintf( '%s %s', $formatted, $cadence );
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

		return null === $terms ? '' : self::frequency_label( $terms->get_period(), $terms->get_interval() );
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
	 * @param PlanView $plan Plan being formatted.
	 * @return string Discount text; escape with wp_kses_post() when rendering.
	 */
	public static function format_discount( PlanView $plan ): string {
		$suffix = self::format_adjustment( PricingTerms::from_plan( $plan )->get_discount(), null );

		return '' === $suffix ? Formatter::PLACEHOLDER : $suffix;
	}

	/**
	 * Format the discount of saved terms for the admin subscription screen: `10% off` or
	 * `$5.00 off`. '' when there is no discount.
	 * Carries wc_price() HTML for amounts.
	 *
	 * @param PricingTerms $terms    Saved pricing terms.
	 * @param string       $currency Currency code of the subscription.
	 * @return string Discount text; escape with wp_kses_post() when rendering.
	 */
	public static function format_terms_discount( PricingTerms $terms, string $currency ): string {
		return self::format_adjustment( $terms->get_discount(), null, $currency );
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
	 * The discount: `10% off` or `$5.00 off`. '' for no discount or an adjustment of nothing.
	 *
	 * @param array{type: string, value: float}|null $discount        The discount, or null for none.
	 * @param WC_Product|null                        $display_product Product whose tax display money amounts follow, or null for raw amounts.
	 * @param string                                 $currency        Currency code; '' for the store's.
	 */
	private static function format_adjustment( ?array $discount, ?WC_Product $display_product, string $currency = '' ): string {
		if ( null === $discount ) {
			return '';
		}

		switch ( $discount['type'] ) {
			case PricingTerms::TYPE_PERCENTAGE:
				return self::percentage_off( $discount['value'] );
			case PricingTerms::TYPE_FIXED_AMOUNT:
				return self::amount_off( $discount['value'], $display_product, $currency );
			default:
				return '';
		}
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

		return sprintf(
			/* translators: %s: percentage value (e.g. "10" or "12.5"). */
			__( '%s%% off', 'woocommerce-subscriptions-lite' ),
			self::percentage_number( $value )
		);
	}

	/**
	 * A percentage value as text: whole values drop their decimals (`10`), others keep up to
	 * two (`12.5`).
	 *
	 * @param float $value Percentage value.
	 */
	private static function percentage_number( float $value ): string {
		return floor( $value ) === $value
			? (string) (int) $value
			: rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * `{wc_price(amount)} off`, or '' when the amount is not a discount. With a product,
	 * the amount is shown at that product's tax display price.
	 *
	 * @param float           $amount          Discount amount.
	 * @param WC_Product|null $display_product Product whose tax display the amount follows, or null for the raw amount.
	 * @param string          $currency        Currency code; the store's when empty.
	 */
	private static function amount_off( float $amount, ?WC_Product $display_product, string $currency = '' ): string {
		if ( $amount <= 0.0 ) {
			return '';
		}
		if ( null !== $display_product ) {
			$amount = (float) wc_get_price_to_display( $display_product, [ 'price' => $amount ] );
		}

		return sprintf(
			/* translators: %s: wc_price()-formatted discount amount. */
			__( '%s off', 'woocommerce-subscriptions-lite' ),
			wc_price( $amount, [ 'currency' => $currency ] )
		);
	}
}
