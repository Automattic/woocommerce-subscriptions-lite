<?php
/**
 * PlanChoicePrices - the price HTML of each plan of a product or variation on its page, and
 * whether the plan makes it cheaper.
 *
 * A plan's price is rendered through WooCommerce's price chain, as the cart charges it: the plan
 * is set on a clone of the product through {@see PlanPriceFilter}, inside the price filters at
 * priority 99, so other plugins' earlier filters set the base and later ones apply to the plan
 * price. The HTML then passes `woocommerce_get_price_html` with the clone, so a callback that
 * reads `$product->get_price()` sees the plan price. The shared product object never changes.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanDisplayPrice;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanPriceFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Per-plan price HTML and "saves" answers for the product page.
 */
final class PlanChoicePrices {

	/**
	 * The price filter that prices the clones, created on first use.
	 *
	 * @var PlanPriceFilter|null
	 */
	private static $filter;

	/**
	 * How many plan price renders are applying `woocommerce_get_price_html`.
	 *
	 * @var int
	 */
	private static $open_renders = 0;

	/**
	 * Each plan's price HTML and whether it makes the product cheaper, keyed by plan id in display
	 * order (a JSON object, as no plan id is 0); a plan without an id is skipped. `price_html` is
	 * '' when the product has no price or `$with_price_html` is false, and `saves` is still worked
	 * out. The one-time price and the clone are worked out once for all plans.
	 *
	 * @param array<int, PlanView> $plans           The product's plans in display order.
	 * @param WC_Product           $product         Product or variation the plans apply to.
	 * @param bool                 $with_price_html Whether to render the price HTML.
	 * @return array<int, array{price_html: string, saves: bool}> Price HTML already passed through wp_kses_post().
	 */
	public static function get_plan_choices( array $plans, WC_Product $product, bool $with_price_html = true ): array {
		// A product with no price is not for sale.
		$is_for_sale    = '' !== $product->get_price();
		$one_time_price = $is_for_sale ? (float) wc_get_price_to_display( $product ) : 0.0;
		$clone          = clone $product;

		$choices = [];
		foreach ( $plans as $plan ) {
			$plan_id = $plan->get_id();
			if ( null === $plan_id ) {
				continue;
			}
			$choices[ $plan_id ] = $is_for_sale
				? self::get_choice( $plan, $clone, $one_time_price, $with_price_html )
				: [
					'price_html' => '',
					'saves'      => false,
				];
		}

		return $choices;
	}

	/**
	 * One plan's price HTML after `woocommerce_get_price_html`; '' when the product has no price
	 * or a filter hid it.
	 *
	 * @param PlanView   $plan    Plan.
	 * @param WC_Product $product Product or variation the plan applies to.
	 * @return string Price HTML, already passed through wp_kses_post().
	 */
	public static function get_plan_price_html( PlanView $plan, WC_Product $product ): string {
		$choices = self::get_plan_choices( [ $plan ], $product );

		return $choices[ $plan->get_id() ]['price_html'] ?? '';
	}

	/**
	 * Whether a plan price is being passed through `woocommerce_get_price_html`, so the price
	 * HTML filters that rewrite a product's own price leave it alone.
	 */
	public static function is_rendering_plan_price(): bool {
		return self::$open_renders > 0;
	}

	/**
	 * One plan's choice, priced on the product's clone. The plan is released in a `finally`, so a
	 * filter that throws leaves it unset.
	 *
	 * @param PlanView   $plan            Plan.
	 * @param WC_Product $priced          Clone of the product or variation the plan applies to.
	 * @param float      $one_time_price  The product's one-time display price.
	 * @param bool       $with_price_html Whether to render the price HTML.
	 * @return array{price_html: string, saves: bool}
	 */
	private static function get_choice( PlanView $plan, WC_Product $priced, float $one_time_price, bool $with_price_html ): array {
		$filter = self::get_filter();
		$filter->set_plan( $priced, $plan );
		try {
			$plan_price = (float) wc_get_price_to_display( $priced );
			$saves      = PlanDisplayPrice::is_lower_display_price( $plan_price, $one_time_price );
			$price_html = $with_price_html
				? self::get_price_html( $priced, $plan_price, $saves ? $one_time_price : null )
				: '';
		} finally {
			$filter->remove_plan( $priced );
		}

		return [
			'price_html' => $price_html,
			'saves'      => $saves,
		];
	}

	/**
	 * The plan price HTML after `woocommerce_get_price_html`, which runs inside the render mark,
	 * released in a `finally`. The HTML is injected with innerHTML in the browser, so it passes
	 * wp_kses_post() here, once for every caller.
	 *
	 * @param WC_Product $priced             Clone with the plan set.
	 * @param float      $plan_price         The plan's display price.
	 * @param float|null $crossed_out_price  The one-time price to cross out, or null.
	 */
	private static function get_price_html( WC_Product $priced, float $plan_price, ?float $crossed_out_price ): string {
		$html = PlanOptionFormatter::format_plan_price( $plan_price, $crossed_out_price, self::to_string( $priced->get_price_suffix() ) );

		++self::$open_renders;
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own price HTML filter, applied as get_price_html() does.
			$filtered = apply_filters( 'woocommerce_get_price_html', $html, $priced );
		} finally {
			--self::$open_renders;
		}

		return wp_kses_post( self::to_string( $filtered ) );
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

	/**
	 * The request's price filter, registered on the price filters when it is not (tests and other
	 * code may reset the hook table, so registration is checked, not remembered).
	 */
	private static function get_filter(): PlanPriceFilter {
		if ( null === self::$filter ) {
			self::$filter = new PlanPriceFilter();
		}
		if ( false === has_filter( 'woocommerce_product_get_price', [ self::$filter, 'get_price' ] ) ) {
			self::$filter->register();
		}

		return self::$filter;
	}
}
