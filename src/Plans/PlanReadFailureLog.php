<?php
/**
 * PlanReadFailureLog - one log line per failed plan read, per request.
 *
 * A cart is priced several times per request, each line is displayed by several hooks
 * (classic cart, mini-cart, Store API), and a product list shows many products that share a
 * plan list; each one reads plans. When such a read fails, the first failure for a key (a
 * cart item, a plan list) is logged and the rest of the request stays quiet.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Plans
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Plans;

use RuntimeException;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Request-scoped record of the keys whose failed plan read is already logged.
 */
final class PlanReadFailureLog {

	/**
	 * Keys whose failed plan read was logged in this request.
	 *
	 * @var array<string, true>
	 */
	private static $logged_keys = [];

	/**
	 * Log a failed plan read with the engine message, which customer-facing text never shows,
	 * unless a failure for the same key was already logged in this request. A read without a
	 * key is always logged.
	 *
	 * @param string           $key     What was read (a cart item key, a plan list key), or ''.
	 * @param string           $context What failed, with the class prefix.
	 * @param RuntimeException $error   The read failure.
	 */
	public static function log( string $key, string $context, RuntimeException $error ): void {
		if ( '' !== $key ) {
			if ( isset( self::$logged_keys[ $key ] ) ) {
				return;
			}
			self::$logged_keys[ $key ] = true;
		}

		wc_get_logger()->error( sprintf( '%s: %s', $context, $error->getMessage() ), [ 'source' => Package::EXTENSION_SLUG ] );
	}

	/**
	 * Forget the logged keys, so each test starts a fresh request.
	 *
	 * @internal For tests only.
	 */
	public static function reset(): void {
		self::$logged_keys = [];
	}
}
