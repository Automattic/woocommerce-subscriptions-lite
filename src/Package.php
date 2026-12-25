<?php
/**
 * Main package class for WooCommerce Subscriptions Lite.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite;

defined( 'ABSPATH' ) || exit;

/**
 * Package entry point.
 *
 * Exposes the package version and root path and boots the feature modules.
 * Mirrors the WooCommerce Subscriptions Engine package shape so the same
 * accessors are available across the engine-family packages. Path and version
 * are read through these static accessors rather than global constants.
 */
final class Package {

	/**
	 * Package version. Kept in sync with the plugin header.
	 *
	 * Read via get_version(); intended consumers are the version-register shim
	 * (highest-version-wins registration) and asset cache-busting. No caller yet
	 * at the skeleton stage.
	 */
	const VERSION = '0.0.1-dev';

	/**
	 * Extension slug identifying Lite to the engine: consumer registration,
	 * plan ownership scoping, and every `Api\` facade call that takes a slug.
	 */
	const EXTENSION_SLUG = 'woocommerce-subscriptions-lite';

	/**
	 * Boot the package's feature modules.
	 */
	public static function init(): void {
		Bootstrap::init();
	}

	/**
	 * Return the version of the package.
	 */
	public static function get_version(): string {
		return self::VERSION;
	}

	/**
	 * Return the absolute path to the package root (no trailing slash).
	 */
	public static function get_path(): string {
		return dirname( __DIR__ );
	}

	/**
	 * Return the public URL to the package root (no trailing slash).
	 *
	 * Resolves from the package's own filesystem path so assets load correctly
	 * whether the package ships as the standalone Lite plugin or bundled inside
	 * the premium plugin under highest-version-wins. Uses
	 * `plugins_url()` against the package root directory (the parent of this
	 * file's `src/` directory) rather than a plugin-root constant so the URL
	 * tracks wherever the package physically lives.
	 */
	public static function get_url(): string {
		return untrailingslashit( plugins_url( '', dirname( __DIR__ ) . '/.' ) );
	}

	/**
	 * Return the dependencies and the version of a script or script module from the build. Before a
	 * build there are none, and the version is the package's.
	 *
	 * @param string $name Path of the script under `build/`, without the extension.
	 * @return array{dependencies: array<int, mixed>, version: string} A script module's dependencies can be arrays.
	 */
	public static function get_build_asset( string $name ): array {
		$asset_path = self::get_path() . "/build/{$name}.asset.php";
		$asset      = is_readable( $asset_path ) ? (array) require $asset_path : [];

		return [
			'dependencies' => (array) ( $asset['dependencies'] ?? [] ),
			'version'      => (string) ( $asset['version'] ?? self::get_version() ),
		];
	}
}
