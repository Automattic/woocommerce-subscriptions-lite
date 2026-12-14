<?php
/** Subscription list analytics based on dated events and actual WooCommerce orders. */
namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;

defined( 'ABSPATH' ) || exit;

final class Analytics {
	private static $events = [];

	const DAILY = 'woocommerce_subscriptions_lite_daily_figures';
	const SNAPSHOTS = 'woocommerce_subscriptions_lite_daily_figures_history';

	public static function register(): void {
		add_action( 'init', static function() {
			if ( ! wp_next_scheduled( self::DAILY ) ) { wp_schedule_event( time() + 60, 'daily', self::DAILY ); }
		} );
		add_action( self::DAILY, [ self::class, 'snapshot' ] );
	}

	public static function monthly( ContractView $c ): float {
		$t = ContractTerms::get_billing_terms_for( $c );
		if ( ! $t || ! SubscriptionLifecycle::has_access( $c ) ) { return 0.0; }
		$factor = [ 'day'=>365.0/12, 'week'=>52.0/12, 'month'=>1, 'year'=>1.0/12 ][ $t->get_period() ] ?? 0;
		return ( (float) $c->get_billing_total() - $c->get_tax_total() - $c->get_shipping_total() ) * $factor / $t->get_interval();
	}

	public static function snapshot(): void {
		$saved = get_option( self::SNAPSHOTS, [] );
		$entry = [ 'active'=>0, 'mrr'=>[] ];
		foreach ( SubscriptionList::all() as $c ) {
			if ( SubscriptionLifecycle::has_access( $c ) ) {
				++$entry['active'];
				$cur = $c->get_currency();
				$entry['mrr'][ $cur ] = ( $entry['mrr'][ $cur ] ?? 0 ) + self::monthly( $c );
			}
		}
		$saved[ wp_date( 'Y-m-d' ) ] = $entry;
		$cutoff = wp_date( 'Y-m-d', time() - 95 * DAY_IN_SECONDS );
		foreach ( array_keys( $saved ) as $date ) { if ( $date < $cutoff ) { unset( $saved[ $date ] ); } }
		update_option( self::SNAPSHOTS, $saved, false );
	}


	private static function events( ContractView $c ): array {
		$id = $c->get_id();
		if ( isset( self::$events[ $id ] ) ) { return self::$events[ $id ]; }
		$history = [];
		for ( $offset = 0; ; $offset += 100 ) {
			$page = Contracts::get_history( $id, [ 'limit'=>100, 'offset'=>$offset ] );
			$history = array_merge( $history, $page );
			if ( count( $page ) < 100 ) { break; }
		}
		$events = [ 'new' => [ strtotime( $c->get_start_gmt() . ' UTC' ) ], 'cancelled' => [], 'churned' => [], 'reactivated' => [] ];
		$pending = null;
		foreach ( array_reverse( $history ) as $e ) {
			$ts = strtotime( $e->get_date_created_gmt() . ' UTC' );
			switch ( $e->get_type() ) {
				case 'cancellation-scheduled': $pending = $ts; break;
				case 'cancellation-undone': $pending = null; break;
				case 'cancelled':
					$events['cancelled'][] = $pending ?? $ts;
					$events['churned'][] = $ts; $pending = null; break;
				case 'reactivated':
					if ( ! empty( $events['churned'] ) ) { $events['reactivated'][] = $ts; }
					break;
			}
		}
		if ( null !== $pending ) { $events['cancelled'][] = $pending; }
		return self::$events[ $id ] = $events;
	}

	private static function period( $days ): int { return in_array( (int) $days, [ 7,30,90 ], true ) ? (int) $days : 30; }
	public static function matches( ContractView $c, array $filters ): bool {
		$from = time() - self::period( $filters['period'] ?? 30 ) * DAY_IN_SECONDS;
		foreach ( self::events( $c )[ $filters['metric'] ] ?? [] as $ts ) { if ( $ts >= $from ) { return true; } }
		return false;
	}

