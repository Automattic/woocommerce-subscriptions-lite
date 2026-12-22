<?php
/**
 * Integration tests for the settings page's form.
 *
 * The fields, their script module and the layout are read back from WordPress.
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

		$module = wp_script_modules()->get_registered( $modules[0]['id'] );
		$this->assertNotNull( $module, 'WordPress loads the module by this id.' );
		$this->assertStringEndsWith( '/build/modules/settings-fields.js', $module['src'] );
	}

	public function test_the_layout_puts_the_warning_above_the_plans_card(): void {
		[ $notice, $card ] = wp_get_entity_view_config( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME )['form']['fields'];

		$this->assertSame( 'renewal_gateway_notice', $notice['id'] );
		$this->assertSame( 'card', $card['layout']['type'] );
		$this->assertSame( 'Storewide subscription plans', $card['label'] );
		$this->assertSame( [ 'plans' ], array_column( $card['children'], 'id' ) );
	}

	public function test_an_unexpected_view_config_is_left_alone(): void {
		$this->assertNull( ( new SettingsForm() )->add_form_layout( null ) );
	}
}
