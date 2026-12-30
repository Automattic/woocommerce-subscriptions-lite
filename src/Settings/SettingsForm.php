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
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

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

	private const LINK_PLACEHOLDERS = '[my_account], [store_email], [terms], [privacy_policy]';

	private const PRODUCT_PAGE_PLACEHOLDERS = '[cancellation_instructions], ' . self::LINK_PLACEHOLDERS;

	private const CHECKOUT_PLACEHOLDERS = '[order_button], ' . self::PRODUCT_PAGE_PLACEHOLDERS;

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
		$asset = Package::get_build_asset( 'modules/settings-fields' );

		wp_register_script_module(
			self::FIELDS_MODULE_ID,
			Package::get_url() . '/build/modules/settings-fields.js',
			$asset['dependencies'],
			$asset['version']
		);
	}

	/**
	 * Register the page's fields with WordPress. The warning and the plans have no labels: the
	 * layout shows none.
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
				[
					'id'          => TermsAgreementTexts::CANCELLATION_INSTRUCTIONS,
					'type'        => 'text',
					'label'       => __( 'Cancellation instructions', 'woocommerce-subscriptions-lite' ),
					'description' => sprintf(
						/* translators: 1: the [cancellation_instructions] placeholder, 2: list of placeholders. */
						__( 'Tells shoppers how to cancel. Used in every text that contains %1$s. Placeholders: %2$s.', 'woocommerce-subscriptions-lite' ),
						'[cancellation_instructions]',
						self::LINK_PLACEHOLDERS
					),
				],
				[
					'id'          => TermsAgreementTexts::DISCLOSURE,
					'type'        => 'text',
					'label'       => __( 'Disclosure', 'woocommerce-subscriptions-lite' ),
					'description' => sprintf(
						/* translators: %s: list of placeholders. */
						__( 'Tells shoppers that they will be charged automatically. Placeholders: %s.', 'woocommerce-subscriptions-lite' ),
						self::CHECKOUT_PLACEHOLDERS
					),
				],
				[
					'id'          => 'agreement_checkbox',
					'type'        => 'boolean',
					'Edit'        => 'toggle',
					'label'       => __( 'Ask shoppers to tick a checkbox to agree to the subscription terms', 'woocommerce-subscriptions-lite' ),
					'description' => __( 'The subscription terms are shown at checkout either way. Some places expect shoppers to agree to renewals separately from placing the order.', 'woocommerce-subscriptions-lite' ),
				],
				[
					'id'          => TermsAgreementTexts::AGREEMENT_SENTENCE,
					'type'        => 'text',
					'label'       => __( 'Agreement sentence', 'woocommerce-subscriptions-lite' ),
					'description' => sprintf(
						/* translators: %s: list of placeholders. */
						__( 'Says that shoppers agree to the charges when they place the order. Placeholders: %s.', 'woocommerce-subscriptions-lite' ),
						self::CHECKOUT_PLACEHOLDERS
					),
				],
				[
					'id'          => TermsAgreementTexts::AGREEMENT_CHECKBOX_LABEL,
					'type'        => 'text',
					'label'       => __( 'Checkbox label', 'woocommerce-subscriptions-lite' ),
					'description' => sprintf(
						/* translators: %s: list of placeholders. */
						__( 'Shown next to the checkbox. Shoppers agree to the charges by ticking it. Placeholders: %s.', 'woocommerce-subscriptions-lite' ),
						self::CHECKOUT_PLACEHOLDERS
					),
				],
				[
					'id'          => TermsAgreementTexts::ORDER_BUTTON_TEXT,
					'type'        => 'text',
					'label'       => __( 'Order button text', 'woocommerce-subscriptions-lite' ),
					'description' => __( 'Shown on the order button when the cart contains a subscription. Leave empty to keep your store\'s label. Some places require this button to say clearly that placing the order means paying, so check what applies to you.', 'woocommerce-subscriptions-lite' ),
					// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's default label.
					'placeholder' => __( 'Place order', 'woocommerce' ),
				],
				[
					'id'          => TermsAgreementTexts::RENEWAL_LINE,
					'type'        => 'text',
					'label'       => __( 'Product page renewal line', 'woocommerce-subscriptions-lite' ),
					'description' => sprintf(
						/* translators: %s: list of placeholders. */
						__( 'Shown under the plan options on the product page. Placeholders: %s.', 'woocommerce-subscriptions-lite' ),
						self::PRODUCT_PAGE_PLACEHOLDERS
					),
				],
			],
			self::FIELDS_MODULE_ID
		);
	}

	/**
	 * Lay out the page: the warning, the plans card, then the terms agreement card.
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
		$card          = [
			'type'          => 'card',
			'isCollapsible' => false,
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
							'layout'      => $card,
							'children'    => [
								[
									'id'     => 'plans',
									'layout' => $without_label,
								],
							],
						],
						[
							'id'          => 'terms-agreement-card',
							'label'       => __( 'Terms agreement', 'woocommerce-subscriptions-lite' ),
							'description' => __( 'The terms shoppers agree to when they buy a subscription. Adjust the wording as the places you sell to require. You can use HTML links, except in the order button text.', 'woocommerce-subscriptions-lite' ),
							'layout'      => $card,
							'children'    => [
								TermsAgreementTexts::CANCELLATION_INSTRUCTIONS,
								TermsAgreementTexts::DISCLOSURE,
								'agreement_checkbox',
								TermsAgreementTexts::AGREEMENT_SENTENCE,
								TermsAgreementTexts::AGREEMENT_CHECKBOX_LABEL,
								TermsAgreementTexts::ORDER_BUTTON_TEXT,
								TermsAgreementTexts::RENEWAL_LINE,
							],
						],
					],
				],
			],
			1
		);
	}
}
