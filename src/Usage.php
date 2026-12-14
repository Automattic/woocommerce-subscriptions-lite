<?php
namespace Automattic\WooCommerce\SubscriptionsLite;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsLite\Admin\Preferences;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;

defined( 'ABSPATH' ) || exit;

/** Append aggregate counters to the existing opt-in WooCommerce tracker payload. */
final class Usage {
	public static function append( $data ) {
		if ( 'yes' !== get_option( 'woocommerce_allow_tracking', 'no' ) ) {
			return $data;
		}
		$plans = [];
		for ( $offset = 0; ; $offset += 100 ) {
			$page = Plans::list( [ 'extension_slug' => Package::EXTENSION_SLUG, 'status' => 'active', 'limit' => 100, 'offset' => $offset ] );
			$plans = array_merge( $plans, $page );
			if ( count( $page ) < 100 ) { break; }
		}
		$dates = array_filter( array_map( static function( $plan ) { return $plan->get_date_created_gmt(); }, $plans ) );
		$stats = [
			'plans' => count( $plans ), 'first_plan' => $dates ? substr( min( $dates ), 0, 10 ) : null,
			'pro_comparison_views' => (int) get_option( 'wcsl_pro_comparison_views' ),
			'products' => self::product_count( $plans ),
			'renewals' => array_fill_keys( [ 'paid', 'refused', 'recovered_by_retry', 'approval_required', 'held_for_stock', 'payment_pending' ], 0 ),
			'missed_renewals' => array_fill_keys( [ 'suspended', 'resumed_immediately', 'resumed_on_date', 'cancelled' ], 0 ),
			'statuses' => [], 'gateways' => [], 'no_saved_method' => 0, 'compatible_gateway' => false,
			'pro_active' => Launch::pro_active(), 'pro_data' => Launch::has_pro_data( false ),
			'first_subscription' => null, 'latest_subscription' => null, 'settings' => [], 'events' => [], 'orders' => [],
		];
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( 'yes' === $gateway->enabled && RenewalGateways::can_charge_renewals( $gateway->id ) ) { $stats['compatible_gateway'] = true; }
		}
		foreach ( Preferences::groups() as $fields ) {
			foreach ( $fields as $key => $field ) {
				if ( ! in_array( $field[1], [ 'text','textarea' ], true ) ) {
					$stats['settings'][ $key ] = get_option( 'wcsl_' . $key, $field[2] );
				}
			}
		}
		$seen = [];
		foreach ( Launch::contracts() as $c ) {
			$status = $c->get_status();
			if ( in_array( $status, [ 'draft', 'trash' ], true ) ) { continue; }
			$gateway = $c->get_payment_method() ?: 'none';
			$stats['statuses'][ $status ] = 1 + ( $stats['statuses'][ $status ] ?? 0 );
			$stats['gateways'][ $gateway ] = 1 + ( $stats['gateways'][ $gateway ] ?? 0 );
			$stats['no_saved_method'] += $c->get_payment_token_id() ? 0 : 1;
			$date = substr( (string) $c->get_start_gmt(), 0, 10 );
			if ( $date ) {
				$stats['first_subscription'] = min( $stats['first_subscription'] ?: $date, $date );
				$stats['latest_subscription'] = max( $stats['latest_subscription'] ?: $date, $date );
			}
			$recovery = null;
			$approval_orders = [];
			for ( $offset = 0; ; $offset += 100 ) {
				$history = Contracts::get_history( $c->get_id(), [ 'limit' => 100, 'offset' => $offset ] );
				foreach ( $history as $entry ) {
					$payload = $entry->get_payload();
					$type = $entry->get_type();
					$actor = $payload['actor']['role'] ?? '';
					if ( in_array( $actor, [ 'merchant', 'customer' ], true ) && in_array( $type, [ 'paused', 'pause-scheduled', 'skipped', 'cancellation-scheduled', 'cancelled' ], true ) ) {
						$key = $type . '_' . $actor;
						$stats['events'][ $key ] = ( $stats['events'][ $key ] ?? 0 ) + 1;
					}
					switch ( $type ) {
						case 'renewal-paid':
							++$stats['renewals']['paid'];
							if ( ! empty( $payload['recovered_by_retry'] ) ) { ++$stats['renewals']['recovered_by_retry']; }
							break;
						case 'renewal-failed': ++$stats['renewals']['refused']; break;
						case 'stock-delayed': ++$stats['renewals']['held_for_stock']; break;
						case 'payment-pending': ++$stats['renewals']['payment_pending']; break;
						case 'resumed':
							if ( 'merchant' === $actor ) { $recovery = 'resumed_immediately'; }
							break;
						case 'resume-scheduled': $recovery = 'resumed_on_date'; break;
						case 'cancelled': case 'cancellation-scheduled': $recovery = 'cancelled'; break;
						case 'missed-renewal':
							++$stats['missed_renewals']['suspended'];
							if ( $recovery ) { ++$stats['missed_renewals'][ $recovery ]; }
							$recovery = null;
							break;
					}
					// The older past-due event and newer refusal event can describe the same order.
					if ( in_array( $type, [ 'renewal-failed', 'past-due' ], true ) && ! empty( $payload['approval_required'] ) && ! empty( $payload['order_id'] ) ) {
						$approval_orders[ $payload['order_id'] ] = true;
					}
				}
				if ( count( $history ) < 100 ) { break; }
			}
			$stats['renewals']['approval_required'] += count( $approval_orders );
			for ( $offset = 0; ; $offset += 100 ) {
				$cycles = Contracts::get_cycles( $c->get_id(), 100, $offset );
				foreach ( $cycles as $cycle ) {
					$id = $cycle->get_order_id();
					if ( ! $id || isset( $seen[ $id ] ) ) { continue; }
					$order = wc_get_order( $id );
					if ( ! $order ) { continue; }
					$seen[ $id ] = true;
					$key = $order->get_currency() . ( $id === $c->get_origin_order_id() ? '_first' : '_renewal' );
					$stats['orders'][ $key ] = $stats['orders'][ $key ] ?? [ 'count' => 0, 'amount' => 0 ];
					++$stats['orders'][ $key ]['count'];
					$stats['orders'][ $key ]['amount'] += (float) $order->get_total();
				}
				if ( count( $cycles ) < 100 ) { break; }
			}
		}
		$data['subscriptions_lite'] = $stats;
		return $data;
	}
	/** Count published parent products with at least one active, billable choice. */
	private static function product_count( array $plans ): int {
		$active = [];
		foreach ( $plans as $plan ) {
			if ( BillingTerms::from_plan( $plan ) ) { $active[ $plan->get_id() ] = true; }
		}
		if ( ! $active ) { return 0; }
		$store = new ApplicabilityStore();
		$count = 0;
		for ( $page = 1; ; ++$page ) {
			$products = wc_get_products( [ 'status' => 'publish', 'type' => ApplicabilityStore::SUPPORTED_PRODUCT_TYPES, 'limit' => 100, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC', 'return' => 'ids' ] );
			update_meta_cache( 'post', $products );
			foreach ( $products as $id ) {
				$assignment = $store->get( $id );
				if ( ProductApplicability::MODE_INHERIT_ALL === $assignment->get_mode() || ( ProductApplicability::MODE_INHERIT_SELECT === $assignment->get_mode() && array_intersect_key( $active, array_flip( $assignment->get_plan_ids() ) ) ) ) { ++$count; }
			}
			if ( count( $products ) < 100 ) { return $count; }
		}
	}

}
