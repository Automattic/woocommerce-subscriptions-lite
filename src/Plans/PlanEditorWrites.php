<?php
/**
 * Serialize merchant plan writes and check the current Lite catalogue.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Plans;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Rest\PlansController;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

final class PlanEditorWrites {
	public static function register(): void {
		add_filter( 'rest_dispatch_request', [ self::class, 'dispatch' ], 10, 4 );
	}

	/** WordPress has already validated the request and checked the route's permission. */
	public static function dispatch( $result, WP_REST_Request $request, string $route, array $handler ) {
		$callback = $handler['callback'] ?? null;
		if ( null !== $result || ! is_array( $callback ) || ! $callback[0] instanceof PlansController ||
			! in_array( $callback[1], [ 'create_item', 'update_item' ], true ) ||
			Package::EXTENSION_SLUG !== $request->get_param( 'extension_slug' ) ) {
			return $result;
		}

		// The catalogue check and the engine write must run on the same side of the lock.
		// MySQL also releases this connection-scoped lock if the request terminates early.
		global $wpdb;
		$lock = 'wcsl_plans_' . md5( DB_NAME . ':' . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return new WP_Error( 'wcsl_catalog_busy', __( 'Another plan is being saved. Please try again.', 'woocommerce-subscriptions-lite' ), [ 'status' => 503 ] );
		}
		add_action( 'woocommerce_subscriptions_engine_validate_plan', [ self::class, 'check_duplicate' ], 20, 3 );
		try {
			return call_user_func( $callback, $request );
		} finally {
			remove_action( 'woocommerce_subscriptions_engine_validate_plan', [ self::class, 'check_duplicate' ], 20 );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** The engine passes the fully merged would-be plan, including on partial updates. */
	public static function check_duplicate( WP_Error $errors, PlanView $candidate, string $owner ): void {
		if ( Package::EXTENSION_SLUG !== $owner || $errors->has_errors() || 'archived' === $candidate->get_status() ) {
			return;
		}
		$settings = self::settings( $candidate );
		$offset = 0;
		do {
			$other_plans = Plans::list( [ 'extension_slug' => $owner, 'limit' => 100, 'offset' => $offset ] );
			foreach ( $other_plans as $other ) {
				if ( $other->get_id() !== $candidate->get_id() && 'archived' !== $other->get_status() && self::settings( $other ) === $settings ) {
					$errors->add( 'wcsl_duplicate_plan', __( 'A plan with these settings already exists.', 'woocommerce-subscriptions-lite' ) );
					return;
				}
			}
			$offset += count( $other_plans );
		} while ( 100 === count( $other_plans ) );
	}

	private static function settings( PlanView $plan ): array {
		$billing = $plan->get_billing_policy() ?? [];
		$trial = $billing['trial_duration'] ?? null;
		$pricing = PricingTerms::from_plan( $plan );
		return [
			$billing['period'] ?? null,
			(int) ( $billing['interval'] ?? 1 ),
			isset( $billing['min_cycles'] ) ? (int) $billing['min_cycles'] : null,
			isset( $billing['max_cycles'] ) ? (int) $billing['max_cycles'] : null,
			$trial ? [ $trial['unit'] ?? null, (int) ( $trial['length'] ?? 0 ) ] : null,
			$pricing->get_policies(),
			$pricing->get_one_time_fees(),
		];
	}
}
