<?php
/**
 * Lite's settings page on WooCommerce's Modernized Settings screen.
 *
 * The screen shows one page per core-data entity of kind `woo_settings_<area>`, at
 * `/settings/<area>/<name>`. This class turns the screen on for Lite's page and loads the script
 * that adds the entity; {@see SettingsForm} holds its fields and layout, {@see SettingsController}
 * serves its record. The Subscriptions tab of WooCommerce > Settings leads to the page.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanOrder;
use Automattic\WooCommerce\SubscriptionsLite\Plans\OffSaleProductsController;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanOrderController;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Settings\SettingsController;
use Automattic\WooCommerce\SubscriptionsLite\Settings\SettingsForm;

defined( 'ABSPATH' ) || exit;

/**
 * Subscriptions settings page.
 */
final class SettingsPage {

	/**
	 * Slug of the WooCommerce settings tab that leads to the page.
	 *
	 * Matches the premium plugin's tab slug so the URL and UX line up.
	 */
	const TAB_SLUG = 'subscriptions';

	/**
	 * Path of Lite's settings area on the screen.
	 */
	private const AREA_PATH = '/settings/subscriptions/';

	/**
	 * Admin page slug of WooCommerce's Modernized Settings screen.
	 */
	private const SCREEN_SLUG = 'wc-settings-screen-wp-admin';

	/**
	 * WooCommerce feature flag that makes the screen available.
	 */
	private const SCREEN_FEATURE = 'experimental-admin-screens';

	private const MIN_WP_VERSION = '7.2';

	private const MIN_WC_VERSION = '11.4';

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-admin-react';

	/**
	 * Register WordPress hooks. Must run before `plugins_loaded` priority 10, when WooCommerce
	 * reads the feature flag to decide whether to load the screen.
	 */
	public static function register(): void {
		$instance = new self();

		add_filter( 'woocommerce_admin_features', [ $instance, 'add_screen_feature' ] );
		add_action( 'wc-settings-screen-wp-admin_init', [ $instance, 'enqueue_assets' ] );

		add_filter( 'woocommerce_settings_tabs_array', [ $instance, 'add_settings_tab' ], 50 );
		// Before WooCommerce's own callback, which prepares the tab for display.
		add_action( 'load-woocommerce_page_wc-settings', [ $instance, 'redirect_from_tab' ], 5 );
		add_action( 'woocommerce_settings_subscriptions', [ $instance, 'render_tab' ] );
	}

	/**
	 * Turn the screen on for requests to Lite's settings area only. Other plugins read the
	 * same flag to replace their own settings pages, so it stays as it is everywhere else.
	 *
	 * @param mixed $features Enabled WooCommerce admin features.
	 * @return array Features, with the screen's on Lite's settings pages.
	 */
	public function add_screen_feature( $features ): array {
		$features = is_array( $features ) ? $features : [];
		if ( self::is_settings_request() ) {
			$features[] = self::SCREEN_FEATURE;
		}

		return $features;
	}

	/**
	 * Load the page's scripts and styles. The screen fires this for every settings area.
	 */
	public function enqueue_assets(): void {
		if ( ! self::is_settings_request() ) {
			return;
		}

		SettingsForm::register_script_module();

		$asset_path = Package::get_path() . '/build/scripts/admin-react.asset.php';
		$asset      = is_readable( $asset_path ) ? require $asset_path : [
			'dependencies' => [],
			'version'      => Package::get_version(),
		];

		// `wp-core-data` is where the script adds the page's entity. `wc-settings` makes
		// WooCommerce print window.wcSettings (store currency, locale, etc.); the client
		// reads currency from there instead of a duplicated payload.
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Package::get_url() . '/build/scripts/admin-react.js',
			array_merge( $asset['dependencies'], [ 'wp-core-data', 'wc-settings' ] ),
			$asset['version'],
			true
		);

		wp_set_script_translations(
			self::SCRIPT_HANDLE,
			'woocommerce-subscriptions-lite',
			Package::get_path() . '/languages'
		);

		$this->add_script_config(
			'wcSubscriptionsLiteSettings',
			[
				'entity' => [
					'kind'    => SettingsForm::ENTITY_KIND,
					'name'    => SettingsForm::ENTITY_NAME,
					'label'   => __( 'Subscriptions', 'woocommerce-subscriptions-lite' ),
					'baseURL' => '/' . SettingsController::REST_NAMESPACE . SettingsController::ROUTE,
					'meta'    => [
						// The first breadcrumb. Not the Subscriptions tab, which redirects here.
						'section' => [
							'label' => __( 'Settings', 'woocommerce-subscriptions-lite' ),
							'url'   => 'admin.php?page=wc-settings',
						],
					],
				],
			]
		);
		$this->add_script_config(
			'wcSubscriptionsLitePlans',
			[
				'restBase'            => '/wc/v3/subscriptions-engine/plans',
				'orderPath'           => '/' . PlanOrderController::REST_NAMESPACE . PlanOrderController::ROUTE,
				'offSaleProductsPath' => '/' . OffSaleProductsController::REST_NAMESPACE . OffSaleProductsController::ROUTE,
				'planOrder'           => ( new PlanOrder() )->get(),
				'extensionSlug'       => 'woocommerce-subscriptions-lite',
				'definitions'         => $this->get_plan_data_definitions(),
			]
		);

