<?php
/**
 * Script and style dependencies shared by the React admin screens.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

final class AdminAssets {
	private const RUNTIME   = 'wc-subscriptions-lite-runtime';
	private const DATAVIEWS = 'wc-subscriptions-lite-dataviews';

	/**
	 * Enqueue one entry and its webpack parents. The generated manifests
	 * include WordPress dependencies but omit webpack's dependOn entries.
	 *
	 * @param string   $entry        Entry name in webpack.scripts.config.js.
	 * @param string   $handle       Screen handle for inline configuration.
	 * @param string[] $dependencies Additional WordPress script handles.
	 */
	public static function enqueue( string $entry, string $handle, array $dependencies = [] ): void {
		$path    = Package::get_path() . '/build/scripts/';
		$url     = Package::get_url() . '/build/scripts/';
		$runtime = require $path . 'admin-runtime.asset.php';
		$views   = require $path . 'admin-dataviews.asset.php';
		$screen  = require $path . $entry . '.asset.php';

		wp_register_script( self::RUNTIME, $url . 'admin-runtime.js', $runtime['dependencies'], $runtime['version'], true );
		wp_register_script( self::DATAVIEWS, $url . 'admin-dataviews.js', array_merge( [ self::RUNTIME ], $views['dependencies'] ), $views['version'], true );
		wp_enqueue_script( $handle, $url . $entry . '.js', array_merge( [ self::DATAVIEWS ], $screen['dependencies'], $dependencies ), $screen['version'], true );
		wp_set_script_translations( $handle, 'woocommerce-subscriptions-lite', Package::get_path() . '/languages' );

		wp_enqueue_style( 'wp-components' );
		wp_register_style( self::DATAVIEWS, $url . 'style-admin-dataviews.css', [ 'wp-components', 'woocommerce_admin_styles' ], $views['version'] );
		wp_style_add_data( self::DATAVIEWS, 'rtl', 'replace' );
		wp_enqueue_style( $handle, $url . 'style-' . $entry . '.css', [ self::DATAVIEWS ], $screen['version'] );
		wp_style_add_data( $handle, 'rtl', 'replace' );
	}
}
