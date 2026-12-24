<?php
/**
 * ProductPagePrice - the price under a simple product's name on its own page.
 *
 * The price is wrapped in a marker the plan picker's script finds, in classic and block themes
 * alike, to show the selected choice's price. A product sold only on subscription shows its first
 * plan's price, the plan the picker selects first, rendered by {@see PlanChoicePrices}. Product
 * lists and other pages are {@see CatalogPrice}'s.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Price HTML filter for a simple product with plans on its own page.
 */
final class ProductPagePrice {

	/**
	 * The marker's class, which the plan picker's script looks for.
	 */
	private const MARKER_CLASS = 'wc-subscriptions-lite-product-price';

	/**
	 * Wire the price HTML filter last (`PHP_INT_MAX`), so the marker wraps the fully filtered HTML
	 * and the first plan's HTML, filtered on its own, replaces it whole. Called once from the
	 * bootstrap.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_get_price_html', [ new self(), 'get_price_html' ], PHP_INT_MAX, 2 );
	}

	/**
	 * The product's price HTML on its own page, marked. Takes the filter's untyped arguments and
	 * leaves anything other than a string and a product alone.
	 *
	 * @param mixed $price_html Price HTML.
	 * @param mixed $product    Product.
	 * @return mixed
	 */
	public function get_price_html( $price_html, $product ) {
		if ( ! is_string( $price_html ) || ! $product instanceof WC_Product ) {
			return $price_html;
		}

		return $this->get_marked_price_html( $price_html, $product );
	}

	/**
	 * The marked price HTML of a simple product with plans on its own page; any other price HTML
	 * unchanged.
	 *
	 * @param string     $price_html Price HTML.
	 * @param WC_Product $product    Product.
	 */
	private function get_marked_price_html( string $price_html, WC_Product $product ): string {
		// Other pages are CatalogPrice's.
		if ( ! is_single( $product->get_id() ) ) {
			return $price_html;
		}

		$plans = PriceHtmlPlans::get_plans( $price_html, $product, 'ProductPagePrice' );
		if ( empty( $plans ) ) {
			return $price_html;
		}

		if ( ( new ProductPlanResolver() )->needs_plan( $product->get_id() ) ) {
			$price_html = PlanChoicePrices::get_plan_price_html( reset( $plans ), $product );
			if ( '' === $price_html ) {
				return $price_html;
			}
		}

		return sprintf(
			'<span class="%1$s" data-wcsl-product-id="%2$s" aria-live="polite">%3$s</span>',
			self::MARKER_CLASS,
			esc_attr( (string) $product->get_id() ),
			$price_html
		);
	}
}
