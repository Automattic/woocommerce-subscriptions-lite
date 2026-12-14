<?php
/**
 * WordPress component application for subscription management.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */
namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Launch;

defined( 'ABSPATH' ) || exit;

final class ManagementPage {
	public static function enqueue(): void {
		$asset = require Package::get_path() . '/build/scripts/admin-react.asset.php';
		$handle = 'wc-subscriptions-lite-management';
		wp_enqueue_script( $handle, Package::get_url() . '/build/scripts/admin-react.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( $handle, Package::get_url() . '/build/scripts/style-admin-react.css', [ 'wp-components', 'woocommerce_admin_styles' ], $asset['version'] );
		wp_style_add_data( $handle, 'rtl', 'replace' );
		wp_set_script_translations( $handle, 'woocommerce-subscriptions-lite', Package::get_path() . '/languages' );
		wp_add_inline_script(
			$handle,
			'window.wcSubscriptionsLiteManagement = ' . wp_json_encode( [
				'restBase' => '/wc/v3/subscriptions-lite/manage',
				'title' => Launch::pro_active() ? __( 'Subscriptions Lite', 'woocommerce-subscriptions-lite' ) : __( 'Subscriptions', 'woocommerce-subscriptions-lite' ),
				'listUrl' => PageController::page_url(),
				'settingsUrl' => admin_url( 'admin.php?page=wc-settings&tab=' . SettingsPage::tab_slug() ),
				'ordersUrl' => \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? admin_url( 'admin.php?page=wc-orders&action=new' ) : admin_url( 'post-new.php?post_type=shop_order' ),
				'currency' => get_woocommerce_currency(),
				'timezone' => wp_timezone_string(),
				'locale' => str_replace( '_', '-', get_locale() ),
			] ) . ';',
			'before'
		);
	}

	public static function render(): void {
		PageController::render_flash_notice();
		echo '<div id="wc-subscriptions-lite-management" class="wcsl-management"><p role="status">' . esc_html__( 'Loading subscriptions…', 'woocommerce-subscriptions-lite' ) . '</p></div>';
		echo '<noscript><p>' . esc_html__( 'Enable JavaScript to manage subscriptions.', 'woocommerce-subscriptions-lite' ) . '</p></noscript>';
	}
}
