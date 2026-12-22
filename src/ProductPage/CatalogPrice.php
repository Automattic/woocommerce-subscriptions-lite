<?php
/**
 * CatalogPrice - the price HTML of a simple product with plans, in product lists and the
 * other places WooCommerce shows a product's price HTML.
 *
 * A product sold only on plans shows its cheapest plan's price instead of WooCommerce's
 * price; a product sold both ways keeps WooCommerce's price and gains a plan suffix. The
 * wording comes from {@see PlanOptionFormatter}. The product's own page is {@see ProductPagePrice}'s.
 * The items a container product renders ({@see ContainerProducts}), and the plan prices the
 * product page renders ({@see PlanChoicePrices}), keep the HTML they were given.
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
 * Price HTML filter for simple products with plans.
 */
final class CatalogPrice {

	/**
	 * Wire the price HTML filter at priority 99, as the cart's price filter is: the text builds on
	 * the HTML of the earlier filters, and a later one, such as a plugin that hides prices from
	 * guests, has the last word. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_get_price_html', [ new self(), 'get_price_html' ], 99, 2 );
	}

	/**
	 * The product's price HTML, with its plans' prices where they apply. Takes the filter's
	 * untyped arguments and leaves anything other than a string and a product alone.
	 *
	 * @param mixed $price_html Price HTML.
	 * @param mixed $product    Product.
	 * @return mixed
	 */
	public function get_price_html( $price_html, $product ) {
		if ( ! is_string( $price_html ) || ! $product instanceof WC_Product ) {
			return $price_html;
		}

		return $this->get_plan_price_html( $price_html, $product );
	}

	/**
	 * The price HTML for a product: replaced for a product sold only on plans, extended for one
	 * sold both ways, unchanged where the plans' prices do not apply.
	 *
	 * @param string     $price_html Price HTML.
	 * @param WC_Product $product    Product.
	 */
	private function get_plan_price_html( string $price_html, WC_Product $product ): string {
		// Empty HTML is a price another plugin hid; keep it hidden.
		if ( '' === $price_html ) {
			return $price_html;
		}
		// A product with no price is not for sale.
		if ( '' === $product->get_price() ) {
			return $price_html;
		}
		// Lists show plan prices for simple products only; variable products are WOOSUBS-2259.
		if ( ! $product->is_type( 'simple' ) ) {
			return $price_html;
		}
		// The product's own page is ProductPagePrice's: its picker shows the plans.
		if ( is_single( $product->get_id() ) ) {
			return $price_html;
		}
		// A plan's price rendered for the product page is already the plan's.
		if ( PlanChoicePrices::is_rendering_plan_price() ) {
			return $price_html;
		}
		// Lite does not support plans inside container products, so the items they render keep their price.
		if ( ContainerProducts::is_rendering_items() ) {
			return $price_html;
		}

		$resolver = new ProductPlanResolver();
		$plans    = self::get_plans( $resolver, $product->get_id() );
		if ( empty( $plans ) ) {
			return $price_html;
		}

		if ( $resolver->needs_plan( $product->get_id() ) ) {
			return PlanOptionFormatter::format_catalog_price( $plans, $product );
		}

		return $price_html . PlanOptionFormatter::format_catalog_suffix( $plans, $product );
	}

	/**
	 * The plans of a product, in display order ({@see ProductPlanResolver::get_plans_for_product()}
	 * keeps them for the request); none when they cannot be read, logged once per request.
	 *
	 * @param ProductPlanResolver $resolver   Plan resolver.
	 * @param int                 $product_id Product id.
	 * @return array<int, PlanView>
	 */
	private static function get_plans( ProductPlanResolver $resolver, int $product_id ): array {
		try {
			return $resolver->get_plans_for_product( $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( 'product:' . $product_id, sprintf( 'CatalogPrice: failed to read the plans for product %d', $product_id ), $e );
			return [];
		}
	}
}
