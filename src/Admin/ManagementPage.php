<?php
/**
 * WordPress component application for subscription management.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */
namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsLite\Launch;

defined( 'ABSPATH' ) || exit;

final class ManagementPage {
	public static function enqueue(): void {
		$handle = 'wc-subscriptions-lite-management';
		AdminAssets::enqueue( 'admin-management', $handle );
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
