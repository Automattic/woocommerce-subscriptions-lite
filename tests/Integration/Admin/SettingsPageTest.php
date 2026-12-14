<?php
/**
 * Integration tests for the plans manager settings tab.
 *
 * Runs against the real admin registration APIs: the tab lands in the real
 * WooCommerce settings tabs filter, assets enqueue through the real
 * WP_Scripts/WP_Styles, and the capability gate rides the real current user.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\SubscriptionsLite\Admin\SettingsPage;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanOrder;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\SettingsPage
 */
final class SettingsPageTest extends LiteIntegrationTestCase {

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-admin-react';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		wp_dequeue_script( self::SCRIPT_HANDLE );
		wp_dequeue_style( self::SCRIPT_HANDLE );
		unset( $_GET['tab'], $GLOBALS['hide_save_button'] );
		parent::tear_down();
	}

	public function test_register_adds_subscriptions_settings_tab(): void {
		SettingsPage::register();

		$tabs = apply_filters( 'woocommerce_settings_tabs_array', [ 'general' => 'General' ] );

		$this->assertArrayHasKey( SettingsPage::TAB_SLUG, $tabs, 'The Subscriptions tab registers among the WooCommerce settings tabs.' );
		$this->assertSame( 'subscriptions', SettingsPage::TAB_SLUG );
		$this->assertArrayHasKey( 'general', $tabs, 'Existing tabs survive the filter.' );

		$this->assertNotFalse(
			has_action( 'woocommerce_settings_' . SettingsPage::TAB_SLUG ),
			'The tab body renders through the WooCommerce settings action.'
		);
	}

	public function test_enqueue_assets_only_runs_on_the_subscriptions_settings_tab(): void {
		$page = new SettingsPage();

		// Wrong screen entirely.
		$_GET['tab'] = SettingsPage::TAB_SLUG;
		$page->enqueue_assets( 'dashboard_page_elsewhere' );
		$this->assertFalse( wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ), 'Foreign screens get no plans assets.' );

		// Right screen, wrong tab.
		$_GET['tab'] = 'general';
		$page->enqueue_assets( 'woocommerce_page_wc-settings' );
		$this->assertFalse( wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ), 'Other settings tabs get no plans assets.' );

		// Right screen, right tab.
		$_GET['tab'] = SettingsPage::TAB_SLUG;
		update_option( PlanOrder::OPTION, [ 7, 3 ] );
		$page->enqueue_assets( 'woocommerce_page_wc-settings' );

		$this->assertTrue( wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'wp-components', 'enqueued' ) );
		$this->assertStringEndsWith( '/admin-settings.js', wp_scripts()->registered[ self::SCRIPT_HANDLE ]->src );
		$this->assertStringEndsWith( '/style-admin-settings.css', wp_styles()->registered[ self::SCRIPT_HANDLE ]->src );
		$this->assertContains( 'wc-subscriptions-lite-dataviews', wp_scripts()->registered[ self::SCRIPT_HANDLE ]->deps );
		$this->assertFalse( wp_script_is( 'wc-subscriptions-lite-management', 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'wc-subscriptions-lite-management', 'enqueued' ) );

		// The inline config seeds the React app with the engine REST base, the
		// extension slug, and the Lite plan order with its route.
		$inline = wp_scripts()->get_data( self::SCRIPT_HANDLE, 'before' );
		$config = null;
		foreach ( (array) $inline as $chunk ) {
			if ( is_string( $chunk ) && false !== strpos( $chunk, 'wcSubscriptionsLitePlans' ) ) {
				$config = json_decode( rtrim( str_replace( 'window.wcSubscriptionsLitePlans = ', '', $chunk ), ';' ), true );
			}
		}
		$this->assertIsArray( $config, 'The inline plans config is attached to the script.' );
		$this->assertSame( '/wc/v3/subscriptions-engine/plans', $config['restBase'] );
		$this->assertSame( 'woocommerce-subscriptions-lite', $config['extensionSlug'] );
		$this->assertSame( '/wc/v3/subscriptions-lite/plans/reorder', $config['orderPath'] );
		$this->assertSame( [ 7, 3 ], $config['planOrder'] );
		$this->assertSame( [ 'active', 'archived' ], array_column( $config['definitions']['statuses'], 'value' ) );
		$this->assertSame( 'day', $config['definitions']['billing_units'][0]['value'] );

		// BOGO is offered as a pricing type so the editor can render it.
		$pricing_type_values = array_column( $config['definitions']['pricing_types'], 'value' );
		$this->assertContains( 'bogo', $pricing_type_values, 'The editor offers a Buy one, get one pricing type.' );

		// Currency is no longer duplicated here: the client reads WooCommerce's
		// own window.wcSettings, so the bundle depends on the wc-settings script.
		$this->assertArrayNotHasKey( 'currency', $config, 'Currency is not duplicated in the inline config.' );
		$this->assertContains(
			'wc-settings',
			wp_scripts()->query( self::SCRIPT_HANDLE )->deps,
			'The bundle depends on wc-settings so window.wcSettings is present.'
		);
	}

	public function test_render_requires_manage_woocommerce(): void {
		wp_set_current_user( $this->create_customer() );

		$this->expectException( \WPDieException::class );

		( new SettingsPage() )->render();
	}

	public function test_render_outputs_react_mount_for_capable_user(): void {
		ob_start();
		( new SettingsPage() )->render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'id="wc-subscriptions-lite-settings"', $output );
		$this->assertStringNotContainsString( 'class="form-table"', $output );
		$this->assertStringContainsString( 'wc-subscriptions-lite-settings-tab', $output );

		// React presents the preference save control and REST-driven plan actions.
		$this->assertTrue( $GLOBALS['hide_save_button'] );
	}
}
