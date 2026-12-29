<?php
/**
 * SettingsController - REST route of the settings page's record.
 *
 * WooCommerce's settings screen loads the page's data from
 * `wc/v3/subscriptions-lite/settings/general` and saves the edited fields to it. The record has:
 * - `renewal_gateway_notice`: escaped HTML, empty when the store needs no warning
 *   ({@see RenewalGatewayNotice}). Read-only.
 * - `agreement_checkbox`: whether shoppers must tick a checkbox to agree to the subscription terms
 *   ({@see AgreementCheckboxSetting}).
 * - one property per editable text, by text id ({@see TermsAgreementTexts}).
 * - `default_texts`: the default of each text, for "Reset to default". Read-only.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Settings
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Settings;

use Automattic\WooCommerce\SubscriptionsLite\Admin\RenewalGatewayNotice;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementCheckboxSetting;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use WP_Error;
use WP_REST_Request;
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

	// In characters, as for subscription notes.
	private const MAX_TEXT_LENGTH = 2000;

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
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_settings' ],
					'permission_callback' => [ $this, 'can_manage_settings' ],
				],
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'update_settings' ],
					'permission_callback' => [ $this, 'can_manage_settings' ],
					'args'                => [
						'agreement_checkbox' => [
							'description' => __( 'Whether shoppers must tick a checkbox to agree to the subscription terms.', 'woocommerce-subscriptions-lite' ),
							'type'        => 'boolean',
						],
					] + array_fill_keys(
						TermsAgreementTexts::get_ids(),
						[
							'description'       => __( 'Text shown to shoppers. An empty text returns to the default.', 'woocommerce-subscriptions-lite' ),
							'type'              => 'string',
							'maxLength'         => self::MAX_TEXT_LENGTH,
							'validate_callback' => [ $this, 'validate_text' ],
						]
					),
				],
			]
		);
	}

	/**
	 * Whether the current user can read and save the settings.
	 */
	public function can_manage_settings(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * Check a text in the request: a string of valid UTF-8, within the length limit. An invalid
	 * one is refused, not repaired: stripping its bytes would change the text silently.
	 *
	 * @param mixed           $value   Value in the request.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Name of the argument.
	 * @return true|WP_Error
	 */
	public function validate_text( $value, WP_REST_Request $request, string $param ) {
		$is_valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $is_valid ) {
			return $is_valid;
		}

		if ( ! wp_is_valid_utf8( $value ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'The text contains characters that could not be read. Remove them and try again.', 'woocommerce-subscriptions-lite' )
			);
		}

		return true;
	}

	/**
	 * Get the settings page's record.
	 */
	public function get_settings(): WP_REST_Response {
		$record = [
			'id'                     => SettingsForm::ENTITY_NAME,
			'renewal_gateway_notice' => RenewalGatewayNotice::is_needed() ? RenewalGatewayNotice::get_message() : '',
			'default_texts'          => TermsAgreementTexts::get_defaults(),
			'agreement_checkbox'     => AgreementCheckboxSetting::is_enabled(),
		];
		foreach ( TermsAgreementTexts::get_ids() as $text_id ) {
			$record[ $text_id ] = TermsAgreementTexts::get( $text_id );
		}

		return new WP_REST_Response( $record );
	}

	/**
	 * Save the settings in the request and answer with the whole record, where a text that returned
	 * to the default has it.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update_settings( WP_REST_Request $request ): WP_REST_Response {
		if ( $request->has_param( 'agreement_checkbox' ) ) {
			AgreementCheckboxSetting::set_enabled( $request->get_param( 'agreement_checkbox' ) );
		}
		foreach ( TermsAgreementTexts::get_ids() as $text_id ) {
			if ( $request->has_param( $text_id ) ) {
				TermsAgreementTexts::set( $text_id, $request->get_param( $text_id ) );
			}
		}

		return $this->get_settings();
	}
}
