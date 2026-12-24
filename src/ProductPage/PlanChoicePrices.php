<?php
/**
 * PlanChoicePrices - the price HTML of each plan of a product or variation on its page, and
 * whether the plan makes it cheaper.
 *
 * A plan's price is calculated from the product's current price (`get_price()`, every price filter
 * applied) and the plan, then shown at WooCommerce's tax display price with the store's price suffix.
 * No plan is set on the product, and `woocommerce_get_price_html` is not applied, so callers check
 * whether another plugin hid the product's price.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanDisplayPrice;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * Per-plan price HTML and "saves" answers for the product page.
 */
final class PlanChoicePrices {

	/**
	 * Each plan's price HTML and whether it makes the product cheaper, keyed by plan id in display
	 * order (a JSON object, as no plan id is 0); a plan without an id is skipped. `price_html` is
	 * '' when the product has no price or `$with_price_html` is false, and `saves` is still worked
	 * out.
	 *
	 * @param array<int, PlanView> $plans           The product's plans in display order.
	 * @param WC_Product           $product         Product or variation the plans apply to.
	 * @param bool                 $with_price_html Whether to render the price HTML; false when the product's own price is hidden.
	 * @return array<int, array{price_html: string, saves: bool}> Price HTML safe to inject with innerHTML.
	 */
	public static function get_plan_choices( array $plans, WC_Product $product, bool $with_price_html = true ): array {
		$product_price = $product->get_price();
		// A product with no price is not for sale.
		$is_for_sale    = '' !== $product_price;
		$one_time_price = $is_for_sale ? self::to_display( $product, (float) $product_price ) : 0.0;

		$choices = [];
		foreach ( $plans as $plan ) {
			$plan_id = $plan->get_id();
			if ( null === $plan_id ) {
				continue;
			}
			$choices[ $plan_id ] = [
				'price_html' => '',
				'saves'      => false,
			];
			if ( ! $is_for_sale ) {
				continue;
			}

			$unit_price = PriceCalculator::for_plan( $plan )->unit_price( (float) $product_price );
			$plan_price = self::to_display( $product, $unit_price );
			$saves      = PlanDisplayPrice::is_lower_display_price( $plan_price, $one_time_price );

			$choices[ $plan_id ]['saves'] = $saves;
			if ( $with_price_html ) {
				// WooCommerce's suffix placeholders work on the price before tax display.
				$suffix = self::to_string( $product->get_price_suffix( $unit_price ) );
				$html   = PlanOptionFormatter::format_plan_price( $plan_price, $saves ? $one_time_price : null, $suffix );

				$choices[ $plan_id ]['price_html'] = self::kses_price( $html );
			}
		}

		return $choices;
	}

	/**
	 * One plan's price HTML; '' when the product has no price.
	 *
	 * @param PlanView   $plan    Plan.
	 * @param WC_Product $product Product or variation the plan applies to.
	 * @return string Price HTML safe to inject with innerHTML.
	 */
	public static function get_plan_price_html( PlanView $plan, WC_Product $product ): string {
		$choices = self::get_plan_choices( [ $plan ], $product );

		return $choices[ $plan->get_id() ]['price_html'] ?? '';
	}

	/**
	 * An amount on the product at the tax display price.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param float      $amount  Amount before tax display.
	 */
	private static function to_display( WC_Product $product, float $amount ): float {
		return (float) wc_get_price_to_display( $product, [ 'price' => $amount ] );
	}

	/**
	 * Price HTML reduced to post markup, plus the `<bdi>` and `translate` that wc_price() prints
	 * and the post allowlist lacks. The browser injects this HTML with innerHTML.
	 *
	 * @param string $html Price HTML.
	 */
	private static function kses_price( string $html ): string {
		$allowed_html                      = wp_kses_allowed_html( 'post' );
		$allowed_html['bdi']               = [];
		$allowed_html['span']['translate'] = true;

		return wp_kses( $html, $allowed_html );
	}

	/**
	 * A filter result as a string, as WooCommerce concatenates it: scalars and Stringable objects
	 * convert, anything else is ''.
	 *
	 * @param mixed $value Filter result.
	 */
	private static function to_string( $value ): string {
		if ( is_scalar( $value ) || ( is_object( $value ) && method_exists( $value, '__toString' ) ) ) {
			return (string) $value;
		}

		return '';
	}
}
