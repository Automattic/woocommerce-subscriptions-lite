<?php
namespace Automattic\WooCommerce\SubscriptionsLite\Email;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\CouponTerms;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\RenewalPolicy;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Launch;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;

defined( 'ABSPATH' ) || exit;

final class Reminders {
	public static function scan(): void {
		$stock = [];
		$first = null;
		foreach ( Launch::contracts() as $row ) {
			$c = Contracts::get( $row->get_id() );
			if ( ! $c ) { continue; }
			self::check( $c );
			foreach ( SubscriptionLifecycle::state( $row->get_id() )['stock_products'] ?? [] as $id ) {
				$stock[ $id ] = ( $stock[ $id ] ?? 0 ) + 1;
				$first = $first ?: $c;
			}
		}
		$previous = get_option( 'wcsl_waiting_products', [] );
		$summary = [];
		foreach ( $stock as $id => $count ) {
			$title = get_the_title( $id ) . ' (#' . $id . '): ' . $count . ' waiting';
			$summary[] = $title;
			if ( ! isset( $previous[ $id ] ) ) {
				Notifications::send( 'stock-first', $first, [ 'summary' => $title ], true );
			}
		}
		if ( $stock && time() - (int) get_option( 'wcsl_stock_digest_at', time() - WEEK_IN_SECONDS ) >= WEEK_IN_SECONDS ) {
			if ( $previous ) { Notifications::send( 'stock-weekly', $first, [ 'summary' => implode( '. ', $summary ) ], true ); }
			update_option( 'wcsl_stock_digest_at', time(), false );
		}
		if ( ! $stock ) { delete_option( 'wcsl_stock_digest_at' ); }
		if ( $previous !== $stock ) { update_option( 'wcsl_waiting_products', $stock, false ); }
	}

	public static function check( $c, bool $merchant_edit = false, bool $stock_returned = false ): void {
		if ( ! in_array( $c->get_status(), [ 'active','paused','suspended' ], true ) ) { return; }
		$s = SubscriptionLifecycle::state( $c->get_id() );
		if ( ! empty( $s['pause_at'] ) || ( ! empty( $s['stock_due'] ) && empty( $s['bank_due'] ) ) ) { return; }
		$due = $s['resume_at'] ?? $c->get_next_payment_gmt();
		$terms = ContractTerms::get_billing_terms_for( $c );
		if ( ! $due || ! $terms ) { return; }
		$end = strtotime( $due . ' UTC' );
		$n = $terms->get_interval();
		$unit = $terms->get_period();
		if ( $end <= time() || ( 'day' === $unit && $n <= 2 ) ) { return; }
		$length = $n * ( [ 'day' => 1, 'week' => 7, 'month' => 30, 'year' => 365 ][ $unit ] ?? 30 );
		$group = ( $length >= 365 || ( 'month' === $unit && $n >= 12 ) || ( 'week' === $unit && $n >= 52 ) ) ? 'annual' : ( $length > 31 ? 'intermediate' : 'short' );
		$prefix = 'wcsl_reminder_' . $group;
		$days = [ 'first' => (int) get_option( $prefix . '_days', 'short' === $group ? 3 : 30 ) ];
		if ( 'short' !== $group && 'yes' === get_option( $prefix . '_second', 'no' ) ) {
			$days['second'] = (int) get_option( $prefix . '_second_days', 15 );
		}
		if ( 'yes' === get_option( 'wcsl_bank_notice' ) && RenewalPolicy::is_bank_debit( $c ) ) {
			$days = [ 'first' => (int) get_option( 'wcsl_bank_days', 14 ) ];
		}
		$promo = CouponTerms::next_price_change( $c );
		$promo_days = [];
		if ( $promo ) {
			foreach ( [ 'first' => 10, 'second' => 7 ] as $key => $default ) {
				if ( 'yes' !== get_option( 'wcsl_promo_' . $key, 'no' ) ) { continue; }
				$lead = (int) get_option( 'wcsl_promo_' . $key . '_days', $default );
				$change = $promo['date_gmt']->getTimestamp();
				if ( $end === $change ) { $promo_days[] = $lead; }
				if ( time() >= $change - $lead * DAY_IN_SECONDS && $change > time() ) {
					self::once( $c, 'promo-' . $key, $change . ':' . $promo['amount'], [ 'date_gmt' => gmdate( 'Y-m-d H:i:s', $change ), 'previous_amount' => $c->get_billing_total(), 'amount' => $promo['amount'] ] );
				}
			}
		}
		$last = strtotime( ( $c->get_last_payment_gmt() ?: $c->get_start_gmt() ) . ' UTC' );
		foreach ( $days as $key => $lead ) {
			if ( array_filter( $promo_days, static function ( $p ) use ( $lead ) { return abs( $p - $lead ) <= 1; } ) ) { continue; }
			$send_at = $end - $lead * DAY_IN_SECONDS;
			if ( $send_at <= $last ) { $send_at = $last + DAY_IN_SECONDS; }
			if ( isset( $s['stopped_at'], $s['resume_at'] ) && $send_at < strtotime( $s['stopped_at'] . ' UTC' ) ) { continue; }
			$slot = 'wcsl_last_notice_' . $c->get_id() . '_' . $key;
			$period = $c->get_last_payment_gmt() ?: $c->get_start_gmt();
			$prior = get_option( $slot, [] );
			$identity = implode( ':', [ $key, $due, $c->get_billing_total(), $unit, $n ] );
			$correct = $merchant_edit && ( $prior['period'] ?? null ) === $period && ( $prior['identity'] ?? '' ) !== $identity;
			if ( time() >= $send_at || $correct || $stock_returned ) {
				// A return to earlier terms still needs a correction if an intervening
				// notice gave the subscriber different terms for this payment.
				if ( $correct ) {
					delete_option( self::receipt_key( $c, 'renewal-reminder', $identity ) );
				}
				if ( self::once( $c, 'renewal-reminder', $identity, [ 'stock_restored' => $stock_returned || ! empty( $s['bank_due'] ) ] ) ) {
					update_option( $slot, [ 'period' => $period, 'identity' => $identity ], false );
				}
			}
		}
	}

	private static function receipt_key( $c, string $kind, string $identity ): string {
		return 'wcsl_sent_' . md5( implode( '|', [ $c->get_id(), $kind, $identity ] ) );
	}

	private static function once( $c, string $kind, string $identity, array $payload = [] ): bool {
		$key = self::receipt_key( $c, $kind, $identity );
		if ( ! add_option( $key, time(), '', false ) ) { return false; }
		try {
			if ( Notifications::send( $kind, $c, $payload ) ) { return true; }
		} catch ( \Throwable $error ) {
			wc_get_logger()->error( $error->getMessage(), [ 'source' => 'wcsl-reminders' ] );
		}
		delete_option( $key );
		return false;
	}
}
