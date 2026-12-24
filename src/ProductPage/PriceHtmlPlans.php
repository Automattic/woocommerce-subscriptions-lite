<?php
/**
 * PriceHtmlPlans - the plans of a simple product whose price HTML Lite shows its plans in.
 *
 * The checks {@see CatalogPrice} and {@see ProductPagePrice} share before they change a price
 * HTML: the price is shown and for sale, the product is simple, the HTML is not a container
 * product's item or a plan price {@see PlanChoicePrices} renders, and the product has plans.
 * Which page each of them acts on stays in each class.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use RuntimeException;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Shared price HTML checks of the catalog and product page prices.
 */
final class PriceHtmlPlans {

	/**
	 * The product's plans in display order when its price HTML shows them; none when the HTML
	 * stays as it is, or when the plans cannot be read (logged once per request).
	 *
	 * @param string     $price_html Price HTML.
	 * @param WC_Product $product    Product.
	 * @param string     $log_prefix Class name the read failure is logged under.
	 * @return array<int, PlanView>
	 */
	public static function get_plans( string $price_html, WC_Product $product, string $log_prefix ): array {
		// Empty HTML is a price another plugin hid; keep it hidden.
		if ( '' === $price_html ) {
			return [];
		}
		// A product with no price is not for sale.
		if ( '' === $product->get_price() ) {
			return [];
		}
		// Plan prices show for simple products only: lists show variable products' in WOOSUBS-2259,
		// and on its own page a variable product's plan price is its variation price.
		if ( ! $product->is_type( 'simple' ) ) {
			return [];
		}
		// Lite does not support plans inside container products, so the items they render keep their price.
		if ( ContainerProducts::is_rendering_items() ) {
			return [];
		}
		// A plan's price passing the same filter is already the plan's.
		if ( PlanChoicePrices::is_rendering_plan_price() ) {
			return [];
		}

		$product_id = (int) $product->get_id();
		try {
			return ( new ProductPlanResolver() )->get_plans_for_product( $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( 'product:' . $product_id, sprintf( '%s: failed to read the plans for product %d', $log_prefix, $product_id ), $e );
			return [];
		}
	}
}
