<?php
/**
 * Integration tests for the admin side of the settings page.
 *
 * Runs against the real admin registration APIs: the tab lands in the real WooCommerce
 * settings tabs filter, the screen's feature goes through WooCommerce's own flag check, and
 * assets enqueue through the real WP_Scripts/WP_Styles.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\Admin\Features\Features;
use Automattic\WooCommerce\SubscriptionsLite\Admin\SettingsPage;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanOrder;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\SettingsPage
 */
final class SettingsPageTest extends LiteIntegrationTestCase {

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-admin-react';

	private const FIELDS_MODULE_ID = 'woocommerce-subscriptions-lite/settings-fields';

	private const FEATURE = 'experimental-admin-screens';

	public function set_up(): void {
		parent::set_up();
		SettingsPage::register();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		WC()->version = WC_VERSION;
		unset( $_GET['page'], $_GET['p'], $_GET['tab'], $GLOBALS['hide_save_button'] );
		wp_dequeue_script( self::SCRIPT_HANDLE );
		wp_deregister_script( self::SCRIPT_HANDLE );
		wp_dequeue_style( self::SCRIPT_HANDLE );
		wp_deregister_style( self::SCRIPT_HANDLE );
		wp_deregister_script_module( self::FIELDS_MODULE_ID );
		parent::tear_down();
	}

	/**
	 * Request a page of WooCommerce's settings screen.
	 *
	 * @param string $path Path on the screen.
	 */
	private function request_screen( string $path ): void {
		$_GET['page'] = 'wc-settings-screen-wp-admin';
		$_GET['p']    = $path;
	}

	/**
	 * Open a WooCommerce settings tab and return where it redirects, or null.
	 *
	 * @param string $tab Tab slug.
	 */
	private function get_tab_redirect( string $tab ): ?string {
		$_GET['tab'] = $tab;
		$location    = null;
		$intercept   = static function ( string $url ) use ( &$location ): string {
			$location = $url;
			throw new \RuntimeException( 'Redirected.' );
		};

		add_filter( 'wp_redirect', $intercept );
		try {
			do_action( 'load-woocommerce_page_wc-settings' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's hook name.
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Redirected.', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $intercept );
		}

		return $location;
	}

	public function test_register_adds_subscriptions_settings_tab(): void {
		$tabs = apply_filters( 'woocommerce_settings_tabs_array', [ 'general' => 'General' ] );

		$this->assertSame( 'Subscriptions', $tabs['subscriptions'] );
		$this->assertArrayHasKey( 'general', $tabs, 'Existing tabs survive the filter.' );
	}

	public function test_the_tab_opens_the_settings_page(): void {
		$this->assertSame(
			admin_url( 'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fsubscriptions%2Fgeneral' ),
			$this->get_tab_redirect( 'subscriptions' )
		);
		$this->assertNull( $this->get_tab_redirect( 'checkout' ), 'Other tabs open as usual.' );
	}

	public function test_on_an_older_woocommerce_the_tab_says_which_versions_are_needed(): void {
		WC()->version = '11.3.2';
		$this->assertNull( $this->get_tab_redirect( 'subscriptions' ) );

		ob_start();
		do_action( 'woocommerce_settings_subscriptions' );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'WordPress 7.2 and WooCommerce 11.4', $output );
		$this->assertTrue( $GLOBALS['hide_save_button'], 'The message has nothing to save.' );
	}

	public function test_the_screen_is_turned_on_only_for_lites_settings(): void {
		$this->assertFalse( Features::is_enabled( self::FEATURE ), 'An ordinary request.' );

		$this->request_screen( '/settings/subscriptions/general' );
		$this->assertTrue( Features::is_enabled( self::FEATURE ) );

		foreach ( [ '/settings/payments/cheque', '/settings/subscriptions-other/general', '/', '' ] as $path ) {
			$this->request_screen( $path );
			$this->assertFalse( Features::is_enabled( self::FEATURE ), "Path '$path'." );
		}

		$this->request_screen( '/settings/subscriptions/general' );
		$_GET['page'] = 'wc-settings';
		$this->assertFalse( Features::is_enabled( self::FEATURE ), 'Another admin page.' );
	}

	public function test_a_site_that_turned_the_screen_on_keeps_it(): void {
		$this->request_screen( '/settings/payments/cheque' );

		$this->assertSame( [ self::FEATURE ], ( new SettingsPage() )->add_screen_feature( [ self::FEATURE ] ) );
	}

