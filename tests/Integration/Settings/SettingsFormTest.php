<?php
/**
 * Integration tests for the settings page's form.
 *
 * The fields and the layout are read back through WordPress's own REST routes, the way the
 * settings screen loads them.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Settings;

use Automattic\WooCommerce\SubscriptionsLite\Settings\SettingsForm;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Settings\SettingsForm
 */
final class SettingsFormTest extends LiteIntegrationTestCase {

	public function test_the_plugin_registers_the_fields_with_their_script_module(): void {
		$fields  = wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME );
		$modules = wp_get_registered_entity_field_modules( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME );

		$this->assertSame( [ 'renewal_gateway_notice', 'plans' ], array_column( $fields, 'id' ) );
		$this->assertTrue( $fields[0]['readOnly'], 'The warning is not a setting.' );
		$this->assertSame( [ 'woocommerce-subscriptions-lite/settings-fields' ], array_column( $modules, 'id' ) );
		$this->assertSame( [ 'renewal_gateway_notice', 'plans' ], $modules[0]['fields'] );
	}

	public function test_the_layout_puts_the_warning_above_the_plans_card(): void {
		$config = new class() {
			/**
			 * What the layout merged.
			 *
			 * @var array
			 */
			public $merged = [];

			/**
			 * Record the merge, like WordPress's view config container.
			 *
			 * @param array $config Config to merge.
			 */
			public function merge( array $config ): self {
				$this->merged = $config;
				return $this;
			}
		};

		$result = apply_filters( 'get_entity_view_config_woo_settings_subscriptions_general', $config );

		$this->assertSame( $config, $result );
		[ $notice, $card ] = $config->merged['form']['fields'];
		$this->assertSame( 'renewal_gateway_notice', $notice['id'] );
		$this->assertSame( 'card', $card['layout']['type'] );
		$this->assertSame( 'Storewide subscription plans', $card['label'] );
		$this->assertSame( [ 'plans' ], array_column( $card['children'], 'id' ) );
	}

	public function test_an_unexpected_view_config_is_left_alone(): void {
		$this->assertNull( ( new SettingsForm() )->add_form_layout( null ) );
	}
}
