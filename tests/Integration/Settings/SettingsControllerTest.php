<?php
/**
 * Integration tests for the settings record's REST route.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Settings;

use Automattic\WooCommerce\SubscriptionsLite\Admin\RenewalGatewayNotice;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product_Simple;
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
	 * Publish a simple product that sells on every Lite plan.
	 */
	private function publish_product_on_plans(): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Coffee beans' );
		$product->set_regular_price( '24.00' );

		( new ApplicabilityStore() )->set( (int) $product->save(), new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
	}

	public function test_store_managers_get_the_record(): void {
		$this->enable_only_gateways( [ 'bacs' ] );

		foreach ( [ 'administrator', 'shop_manager' ] as $role ) {
			$response = $this->get_settings_as( $role );

			$this->assertSame( 200, $response->get_status(), $role );
			$this->assertSame(
				[
					'id'                     => 'general',
					'renewal_gateway_notice' => '',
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

	public function test_other_users_are_refused(): void {
		$this->assertSame( 403, $this->get_settings_as( 'editor' )->get_status() );
		$this->assertSame( 403, $this->get_settings_as( 'customer' )->get_status() );

		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/subscriptions-lite/settings/general' ) );
		$this->assertSame( 401, $response->get_status() );
	}
}
