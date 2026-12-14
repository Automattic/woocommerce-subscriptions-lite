<?php
/**
 * VariationPlanData - per-variation plan option HTML in variation payloads.
 *
 * Extends WooCommerce's `woocommerce_available_variation` payload with
 * pre-rendered plan option strings computed at each VARIATION's price:
 *
 *   subscriptions_lite: {
 *     option_html: {
 *       <plan_id>: "<span ...>$27.00</span> every 1 month (10% off)",
 *     }
 *   }
 *
 * The picker view module swaps each option's innerHTML from this map on
 * `found_variation` - no client-side price math or string formatting, so
 * {@see PlanOptionFormatter} stays the single source of truth and the swap
 * matches the server-rendered first paint. Mirrors WooCommerce core shipping
 * formatted strings (price_html) in the same payload.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use RuntimeException;
use WC_Product;
use WC_Product_Variation;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Variation-payload filter for the PDP picker.
 */
final class VariationPlanData {

	/**
	 * Per-request cache of resolved plans keyed by parent product id.
	 * WooCommerce serializes every variation's payload in one request, and
	 * the plans belong to the shared parent - without the cache each
	 * variation would re-run the same resolution.
	 *
	 * @var array<int, array<int, \Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView>>
	 */
	private static $plans_cache = [];

	/**
	 * Wire the payload filter. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_available_variation', [ new self(), 'filter_available_variation' ], 10, 3 );
	}

	/**
	 * Append per-plan option HTML to a variation's payload.
	 *
	 * Returns the payload untouched when the parent resolves no plans (the
	 * picker is absent, nothing consumes the map), and when the plans cannot be
	 * read (logged, not cached, so the next variation reads again). Plans
	 * without an id cannot be keyed and are skipped.
	 *
	 * @param array<string, mixed> $data      Variation payload WooCommerce emits.
	 * @param WC_Product           $product   Parent variable product.
	 * @param WC_Product_Variation $variation Variation being serialized.
	 * @return array<string, mixed> Payload with `subscriptions_lite.option_html` appended when applicable.
	 */
	public function filter_available_variation( array $data, WC_Product $product, WC_Product_Variation $variation ): array {
		$product_id = (int) $product->get_id();
		if ( ! array_key_exists( $product_id, self::$plans_cache ) ) {
			try {
				$resolved_plans = ( new ProductPlanResolver() )->get_plans_for_product( $product_id );
			} catch ( RuntimeException $e ) {
				wc_get_logger()->error(
					sprintf( 'VariationPlanData: failed to read the plans of product %d: %s', $product_id, $e->getMessage() ),
					[ 'source' => Package::EXTENSION_SLUG ]
				);
				return $data;
			}
			self::$plans_cache[ $product_id ] = $resolved_plans;
		}

		$plans = self::$plans_cache[ $product_id ];
		if ( empty( $plans ) ) {
			return $data;
		}

		$option_html = [];
		$display = [];
		foreach ( $plans as $plan ) {
			$plan_id = $plan->get_id();
			if ( null === $plan_id ) {
				continue;
			}
			// The view module injects these strings via innerHTML; KSES here
			// is defense-in-depth over the formatter's wc_price() markup.
			$display[ $plan_id ] = PlanOptionFormatter::display_data( $plan, $variation );
			$option_html[ (string) $plan_id ] = wp_kses_post( PlanOptionFormatter::plan_label( $plan ) );
		}

		$data['subscriptions_lite'] = [
			'option_html' => $option_html, 'display' => $display, 'one_time' => wp_kses_post( wc_price( wc_get_price_to_display( $variation ) ) ),
		];

		return $data;
	}
}
