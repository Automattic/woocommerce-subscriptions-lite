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
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

defined( 'ABSPATH' ) || exit;

/**
 * PDP plan picker renderer and asset wiring.
 */
final class PlanPicker {

	/**
	 * The picker's Interactivity API store namespace.
	 */
	const STORE_NAMESPACE = 'woocommerce-subscriptions-lite/plan-picker';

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
		$is_variable   = 'variable' === $product->get_type();
		self::seed_server_state();
		// The picker also renders where `is_product()` is false (a `[product_page]` shortcode, a
		// Single Product block on another page), after `wp_enqueue_scripts` ran.
		self::enqueue();

		// A variable product's plan prices come with the chosen variation's data. A price another
		// plugin hid stays hidden for the plans too.
		$plan_choices  = $is_variable ? [] : PlanChoicePrices::get_plan_choices( $plans, $product, ! empty( $product->get_price_html() ) );
		$first_plan_id = (string) reset( $plans )->get_id();
		$labels        = [
			'subscribe'        => __( 'Subscribe', 'woocommerce-subscriptions-lite' ),
			'subscribeAndSave' => __( 'Subscribe & save', 'woocommerce-subscriptions-lite' ),
		];

		ob_start();
		wc_get_template(
			self::TEMPLATE,
			[
				'product'               => $product,
				'plans'                 => $plans,
				'plan_choices'          => $plan_choices,
				'first_plan_id'         => $first_plan_id,
				'labels'                => $labels,
				'subscribe_label'       => self::get_subscribe_label( $plan_choices, $first_plan_id, $labels ),
				'is_variable'           => $is_variable,
				'one_time_allowed'      => $applicability->allows_one_time(),
				'plan_select_label'     => $this->plan_select_label( $product ),
				'renewal_line_html'     => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::RENEWAL_LINE ),
				'fixed_length_plan_ids' => self::get_fixed_length_plan_ids( $plans ),
			],
			'',
			Package::get_path() . '/templates/'
		);

		return (string) ob_get_clean();
	}

	/**
	 * The store's derived state for WordPress's server-side directive processing, which runs on
	 * block themes: without it `data-wp-bind` and `data-wp-text` read undefined state and drop the
	 * server-painted `hidden`, `disabled` and label. Each getter mirrors view.js's on the context.
	 */
	private static function seed_server_state(): void {
		wp_interactivity_state(
			self::STORE_NAMESPACE,
			[
				'isOneTime'         => static function (): bool {
					$context = wp_interactivity_get_context();

					return 'one-time' === ( $context['mode'] ?? '' );
				},
				'isPickerHidden'    => static function (): bool {
					$context = wp_interactivity_get_context();

					return ! empty( $context['isVariable'] ) && empty( $context['variationChosen'] );
				},
				// The express payment agreement under the form, as the server painted it.
				'isAgreementHidden' => static function (): bool {
					$context = wp_interactivity_get_context();

					return ! empty( $context['initiallyHidden'] );
				},
				'isFixedLength'     => static function (): bool {
					$context = wp_interactivity_get_context();

					return in_array( $context['planId'] ?? '', (array) ( $context['fixedLengthPlanIds'] ?? [] ), true );
				},
				'subscribeLabel'    => static function (): string {
					$context = wp_interactivity_get_context();

					return self::get_subscribe_label(
						(array) ( $context['plans'] ?? [] ),
						(string) ( $context['planId'] ?? '' ),
						(array) ( $context['labels'] ?? [] )
					);
				},
			]
		);
	}

	/**
	 * "Subscribe & save" when the selected plan makes the product cheaper, else "Subscribe"; the
	 * first paint and the server-side state both read it here, and view.js mirrors it. A variable
	 * product starts on "Subscribe": its plans are priced once a variation is shown.
	 *
	 * @param array<int|string, mixed> $plan_choices The plan choices, keyed by plan id.
	 * @param string                   $plan_id      Selected plan id.
	 * @param array<string, mixed>     $labels       The `subscribe` and `subscribeAndSave` labels.
	 */
	private static function get_subscribe_label( array $plan_choices, string $plan_id, array $labels ): string {
		return ! empty( $plan_choices[ $plan_id ]['saves'] )
			? (string) ( $labels['subscribeAndSave'] ?? '' )
			: (string) ( $labels['subscribe'] ?? '' );
	}

	/**
	 * The ids of the plans that end after a set number of payments, as the plan select has them.
	 *
	 * @param array<int, PlanView> $plans The product's plans.
	 * @return string[]
	 */
	private static function get_fixed_length_plan_ids( array $plans ): array {
		$plan_ids = [];
		foreach ( $plans as $plan ) {
			$terms = BillingTerms::from_plan( $plan );
			if ( null !== $terms && null !== $terms->get_max_cycles() ) {
				$plan_ids[] = (string) $plan->get_id();
			}
		}

		return $plan_ids;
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
	 * Enqueue the picker's assets early on product singulars, so the stylesheet prints in the
	 * head. Every other page that renders the picker enqueues them as it renders.
	 */
	public function enqueue_assets(): void {
		if ( ! is_product() ) {
			return;
		}

		self::enqueue();
	}

	/**
	 * Enqueue the picker view module and stylesheet; enqueueing again is a no-op.
	 *
	 * The module build externalizes `@wordpress/interactivity` as an
	 * import-mapped dependency (listed in the generated asset file) and emits
	 * the RTL stylesheet variant, registered via the `rtl` style data. A module
	 * or style enqueued while the page body renders prints in the footer.
	 */
	private static function enqueue(): void {
		$asset = Package::get_build_asset( 'modules/plan-picker-view' );

		wp_enqueue_script_module(
			self::MODULE_ID,
			Package::get_url() . '/build/modules/plan-picker-view.js',
			$asset['dependencies'],
			$asset['version']
		);

		wp_enqueue_style(
			self::STYLE_HANDLE,
			Package::get_url() . '/build/modules/style-plan-picker-view.css',
			[],
			$asset['version']
		);
		wp_style_add_data( self::STYLE_HANDLE, 'rtl', 'replace' );
	}
}