		wp_enqueue_style(
			self::SCRIPT_HANDLE,
			Package::get_url() . '/build/scripts/style-admin-react.css',
			[ 'wp-components' ],
			$asset['version']
		);
		wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );
	}

	/**
	 * Add the Subscriptions tab to the WooCommerce settings tabs.
	 *
	 * @param array<string,string> $tabs Existing settings tabs.
	 * @return array<string,string> Tabs including the Subscriptions tab.
	 */
	public function add_settings_tab( array $tabs ): array {
		$tabs[ self::TAB_SLUG ] = __( 'Subscriptions', 'woocommerce-subscriptions-lite' );

		return $tabs;
	}

	/**
	 * Open the settings page instead of the Subscriptions tab, on a site that has the screen.
	 */
	public function redirect_from_tab(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the tab only to pick the page; no state is changed.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( self::TAB_SLUG !== $tab || ! self::is_screen_supported() ) {
			return;
		}

		$path = self::AREA_PATH . SettingsForm::ENTITY_NAME;
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SCREEN_SLUG . '&p=' . rawurlencode( $path ) ) );
		exit;
	}

	/**
	 * Say which versions the settings need. Only a site without the screen shows the tab:
	 * WordPress does not enforce the WooCommerce version in the plugin header.
	 */
	public function render_tab(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce-owned global read by the settings template; the tab has nothing to save.
		$GLOBALS['hide_save_button'] = true;

		wp_admin_notice(
			sprintf(
				/* translators: 1: WordPress version, 2: WooCommerce version. */
				esc_html__( 'Subscription settings need WordPress %1$s and WooCommerce %2$s or later. Update them to manage your subscription plans.', 'woocommerce-subscriptions-lite' ),
				self::MIN_WP_VERSION,
				self::MIN_WC_VERSION
			),
			[
				'type'               => 'warning',
				'additional_classes' => [ 'inline' ],
			]
		);
	}

	/**
	 * Whether the current request opens a page of Lite's settings area on the screen.
	 */
	private static function is_settings_request(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only compares the page and its path; no state is changed.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		$path = isset( $_GET['p'] ) ? sanitize_text_field( wp_unslash( $_GET['p'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return self::SCREEN_SLUG === $page && 0 === strpos( $path, self::AREA_PATH );
	}

	/**
	 * Whether WordPress and WooCommerce are recent enough to show the page.
	 */
	private static function is_screen_supported(): bool {
		return function_exists( 'wp_register_entity_fields' )
			&& version_compare( WC()->version, self::MIN_WC_VERSION, '>=' );
	}

	/**
	 * Print a config object on `window` before the page's script.
	 *
	 * @param string $name   Property name on `window`.
	 * @param array  $config Config.
	 */
	private function add_script_config( string $name, array $config ): void {
		$json = wp_json_encode( $config );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.' . $name . ' = ' . ( false === $json ? '{}' : $json ) . ';',
			'before'
		);
	}

	/**
	 * Get the plan data definitions.
	 *
	 * @return array
	 */
	protected function get_plan_data_definitions(): array {
		return [
			'billing_units' => [
				[
					'value'    => 'day',
					'label'    => __( 'Day', 'woocommerce-subscriptions-lite' ),
					'singular' => __( 'day', 'woocommerce-subscriptions-lite' ),
					'plural'   => __( 'days', 'woocommerce-subscriptions-lite' ),
				],
				[
					'value'    => 'week',
					'label'    => __( 'Week', 'woocommerce-subscriptions-lite' ),
					'singular' => __( 'week', 'woocommerce-subscriptions-lite' ),
					'plural'   => __( 'weeks', 'woocommerce-subscriptions-lite' ),
				],
				[
					'value'    => 'month',
					'label'    => __( 'Month', 'woocommerce-subscriptions-lite' ),
					'singular' => __( 'month', 'woocommerce-subscriptions-lite' ),
					'plural'   => __( 'months', 'woocommerce-subscriptions-lite' ),
				],
				[
					'value'    => 'year',
					'label'    => __( 'Year', 'woocommerce-subscriptions-lite' ),
					'singular' => __( 'year', 'woocommerce-subscriptions-lite' ),
					'plural'   => __( 'years', 'woocommerce-subscriptions-lite' ),
				],
			],
			'pricing_types' => [
				[
					'value' => PricingTerms::TYPE_PERCENTAGE,
					'label' => __( 'Percentage', 'woocommerce-subscriptions-lite' ),
				],
				[
					'value' => PricingTerms::TYPE_FIXED_AMOUNT,
					'label' => __( 'Fixed amount', 'woocommerce-subscriptions-lite' ),
				],
			],
		];
	}
}
