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
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Settings\SettingsForm
 */
final class SettingsFormTest extends LiteIntegrationTestCase {

	private const FIELDS_MODULE_ID = 'woocommerce-subscriptions-lite/settings-fields';

	private const TEXT_FIELD_IDS = [ 'cancellation_instructions', 'disclosure', 'agreement_sentence', 'agreement_checkbox_label', 'renewal_line' ];

	// The children of the terms agreement card, in order.
	private const TERMS_FIELD_IDS = [ 'cancellation_instructions', 'disclosure', 'agreement_checkbox', 'agreement_sentence', 'agreement_checkbox_label', 'order_button_text', 'renewal_line' ];

	public function set_up(): void {
		parent::set_up();
		$this->reset_fields_registry();
	}

	public function tear_down(): void {
		unset( $_GET['page'], $_GET['p'] );
		$this->reset_fields_registry();
		parent::tear_down();
	}

	/**
	 * Make WordPress register the entity fields again on the next read, as in a new request.
	 */
	private function reset_fields_registry(): void {
		$instance = new \ReflectionProperty( \WP_Entity_Fields_Registry::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
	}

	public function test_rest_requests_get_the_fields_with_the_id_of_their_script_module(): void {
		$fields = wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME );

		$this->assertSame( array_merge( [ 'renewal_gateway_notice', 'plans' ], self::TERMS_FIELD_IDS ), array_column( $fields, 'id' ) );
		$this->assertTrue( $fields[0]['readOnly'], 'The warning is not a setting.' );
		$this->assert_module_covers_all_fields();
	}

	public function test_the_settings_page_gets_the_fields_with_their_script_module(): void {
		set_current_screen( 'dashboard' );
		$_GET['page'] = 'wc-settings-screen-wp-admin';
		$_GET['p']    = '/settings/subscriptions/general';

		$this->assert_module_covers_all_fields();
	}

	public function test_other_admin_pages_do_not_get_the_fields(): void {
		set_current_screen( 'dashboard' );

		$this->assertSame( [], wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME ) );
		$this->assertSame( [], wp_get_registered_entity_field_modules( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME ), 'WordPress reports a field whose module is missing.' );
	}

	private function assert_module_covers_all_fields(): void {
		$modules = wp_get_registered_entity_field_modules( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME );

		$this->assertSame( [ self::FIELDS_MODULE_ID ], array_column( $modules, 'id' ) );
		$this->assertSame( array_merge( [ 'renewal_gateway_notice', 'plans' ], self::TERMS_FIELD_IDS ), $modules[0]['fields'] );
	}

	public function test_every_text_box_lists_its_placeholders(): void {
		$fields = array_column( wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME ), null, 'id' );

		foreach ( self::TEXT_FIELD_IDS as $id ) {
			$this->assertNotEmpty( $fields[ $id ]['label'], $id );
			$this->assertStringContainsString( '[my_account], [store_email], [terms], [privacy_policy].', $fields[ $id ]['description'], $id );
		}
		$this->assertStringContainsString( 'every text that contains [cancellation_instructions]', $fields['cancellation_instructions']['description'] );
		$this->assertStringNotContainsString( '[order_button]', $fields['cancellation_instructions']['description'] );
		$this->assertStringContainsString( '[order_button], [cancellation_instructions],', $fields['disclosure']['description'] );
		$this->assertStringContainsString( '[order_button], [cancellation_instructions],', $fields['agreement_sentence']['description'] );
		$this->assertStringContainsString( '[order_button], [cancellation_instructions],', $fields['agreement_checkbox_label']['description'] );
		$this->assertStringContainsString( 'Placeholders: [cancellation_instructions], ', $fields['renewal_line']['description'], 'The product page has no order button.' );
	}

	public function test_the_agreement_checkbox_is_a_toggle_that_says_the_terms_show_either_way(): void {
		$fields = array_column( wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME ), null, 'id' );
		$toggle = $fields['agreement_checkbox'];

		$this->assertSame( 'boolean', $toggle['type'] );
		$this->assertSame( 'toggle', $toggle['Edit'] );
		$this->assertNotEmpty( $toggle['label'] );
		$this->assertStringContainsString( 'shown at checkout either way', $toggle['description'] );
	}

	public function test_the_order_button_box_shows_the_default_label_while_empty(): void {
		$fields = array_column( wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME ), null, 'id' );

		$this->assertSame( 'Place order', $fields['order_button_text']['placeholder'] );
	}

	public function test_every_listed_placeholder_is_filled_in(): void {
		$fields = array_column( wp_get_registered_entity_fields( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME ), null, 'id' );

		foreach ( self::TEXT_FIELD_IDS as $id ) {
			$list = explode( 'Placeholders: ', $fields[ $id ]['description'] )[1];
			preg_match_all( '/\[\w+\]/', $list, $matches );
			$this->assertNotEmpty( $matches[0], $id );

			foreach ( $matches[0] as $placeholder ) {
				TermsAgreementTexts::set( $id, 'Before ' . $placeholder . ' after' );
				// The checkouts put the button's label in place of [order_button].
				$html = str_replace( '[order_button]', 'Place order', TermsAgreementTextRenderer::get_html( $id ) );

				$this->assertStringNotContainsString( $placeholder, $html, $id );
				$this->assertMatchesRegularExpression( '/^Before \S.* after$/', $html, $id . ' ' . $placeholder );
			}
			TermsAgreementTexts::set( $id, '' );
		}
	}

	public function test_the_layout_puts_the_warning_above_the_cards(): void {
		[ $notice, $card, $terms ] = wp_get_entity_view_config( SettingsForm::ENTITY_KIND, SettingsForm::ENTITY_NAME )['form']['fields'];

		$this->assertSame( 'renewal_gateway_notice', $notice['id'] );
		$this->assertSame( 'none', $notice['layout']['labelPosition'] );
		$this->assertSame( 'card', $card['layout']['type'] );
		$this->assertSame( 'Storewide subscription plans', $card['label'] );
		$this->assertSame( [ 'plans' ], array_column( $card['children'], 'id' ) );
		$this->assertSame( 'card', $terms['layout']['type'] );
		$this->assertSame( 'Terms agreement', $terms['label'] );
		$this->assertStringContainsString( 'shoppers agree to', $terms['description'] );
		$this->assertSame( self::TERMS_FIELD_IDS, $terms['children'] );
	}

	public function test_an_unexpected_view_config_is_left_alone(): void {
		$this->assertNull( ( new SettingsForm() )->add_form_layout( null ) );
	}
}
