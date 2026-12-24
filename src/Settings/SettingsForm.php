<?php
/**
 * SettingsForm - the fields and layout of Lite's settings page.
 *
 * WooCommerce's Modernized Settings screen shows the page's core-data entity as a form. It
 * takes the fields from WordPress's Entity Fields API and the layout from the entity's view
 * config. JavaScript parts of the fields come from a script module
 * (client/admin-react/settings/fields-module.js).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Settings
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Settings;

use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Settings page form.
 */
final class SettingsForm {

	public const ENTITY_KIND = 'woo_settings_subscriptions';

	/**
	 * Name of the page's entity: the last segment of its path, and its record's id.
	 */
	public const ENTITY_NAME = 'general';

	/**
	 * Path of Lite's settings area on the screen.
	 */
	public const AREA_PATH = '/settings/subscriptions/';

	/**
	 * Admin page slug of WooCommerce's Modernized Settings screen.
	 */
	public const SCREEN_SLUG = 'wc-settings-screen-wp-admin';

	private const FIELDS_MODULE_ID = 'woocommerce-subscriptions-lite/settings-fields';

	/**
	 * Register WordPress hooks. Called from the bootstrap on every request: WordPress also
	 * serves the fields and the layout over REST.
	 */
	public static function register(): void {
		$instance = new self();

		add_action( 'wp_entity_fields_api_init', [ $instance, 'register_fields' ] );
		add_filter( 'get_entity_view_config_woo_settings_subscriptions_general', [ $instance, 'add_form_layout' ] );
	}

	/**
	 * Whether the current request opens a page of Lite's settings area on the screen.
	 */
	public static function is_settings_request(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only compares the page and its path; no state is changed.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		$path = isset( $_GET['p'] ) ? sanitize_text_field( wp_unslash( $_GET['p'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return self::SCREEN_SLUG === $page && 0 === strpos( $path, self::AREA_PATH );
	}

	/**
	 * Register the script module with the JavaScript parts of the fields. Only the settings page
	 * calls it: no other page uses the module.
	 */
	public static function register_script_module(): void {
		$asset_path = Package::get_path() . '/build/modules/settings-fields.asset.php';
		$asset      = is_readable( $asset_path ) ? require $asset_path : [
			'dependencies' => [],
			'version'      => Package::get_version(),
		];

		wp_register_script_module(
			self::FIELDS_MODULE_ID,
			Package::get_url() . '/build/modules/settings-fields.js',
			$asset['dependencies'],
			$asset['version']
		);
	}

	/**
	 * Register the page's fields with WordPress. They have no labels: the layout shows none.
	 *
	 * On every admin page with the editor script, WordPress lists the modules of all registered
	 * fields in the import map and reports the ones that are not registered. Only the settings
	 * page registers this module, so other admin pages get no fields.
	 */
	public function register_fields(): void {
		if ( is_admin() && ! self::is_settings_request() ) {
			return;
		}

		wp_register_entity_fields(
			Package::EXTENSION_SLUG,
			self::ENTITY_KIND,
			self::ENTITY_NAME,
			[
				[
					'id'       => 'renewal_gateway_notice',
					'type'     => 'text',
					'readOnly' => true,
				],
				[ 'id' => 'plans' ],
			],
			self::FIELDS_MODULE_ID
		);
	}

	/**
	 * Lay out the page: the warning, then the plans card.
	 *
	 * @param mixed $config View config container of the page's entity.
	 * @return mixed
	 */
	public function add_form_layout( $config ) {
		if ( ! is_object( $config ) || ! is_callable( [ $config, 'merge' ] ) ) {
			return $config;
		}

		$without_label = [
			'type'          => 'regular',
			'labelPosition' => 'none',
		];

		return $config->merge(
			[
				'form' => [
					'fields' => [
						[
							'id'     => 'renewal_gateway_notice',
							'layout' => $without_label,
						],
						[
							'id'          => 'plans-card',
							'label'       => __( 'Storewide subscription plans', 'woocommerce-subscriptions-lite' ),
							'description' => __( 'Create a set of subscription plans that can be easily added to simple and variable products.', 'woocommerce-subscriptions-lite' ),
							'layout'      => [
								'type'          => 'card',
								'isCollapsible' => false,
							],
							'children'    => [
								[
									'id'     => 'plans',
									'layout' => $without_label,
								],
							],
						],
					],
				],
			],
			1
		);
	}
}