	public function test_enqueue_assets_only_runs_on_lites_settings(): void {
		$this->request_screen( '/settings/payments/cheque' );
		do_action( 'wc-settings-screen-wp-admin_init' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WooCommerce's hook name.
		$this->assertFalse( wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ), 'Other settings areas get no Lite assets.' );
		$this->assertNull( wp_script_modules()->get_registered( self::FIELDS_MODULE_ID ), 'Only the settings page registers the fields module.' );

		$this->request_screen( '/settings/subscriptions/general' );
		update_option( PlanOrder::OPTION, [ 7, 3 ] );
		do_action( 'wc-settings-screen-wp-admin_init' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WooCommerce's hook name.

		$this->assertTrue( wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ) );
		$this->assertTrue( wp_style_is( self::SCRIPT_HANDLE, 'enqueued' ) );
		$module = wp_script_modules()->get_registered( self::FIELDS_MODULE_ID );
		$this->assertNotNull( $module, 'WordPress loads the module by this id.' );
		$this->assertStringEndsWith( '/build/modules/settings-fields.js', $module['src'] );
		foreach ( [ wp_scripts(), wp_styles() ] as $dependencies ) {
			$asset = $dependencies->query( self::SCRIPT_HANDLE );
			$this->assertNotFalse( $asset );
			foreach ( $asset->deps as $handle ) {
				// WooCommerce registers `wc-settings` on admin_enqueue_scripts, which does not run here.
				$this->assertTrue( 'wc-settings' === $handle || (bool) $dependencies->query( $handle ), "A missing dependency ($handle) keeps the file from loading." );
			}
		}
		$this->assertContains( 'wp-core-data', wp_scripts()->query( self::SCRIPT_HANDLE )->deps );

		$settings = $this->get_inline_config( 'wcSubscriptionsLiteSettings' );
		$this->assertSame( 'woo_settings_subscriptions', $settings['entity']['kind'] );
		$this->assertSame( 'general', $settings['entity']['name'] );
		$this->assertSame( '/wc/v3/subscriptions-lite/settings', $settings['entity']['baseURL'] );
		$this->assertSame( 'admin.php?page=wc-settings', $settings['entity']['meta']['section']['url'], 'Not the tab, which redirects back here.' );

		// The inline config seeds the React app with the engine REST base, the
		// extension slug, and the Lite plan order with its route.
		$config = $this->get_inline_config( 'wcSubscriptionsLitePlans' );
		$this->assertSame( '/wc/v3/subscriptions-engine/plans', $config['restBase'] );
		$this->assertSame( 'woocommerce-subscriptions-lite', $config['extensionSlug'] );
		$this->assertSame( '/wc/v3/subscriptions-lite/plans/reorder', $config['orderPath'] );
		$this->assertSame( '/wc/v3/subscriptions-lite/plans/{id}/off-sale-products', $config['offSaleProductsPath'] );
		$this->assertSame( [ 7, 3 ], $config['planOrder'] );
		$this->assertArrayNotHasKey( 'defaultStatus', $config, 'Lite never sends a plan status.' );
		$this->assertArrayNotHasKey( 'statuses', $config['definitions'] );
		$this->assertSame( 'day', $config['definitions']['billing_units'][0]['value'] );

		// A plan has one discount, a percentage or a fixed amount, and it applies to every payment.
		$this->assertSame( [ 'percentage', 'fixed_amount' ], array_column( $config['definitions']['pricing_types'], 'value' ) );
		$this->assertArrayNotHasKey( 'pricing_scopes', $config['definitions'] );

		// Currency is no longer duplicated here: the client reads WooCommerce's
		// own window.wcSettings, so the bundle depends on the wc-settings script.
		$this->assertArrayNotHasKey( 'currency', $config, 'Currency is not duplicated in the inline config.' );
		$this->assertContains(
			'wc-settings',
			wp_scripts()->query( self::SCRIPT_HANDLE )->deps,
			'The bundle depends on wc-settings so window.wcSettings is present.'
		);
	}

	/**
	 * Decode a config object printed before the page's script.
	 *
	 * @param string $name Property name on `window`.
	 */
	private function get_inline_config( string $name ): array {
		$prefix = 'window.' . $name . ' = ';
		foreach ( (array) wp_scripts()->get_data( self::SCRIPT_HANDLE, 'before' ) as $chunk ) {
			if ( is_string( $chunk ) && 0 === strpos( $chunk, $prefix ) ) {
				return json_decode( rtrim( substr( $chunk, strlen( $prefix ) ), ';' ), true );
			}
		}

		$this->fail( "The script has no $name config." );
	}
}
