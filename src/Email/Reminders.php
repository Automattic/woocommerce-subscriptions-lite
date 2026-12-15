<?php
/**
 * Upcoming renewal and promotional notices.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Email;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\CouponTerms;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\RenewalPolicy;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;

defined( 'ABSPATH' ) || exit;

/** Determine eligibility and remember successful deliveries. */
final class Reminders {
	/**
	 * Compute the clock from the same pending notices that delivery uses.
	 *
	 * @param ContractView $c Contract under lock.
	 * @param array        $state Lifecycle state.
	 */
	public static function next_date( ContractView $c, array $state ): ?string {
		$dates = array_column( self::pending( $c, $state ), 'at' );
		return $dates ? gmdate( 'Y-m-d H:i:s', min( $dates ) ) : null;
	}

	/**
	 * A failed transport leaves the notice due for the next engine tick.
	 *
	 * @param ContractView $c Contract under lock.
	 * @param bool         $merchant_edit Check for corrections.
	 * @param bool         $stock_returned Send the bank debit notice immediately.
	 */
	public static function check( ContractView $c, bool $merchant_edit = false, bool $stock_returned = false ): void {
		foreach ( self::pending( $c, SubscriptionLifecycle::state( $c->get_id() ), $merchant_edit, $stock_returned ) as $notice ) {
			if ( $notice['at'] > time() ) {
				continue;
			}
			$slot = $notice['slot'];
			$sent = false;
			try {
				$sent = Notifications::send( $notice['kind'], $c, $notice['payload'] );
			} catch ( \Throwable $error ) {
				wc_get_logger()->error( $error->getMessage(), [ 'source' => 'wcsl-reminders' ] );
			}
			if ( $sent ) {
				update_option(
					$slot,
					[
						'identity' => $notice['identity'],
						'period'   => $notice['period'],
					],
					false
				);
			} elseif ( $notice['immediate'] ) {
				// Retry a correction even if the new renewal is months away.
				$prior             = get_option( $slot, [] );
				$prior['retry']    = $notice['identity'];
				$prior['retry_at'] = $notice['at'];
				update_option( $slot, $prior, false );
			}
		}
	}

