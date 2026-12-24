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

	private const MODULE_ID = 'woocommerce-subscriptions-lite/settings-fields';

	public function set_up(): void {
		parent::set_up();
		$this->reset_fields_registry();
	}

	public function tear_down(): void {
		wp_deregister_script_module( self::MODULE_ID );
		$this->reset_fields_registry();
		parent::tear_down();
	}

	/**
	 * Make WordPress register the entity fields again on the next read, as in a new request.
	 */
	private function reset_fields_registry(): void {
		$reset = \Closure::bind(
			static function (): void {
				self::$instance = null;
			},
			null,
			\WP_Entity_Fields_Registry::class
		);
		$reset();
	}

	public function test_rest_requests_get_the_fields_with_the_id_of_their_script_module(): void {
		$fields = wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME );

		$this->assertSame( [ 'renewal_gateway_notice', 'plans' ], array_column( $fields, 'id' ) );
		$this->assertTrue( $fields[0]['readOnly'], 'The warning is not a setting.' );
		$this->assert_module_covers_all_fields();
	}

	public function test_the_settings_page_gets_the_fields_with_their_script_module(): void {
		set_current_screen( 'dashboard' );
		SettingsForm::register_script_module();

		$this->assert_module_covers_all_fields();
	}

	public function test_other_admin_pages_get_neither_the_fields_nor_the_script_module(): void {
		set_current_screen( 'dashboard' );

		$this->assertNull( wp_script_modules()->get_registered( self::MODULE_ID ), 'The plugin does not register it on its own.' );
		$this->assertSame( [], wp_get_registered_entity_field_modules( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME ), 'WordPress reports a field whose module is missing.' );
	}

	private function assert_module_covers_all_fields(): void {
		$modules = wp_get_registered_entity_field_modules( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME );

		$this->assertSame( [ self::MODULE_ID ], array_column( $modules, 'id' ) );
		$this->assertSame( [ 'renewal_gateway_notice', 'plans' ], $modules[0]['fields'] );
	}

	public function test_the_layout_puts_the_warning_above_the_plans_card(): void {
		[ $notice, $card ] = wp_get_entity_view_config( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME )['form']['fields'];

		$this->assertSame( 'renewal_gateway_notice', $notice['id'] );
		$this->assertSame( 'none', $notice['layout']['labelPosition'] );
		$this->assertSame( 'card', $card['layout']['type'] );
		$this->assertSame( 'Storewide subscription plans', $card['label'] );
		$this->assertSame( [ 'plans' ], array_column( $card['children'], 'id' ) );
	}

	public function test_an_unexpected_view_config_is_left_alone(): void {
		$this->assertNull( ( new SettingsForm() )->add_form_layout( null ) );
	}
}