	public static function data( int $days = 30 ): array {
		$days = self::period( $days );
		$now = time();
		$start = $now - $days * DAY_IN_SECONDS;
		$previous = $start - $days * DAY_IN_SECONDS;
		$counts = [ 'new'=>[0,0], 'cancelled'=>[0,0], 'churned'=>[0,0], 'reactivated'=>[0,0] ];
		$money = [];
		$active = 0;
		$earliest = $now;
		$orders = [];
		foreach ( SubscriptionList::all() as $id => $c ) {
			if ( 'trash' === SubscriptionList::status( $c ) ) { continue; }
			$currency = $c->get_currency();
			if ( ! isset( $money[ $currency ] ) ) { $money[ $currency ] = [ 0,0,0 ]; }
			$money[ $currency ][0] += self::monthly( $c );
			if ( SubscriptionLifecycle::has_access( $c ) ) { ++$active; }
			$earliest = min( $earliest, strtotime( $c->get_start_gmt() . ' UTC' ) );
			foreach ( self::events( $c ) as $kind => $dates ) {
				foreach ( $dates as $ts ) { if ( $ts >= $previous && $ts <= $now ) { ++$counts[ $kind ][ $ts >= $start ? 0 : 1 ]; } }
			}
			$orders[ $c->get_origin_order_id() ] = true;
			for ( $offset = 0; ; $offset += 100 ) {
				$cycles = Contracts::get_cycles( $id, 100, $offset );
				foreach ( $cycles as $cycle ) { if ( $cycle->get_order_id() ) { $orders[ $cycle->get_order_id() ] = true; } }
				if ( count( $cycles ) < 100 ) { break; }
			}
		}
		foreach ( array_keys( $orders ) as $oid ) {
			$o = $oid ? wc_get_order( $oid ) : null;
			if ( ! $o || ! $o->get_date_paid() ) { continue; }
			$currency = $o->get_currency();
			if ( ! isset( $money[ $currency ] ) ) { $money[ $currency ] = [ 0,0,0 ]; }
			$paid = $o->get_date_paid()->getTimestamp();
			if ( $paid >= $previous && $paid <= $now ) { $money[ $currency ][ $paid >= $start ? 1 : 2 ] += $o->get_total(); }
			foreach ( $o->get_refunds() as $refund ) {
				$ts = $refund->get_date_created()->getTimestamp();
				if ( $ts >= $previous && $ts <= $now ) { $money[ $currency ][ $ts >= $start ? 1 : 2 ] -= $refund->get_amount(); }
			}
		}
		$snapshots = get_option( self::SNAPSHOTS, [] );
		$prior = $snapshots[ wp_date( 'Y-m-d', $start ) ] ?? null;
		if ( null === $prior && $earliest >= $start ) { $prior = [ 'active'=>0, 'mrr'=>[] ]; }
		return [
			'period' => $days,
			'counts' => $counts,
			'money' => $money,
			'active' => $active,
			'prior' => $prior,
			'updated' => wp_date( 'M j, Y H:i T' ),
		];
	}

	public static function render(): void {
		$data = self::data( (int) ( $_GET['period'] ?? 30 ) );
		$days = $data['period'];
		$counts = $data['counts'];
		$money = $data['money'];
		$active = $data['active'];
		$prior = $data['prior'];

		echo '<section><h2>Subscription overview</h2><p>';
		foreach ( [7,30,90] as $d ) { echo '<a href="' . esc_url( PageController::page_url( [ 'period'=>$d ] ) ) . '">' . esc_html( "$d days" ) . '</a> '; }
		echo '</p><table class="widefat striped"><thead><tr><th>Subscriptions</th><th>Last ' . $days . ' days</th><th>Previous ' . $days . ' days</th></tr></thead><tbody>';
		foreach ( $counts as $metric => $values ) {
			echo '<tr><th>' . esc_html( ucfirst( $metric ) ) . '</th><td><a href="' . esc_url( PageController::page_url( [ 'period'=>$days, 'metric'=>$metric ] ) ) . '">' . absint( $values[0] ) . '</a></td><td>' . absint( $values[1] ) . '</td></tr>';
		}
		foreach ( $money as $currency => $values ) {
			echo '<tr><th>Revenue collected (' . esc_html( $currency ) . ')</th><td>' . wp_kses_post( wc_price( $values[1], [ 'currency' => $currency ] ) ) . '</td><td>' . wp_kses_post( wc_price( $values[2], [ 'currency' => $currency ] ) ) . '</td></tr>';
		}
		echo '</tbody></table><h3>As of now</h3><table class="widefat striped"><thead><tr><th>Measure</th><th>Now</th><th>' . $days . ' days ago</th></tr></thead><tbody>';
		echo '<tr><th>Active subscriptions</th><td><a href="' . esc_url( PageController::page_url( [ 'status'=>'active' ] ) ) . '">' . $active . '</a></td><td>' . ( null === $prior ? 'No snapshot' : absint( $prior['active'] ) ) . '</td></tr>';
		foreach ( $money as $currency => $values ) {
			echo '<tr><th>Approximate monthly recurring revenue (' . esc_html( $currency ) . ')</th><td>' . wp_kses_post( wc_price( $values[0], [ 'currency'=>$currency ] ) ) . '</td><td>' . ( null === $prior ? 'No snapshot' : wp_kses_post( wc_price( $prior['mrr'][ $currency ] ?? 0, [ 'currency'=>$currency ] ) ) ) . '</td></tr>';
		}
		echo '</tbody></table><p>Assumes renewals are paid on time and excludes skips, stock delays, refunds and failed payments. Updated ' . esc_html( wp_date( 'M j, Y H:i T' ) ) . '.</p></section>';
	}
}