	/**
	 * Return unacknowledged notices, including future ones. No delivery or writes.
	 *
	 * @param ContractView $c Contract under lock.
	 * @param array        $s Lifecycle state.
	 * @param bool         $merchant_edit Check for corrections.
	 * @param bool         $stock_returned Send the bank debit notice immediately.
	 */
	private static function pending( ContractView $c, array $s, bool $merchant_edit = false, bool $stock_returned = false ): array {
		$notices = [];
		if ( ! in_array( $c->get_status(), [ 'active', 'paused', 'suspended' ], true ) ) {
			return [];
		}
		if ( ! empty( $s['pause_at'] ) || ( ! empty( $s['stock_due'] ) && empty( $s['bank_due'] ) ) ) {
			return [];
		}
		$due = $s['resume_at'] ?? $c->get_next_payment_gmt();
		if ( ! $due ) {
			return [];
		}
		$terms = ContractTerms::get_billing_terms_for( $c );
		if ( ! $terms ) {
			return [];
		}
		$end  = strtotime( $due . ' UTC' );
		$n    = $terms->get_interval();
		$unit = $terms->get_period();
		if ( $end <= time() || ( 'day' === $unit && $n <= 2 ) ) {
			return [];
		}
		$length = $n * ( [
			'day'   => 1,
			'week'  => 7,
			'month' => 30,
			'year'  => 365,
		][ $unit ] ?? 30 );
		$group  = ( $length >= 365 || ( 'month' === $unit && $n >= 12 ) || ( 'week' === $unit && $n >= 52 ) ) ? 'annual' : ( $length > 31 ? 'intermediate' : 'short' );
		$prefix = 'wcsl_reminder_' . $group;
		$days   = [ 'first' => (int) get_option( $prefix . '_days', 'short' === $group ? 3 : 30 ) ];
		if ( 'short' !== $group && 'yes' === get_option( $prefix . '_second', 'no' ) ) {
			$days['second'] = (int) get_option( $prefix . '_second_days', 15 );
		}
		if ( 'yes' === get_option( 'wcsl_bank_notice' ) && RenewalPolicy::is_bank_debit( $c ) ) {
			$days = [ 'first' => (int) get_option( 'wcsl_bank_days', 14 ) ];
		}
		if ( 'no' === ( get_option( 'woocommerce_wcsl_renewal_reminder_settings', [] )['enabled'] ?? 'yes' ) ) {
			$days = [];
		}
		$promo      = 'yes' === get_option( 'wcsl_promo_first' ) || 'yes' === get_option( 'wcsl_promo_second' ) ? CouponTerms::next_price_change( $c ) : null;
		$promo_days = [];
		if ( $promo ) {
			foreach ( [
				'first'  => 10,
				'second' => 7,
			] as $key => $default ) {
				if ( 'yes' !== get_option( 'wcsl_promo_' . $key, 'no' ) ) {
					continue;
				}
				$lead   = (int) get_option( 'wcsl_promo_' . $key . '_days', $default );
				$change = $promo['date_gmt']->getTimestamp();
				if ( $end === $change ) {
					$promo_days[] = $lead;
				}
				if ( $change > time() ) {
					self::include_notice(
						$notices,
						$c,
						'promo-' . $key,
						'promo-' . $key,
						$change - $lead * DAY_IN_SECONDS,
						$change . ':' . $promo['amount'],
						[
							'date_gmt'        => gmdate( 'Y-m-d H:i:s', $change ),
							'previous_amount' => $c->get_billing_total(),
							'amount'          => $promo['amount'],
						]
					);
				}
			}
		}
		$last = strtotime( ( $c->get_last_payment_gmt() ?? $c->get_start_gmt() ) . ' UTC' );
		foreach ( $days as $key => $lead ) {
			if ( array_filter(
				$promo_days,
				static function ( $p ) use ( $lead ) {
					return abs( $p - $lead ) <= 1;
				}
			) ) {
				continue;
			}
			$send_at = $end - $lead * DAY_IN_SECONDS;
			if ( $send_at <= $last ) {
				$send_at = $last + DAY_IN_SECONDS;
			}
			if ( isset( $s['stopped_at'], $s['resume_at'] ) && $send_at < strtotime( $s['stopped_at'] . ' UTC' ) ) {
				continue;
			}
			$identity = implode( ':', [ $key, $due, $c->get_billing_total(), $unit, $n ] );
			self::include_notice(
				$notices,
				$c,
				'renewal-reminder',
				$key,
				$send_at,
				$identity,
				[ 'stock_restored' => $stock_returned || ! empty( $s['bank_due'] ) ],
				$merchant_edit,
				$stock_returned
			);
		}
		return $notices;
	}

	/**
	 * Keep one receipt per slot.
	 *
	 * @param array        $notices Eligible notices, updated by reference.
	 * @param ContractView $c Contract under lock.
	 * @param string       $kind WooCommerce email type.
	 * @param string       $key Slot within this period.
	 * @param int          $at Intended send time.
	 * @param string       $identity Payment terms covered by this notice.
	 * @param array        $payload Email data.
	 * @param bool         $edit Check for corrections.
	 * @param bool         $stock Stock was restored.
	 */
	private static function include_notice( array &$notices, ContractView $c, string $kind, string $key, int $at, string $identity, array $payload, bool $edit = false, bool $stock = false ): void {
		$slot   = 'wcsl_last_notice_' . $c->get_id() . '_' . $key;
		$prior  = get_option( $slot, [] );
		$period = $c->get_last_payment_gmt() ?? $c->get_start_gmt();
		if ( ( $prior['identity'] ?? null ) === $identity ) {
			return;
		}
		$retry     = ( $prior['retry'] ?? null ) === $identity;
		$correct   = $edit && isset( $prior['identity'] ) && ( $prior['period'] ?? null ) === $period;
		$immediate = $correct || $stock || $retry;
		if ( $immediate ) {
			$at = $retry ? $prior['retry_at'] : time();
		}
		$notices[] = compact( 'kind', 'at', 'identity', 'period', 'slot', 'payload', 'immediate' );
	}
}
