<?php
/**
 * PlanPicker - the PDP plan picker on the add-to-cart form.
 *
 * Renders the one-time vs subscribe choice and the plan select on
 * `woocommerce_before_add_to_cart_button` for simple and variable products
 * that resolve at least one selling plan. The markup is a server-rendered,
 * theme-overridable template (templates/single-product/plan-picker.php); its
 * behavior rides on the `woocommerce-subscriptions-lite/plan-picker`
 * Interactivity API store built to `build/modules/plan-picker-view.js`. The
 * chosen plan posts as `_wcsl_selling_plan_id` - the key the checkout slice reads.
 *
 * Plans and applicability come from Lite's own applicability layer -
 * {@see \Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver}
 * and {@see \Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore}
 * over the engine's plans catalog.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\ProductPage
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\ProductPage;

use RuntimeException;
use WC_Product;
use WC_Product_Variable;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * PDP plan picker renderer and asset wiring.
 */
final class PlanPicker {

	/**
	 * Script-module id for the Interactivity API view module.
	 */
	const MODULE_ID = 'woocommerce-subscriptions-lite/plan-picker-view';

	/**
	 * Handle for the picker's structural stylesheet.
	 */
	const STYLE_HANDLE = 'wc-subscriptions-lite-plan-picker';

	/**
	 * Template rendered into the add-to-cart form.
	 */
	const TEMPLATE = 'single-product/plan-picker.php';

	/**
	 * Wire the render and asset hooks. Called once from the bootstrap.
	 *
	 * WooCommerce core fires `woocommerce_before_add_to_cart_button` inside
	 * the add-to-cart form for both simple and variable products (classic,
	 * block, and shortcode product pages alike), so the picker's fields
	 * always post with the form.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_before_add_to_cart_button', [ $instance, 'print_picker' ] );
		add_action( 'wp_enqueue_scripts', [ $instance, 'enqueue_assets' ] );
	}

	/**
	 * Echo the picker for the product being rendered.
	 */
	public function print_picker(): void {
		global $product;

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The template escapes every value it prints.
		echo $this->render( $product );
	}

	/**
	 * Render the picker for a product.
	 *
	 * Returns the empty string when there is nothing to render - unsupported
	 * product type, no resolved plans, or plans that cannot be read (logged) - and
	 * never emits whitespace, so products sold one-time only are untouched.
	 *
	 * @param WC_Product $product Product the PDP is rendering.
	 * @return string Picker HTML, or '' when nothing should render.
	 */
	public function render( WC_Product $product ): string {
		if ( ! in_array( $product->get_type(), ApplicabilityStore::SUPPORTED_PRODUCT_TYPES, true ) ) {
			return '';
		}

		$product_id = (int) $product->get_id();

		try {
			$plans = ( new ProductPlanResolver() )->get_plans_for_product( $product_id );
		} catch ( RuntimeException $e ) {
			wc_get_logger()->error(
				sprintf( 'PlanPicker: failed to read the plans of product %d: %s', $product_id, $e->getMessage() ),
				[ 'source' => Package::EXTENSION_SLUG ]
			);
			return '';
		}
		if ( empty( $plans ) ) {
			return '';
		}

		$applicability = ( new ApplicabilityStore() )->get( $product_id );

		ob_start();
		wc_get_template(
			self::TEMPLATE,
			[
				'product'           => $product,
				'plans'             => $plans,
				// A variable product seeds the first paint from its cheapest visible
				// variation; variation selection swaps in the per-variation strings
				// from the variation payload.
				'price_product'     => $this->get_price_product( $product ),
				'is_variable'       => 'variable' === $product->get_type(),
				'one_time_allowed'  => $applicability->allows_one_time(),
				'plan_select_label' => $this->plan_select_label( $product ),
			],
			'',
			Package::get_path() . '/templates/'
		);

		return (string) ob_get_clean();
	}

	/**
	 * The product whose price seeds the option strings: for a variable product its cheapest
	 * visible variation, so tax follows that variation's tax class; otherwise the product.
	 *
	 * @param WC_Product $product Product the picker is rendering.
	 */
	private function get_price_product( WC_Product $product ): WC_Product {
		if ( ! $product instanceof WC_Product_Variable ) {
			return $product;
		}

		// Visible variations' prices, sorted cheapest first.
		$prices       = $product->get_variation_prices( true );
		$variation_id = array_key_first( $prices['price'] ?? [] );
		$variation    = null === $variation_id ? null : wc_get_product( $variation_id );

		return $variation instanceof WC_Product ? $variation : $product;
	}

	/**
	 * The plan select's label, by fulfillment type.
	 *
	 * Physical products read "Deliver:" - the plan sets how often the product
	 * ships. Virtual products read "Renew:" - nothing ships, access renews.
	 * Variable products always read "Deliver:": WooCommerce hardcodes
	 * `WC_Product_Variable::get_virtual()` to false (virtual-ness lives on the
	 * variations), and the label paints once at render - it is not re-resolved
	 * per selected variation.
	 *
	 * @param WC_Product $product Product the picker is rendering.
	 * @return string Translated, colon-terminated label text.
	 */
	private function plan_select_label( WC_Product $product ): string {
		return $product->is_virtual()
			? __( 'Renew:', 'woocommerce-subscriptions-lite' )
			: __( 'Deliver:', 'woocommerce-subscriptions-lite' );
	}

	/**
	 * Enqueue the picker view module and stylesheet on product singulars only.
	 *
	 * The module build externalizes `@wordpress/interactivity` as an
	 * import-mapped dependency (listed in the generated asset file) and emits
	 * the RTL stylesheet variant, registered via the `rtl` style data.
	 */
	public function enqueue_assets(): void {
		if ( ! is_product() ) {
			return;
		}

		$asset_path = Package::get_path() . '/build/modules/plan-picker-view.asset.php';
		$asset      = is_readable( $asset_path ) ? (array) include $asset_path : [];
		$version    = isset( $asset['version'] ) ? (string) $asset['version'] : Package::get_version();

		wp_enqueue_script_module(
			self::MODULE_ID,
			Package::get_url() . '/build/modules/plan-picker-view.js',
			isset( $asset['dependencies'] ) ? (array) $asset['dependencies'] : [],
			$version
		);

		wp_enqueue_style(
			self::STYLE_HANDLE,
			Package::get_url() . '/build/modules/style-plan-picker-view.css',
			[],
			$version
		);
		wp_style_add_data( self::STYLE_HANDLE, 'rtl', 'replace' );
	}
}
