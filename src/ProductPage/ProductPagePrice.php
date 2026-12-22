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

use RuntimeException;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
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
		// Empty HTML is a price another plugin hid; keep it hidden.
		if ( '' === $price_html ) {
			return $price_html;
		}
		// A product with no price is not for sale.
		if ( '' === $product->get_price() ) {
			return $price_html;
		}
		// The picker follows the price under the name for simple products; a variable product's is its variation price.
		if ( ! $product->is_type( 'simple' ) ) {
			return $price_html;
		}
		if ( ! is_single( $product->get_id() ) ) {
			return $price_html;
		}
		// Lite does not support plans inside container products, so the items they render keep their price.
		if ( ContainerProducts::is_rendering_items() ) {
			return $price_html;
		}
		// A plan's price passing the same filter is not the price under the name.
		if ( PlanChoicePrices::is_rendering_plan_price() ) {
			return $price_html;
		}

		$resolver = new ProductPlanResolver();
		$plans    = self::get_plans( $resolver, $product->get_id() );
		if ( empty( $plans ) ) {
			return $price_html;
		}

		if ( $resolver->needs_plan( $product->get_id() ) ) {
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

	/**
	 * The plans of a product, in display order; none when they cannot be read, logged once per
	 * request.
	 *
	 * @param ProductPlanResolver $resolver   Plan resolver.
	 * @param int                 $product_id Product id.
	 * @return array<int, PlanView>
	 */
	private static function get_plans( ProductPlanResolver $resolver, int $product_id ): array {
		try {
			return $resolver->get_plans_for_product( $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( 'product:' . $product_id, sprintf( 'ProductPagePrice: failed to read the plans for product %d', $product_id ), $e );
			return [];
		}
	}
}
