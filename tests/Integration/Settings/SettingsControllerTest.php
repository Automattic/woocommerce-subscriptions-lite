<?php
/**
 * Integration tests for the settings record's REST route.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Settings;

use Automattic\WooCommerce\SubscriptionsLite\Admin\RenewalGatewayNotice;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Settings\SettingsController
 */
final class SettingsControllerTest extends LiteIntegrationTestCase {

	/**
	 * Request the record as a user with the given role.
	 *
	 * @param string $role User role.
	 */
	private function get_settings_as( string $role ): WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		return rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/subscriptions-lite/settings/general' ) );
	}

	/**
	 * Save settings as a user with the given role, as the settings page does.
	 *
	 * @param string              $role     User role.
	 * @param array<string,mixed> $settings Edited fields.
	 */
	private function save_settings_as( string $role, array $settings ): WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/subscriptions-lite/settings/general' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $settings ) );

		return rest_do_request( $request );
	}

	public function test_store_managers_get_the_record(): void {
		$this->enable_only_gateways( [ 'bacs' ] );
		$defaults = TermsAgreementTexts::get_defaults();

		foreach ( [ 'administrator', 'shop_manager' ] as $role ) {
			$response = $this->get_settings_as( $role );

			$this->assertSame( 200, $response->get_status(), $role );
			$this->assertSame(
				[
					'id'                        => 'general',
					'renewal_gateway_notice'    => '',
					'default_texts'             => $defaults,
					'agreement_checkbox'        => false,
					'cancellation_instructions' => $defaults['cancellation_instructions'],
					'disclosure'                => $defaults['disclosure'],
					'agreement_sentence'        => $defaults['agreement_sentence'],
					'agreement_checkbox_label'  => $defaults['agreement_checkbox_label'],
					'order_button_text'         => '',
					'renewal_line'              => $defaults['renewal_line'],
				],
				$response->get_data(),
				$role
			);
		}
	}

	public function test_the_record_carries_the_admin_notice_text_when_no_gateway_can_renew(): void {
		$this->enable_only_gateways( [ 'bacs' ] );
		$this->publish_product_on_plans();

		$notice = $this->get_settings_as( 'administrator' )->get_data()['renewal_gateway_notice'];

		$this->assertSame( RenewalGatewayNotice::get_message(), $notice );
		$this->assertStringContainsString( 'admin.php?page=wc-settings', $notice );
	}

	public function test_an_enabled_renewal_gateway_clears_the_notice(): void {
		$this->support_engine_charges( 'cod' );
		$this->enable_only_gateways( [ 'bacs', 'cod' ] );
		$this->publish_product_on_plans();

		$this->assertSame( '', $this->get_settings_as( 'administrator' )->get_data()['renewal_gateway_notice'] );
	}

	public function test_only_the_edited_text_is_saved(): void {
		$response = $this->save_settings_as( 'shop_manager', [ 'disclosure' => 'It <em>renews</em>.<script></script>' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'It <em>renews</em>.', $response->get_data()['disclosure'] );
		$this->assertSame( 'It <em>renews</em>.', $this->get_settings_as( 'administrator' )->get_data()['disclosure'] );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_cancellation_instructions' ) );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_agreement_sentence' ) );
	}

	public function test_an_emptied_text_comes_back_as_the_default(): void {
		$this->save_settings_as( 'administrator', [ 'disclosure' => 'Edited' ] );

		$record = $this->save_settings_as( 'administrator', [ 'disclosure' => '' ] )->get_data();

		$this->assertSame( $record['default_texts']['disclosure'], $record['disclosure'] );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_disclosure' ) );
	}

	public function test_a_value_that_is_not_text_is_refused(): void {
		foreach ( [ [ 'Edited' ], 5, null ] as $value ) {
			$response = $this->save_settings_as( 'administrator', [ 'disclosure' => $value ] );

			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $value ) );
		}
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_disclosure' ) );
	}

	public function test_a_text_with_invalid_characters_is_refused(): void {
		$this->save_settings_as( 'administrator', [ 'disclosure' => 'Edited' ] );
		// A form body, because WordPress already refuses invalid JSON.
		$request = new WP_REST_Request( 'POST', '/wc/v3/subscriptions-lite/settings/general' );
		$request->set_body_params( [ 'disclosure' => "Renews \xC3\x28 monthly" ] );

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertStringContainsString( 'could not be read', $response->get_data()['data']['params']['disclosure'] );
		$this->assertSame( 'Edited', get_option( 'woocommerce_subscriptions_lite_disclosure' ) );
	}

	public function test_a_text_over_the_length_limit_is_refused(): void {
		// Two bytes each: the limit counts characters.
		$longest = str_repeat( 'é', 2000 );

		$this->assertSame( 200, $this->save_settings_as( 'administrator', [ 'disclosure' => $longest ] )->get_status() );
		$response = $this->save_settings_as( 'administrator', [ 'disclosure' => $longest . 'é' ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 'rest_too_long', $response->get_data()['data']['details']['disclosure']['code'] );
		$this->assertSame( $longest, get_option( 'woocommerce_subscriptions_lite_disclosure' ) );
	}

	public function test_the_agreement_checkbox_is_saved_and_leaves_the_texts_alone(): void {
		$this->save_settings_as( 'administrator', [ 'agreement_sentence' => 'Edited' ] );

		$response = $this->save_settings_as( 'shop_manager', [ 'agreement_checkbox' => true ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['agreement_checkbox'] );
		$this->assertSame( 'Edited', $response->get_data()['agreement_sentence'], 'The text that is not shown keeps its wording.' );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_agreement_checkbox_label' ) );

		$record = $this->save_settings_as( 'administrator', [ 'agreement_checkbox_label' => 'I agree' ] )->get_data();
		$this->assertTrue( $record['agreement_checkbox'], 'A request without the setting leaves it alone.' );
		$this->assertSame( 'I agree', $record['agreement_checkbox_label'] );

		$record = $this->save_settings_as( 'administrator', [ 'agreement_checkbox' => false ] )->get_data();
		$this->assertFalse( $record['agreement_checkbox'] );
		$this->assertSame( 'I agree', $record['agreement_checkbox_label'], 'The text that is not shown keeps its wording.' );
		$this->assertFalse( $this->get_settings_as( 'administrator' )->get_data()['agreement_checkbox'] );
	}

	public function test_an_agreement_checkbox_value_that_is_not_a_boolean_is_refused(): void {
		foreach ( [ 'maybe', null, [ true ] ] as $value ) {
			$response = $this->save_settings_as( 'administrator', [ 'agreement_checkbox' => $value ] );

			$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $value ) );
		}
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_agreement_checkbox' ) );
	}

	public function test_other_users_are_refused(): void {
		$this->assertSame( 403, $this->save_settings_as( 'editor', [ 'disclosure' => 'Edited' ] )->get_status() );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_disclosure' ) );
		$this->assertSame( 403, $this->get_settings_as( 'editor' )->get_status() );
		$this->assertSame( 403, $this->get_settings_as( 'customer' )->get_status() );

		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/subscriptions-lite/settings/general' ) );
		$this->assertSame( 401, $response->get_status() );
	}
}
