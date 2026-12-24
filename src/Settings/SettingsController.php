<?php
/**
 * SettingsController - REST route of the settings page's record.
 *
 * `GET wc/v3/subscriptions-lite/settings/general` answers `{ id, renewal_gateway_notice }`.
 * WooCommerce's settings screen loads the page's data from it. The notice is escaped HTML,
 * empty when the store needs no warning ({@see RenewalGatewayNotice}).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Settings
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Settings;

use Automattic\WooCommerce\SubscriptionsLite\Admin\RenewalGatewayNotice;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lite settings REST route.
 */
final class SettingsController {

	public const REST_NAMESPACE = 'wc/v3/subscriptions-lite';

	public const ROUTE = '/settings';

	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hook the route registration. Called from the bootstrap on every request
	 * (REST requests are not admin requests).
	 */
	public static function register(): void {
		add_action( 'rest_api_init', [ new self(), 'register_routes' ] );
	}

	/**
	 * Register the settings record's route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE . '/' . SettingsForm::ENTITY_NAME,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_settings' ],
				'permission_callback' => static function (): bool {
					return current_user_can( self::CAPABILITY );
				},
			]
		);
	}

	/**
	 * Get the settings page's record.
	 */
	public function get_settings(): WP_REST_Response {
		return new WP_REST_Response(
			[
				'id'                     => SettingsForm::ENTITY_NAME,
				'renewal_gateway_notice' => RenewalGatewayNotice::is_needed() ? RenewalGatewayNotice::get_message() : '',
			]
		);
	}
}
