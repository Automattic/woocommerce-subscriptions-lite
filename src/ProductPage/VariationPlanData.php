<?php
/**
 * VariationPlanData - per-variation plan prices in variation payloads.
 *
 * Extends WooCommerce's `woocommerce_available_variation` payload, on both of its paths (the
 * data embedded in the variations form and the per-variation AJAX fetch), with each plan's
 * price HTML for the variation and whether the plan makes it cheaper, rendered by
 * {@see PlanChoicePrices}:
 *
 *   subscriptions_lite: {
 *     plans: {
 *       <plan_id>: { price_html: "<span class=\"price\">...</span>", saves: true },
 *     }
 *   }
 *
 * The picker view module swaps the selected plan's `price_html` into the variation price on
 * `show_variation`, as WooCommerce ships its own `price_html` in the same payload. When
 * WooCommerce shows no variation price (an empty `price_html`), no plan price is rendered and
 * `saves` alone is carried, for the label.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use RuntimeException;
use WC_Product;
use WC_Product_Variation;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Variation-payload filter for the PDP picker.
 */
final class VariationPlanData {

	/**
	 * Wire the payload filter. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_available_variation', [ new self(), 'filter_available_variation' ], 10, 3 );
	}

	/**
	 * Append the per-plan prices to a variation's payload.
	 *
	 * Returns the payload untouched when the parent resolves no plans (the
	 * picker is absent, nothing consumes the map), and when the plans cannot be
	 * read (logged once per product; the next variation reads again). The
	 * resolver keeps the plan list for the request, so a parent's variations
	 * share one read. Plans without an id cannot be keyed and are skipped.
	 *
	 * @param array<string, mixed> $data      Variation payload WooCommerce emits.
	 * @param WC_Product           $product   Parent variable product.
	 * @param WC_Product_Variation $variation Variation being serialized.
	 * @return array<string, mixed> Payload with `subscriptions_lite.plans` appended when applicable.
	 */
	public function filter_available_variation( array $data, WC_Product $product, WC_Product_Variation $variation ): array {
		$product_id = (int) $product->get_id();
		try {
			$plans = ( new ProductPlanResolver() )->get_plans_for_product( $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( 'product:' . $product_id, sprintf( 'VariationPlanData: failed to read the plans for product %d', $product_id ), $e );
			return $data;
		}

		if ( empty( $plans ) ) {
			return $data;
		}

		// WooCommerce shows no variation price in the form: nothing to follow the plan.
		if ( empty( $data['price_html'] ) ) {
			$data['subscriptions_lite'] = [
				'plans' => PlanChoicePrices::get_plan_choices( $plans, $variation, false ),
			];

			return $data;
		}

		$choices = PlanChoicePrices::get_plan_choices( $plans, $variation );
		foreach ( $choices as $plan_id => $choice ) {
			if ( '' === $choice['price_html'] ) {
				continue;
			}
			// Wrapped as WooCommerce wraps its own `price_html`. The view module injects it via
			// innerHTML; KSES here is defense-in-depth over the filtered price HTML.
			$choices[ $plan_id ]['price_html'] = wp_kses_post( '<span class="price">' . $choice['price_html'] . '</span>' );
		}

		$data['subscriptions_lite'] = [
			'plans' => $choices,
		];

		return $data;
	}
}
