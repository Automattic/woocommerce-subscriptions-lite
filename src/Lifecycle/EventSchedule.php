<?php
/**
 * Lite projects the earliest outstanding lifecycle change or notice onto the
 * engine's single event clock. Payment dates remain independent.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractEvents;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Email\Reminders;
use Automattic\WooCommerce\SubscriptionsLite\Email\StockNotices;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/** All dates in the projection are UTC. Only the owning extension interprets them. */
final class EventSchedule {
	/** Recalculate event dates when the merchant changes email eligibility. */
	public static function register(): void {
		foreach ( [
			'wcsl_renewal_reminder' => 'yes',
			'wcsl_promo_first'      => 'no',
			'wcsl_promo_second'     => 'no',
		] as $id => $default ) {
			$changed = static function ( $old, $settings ) use ( $default ) {
				// On add, WordPress passes the option name instead of an old value.
				if ( ( $old['enabled'] ?? $default ) !== ( $settings['enabled'] ?? $default ) ) {
					self::request_refresh();
				}
			};
			add_action( 'update_option_woocommerce_' . $id . '_settings', $changed, 10, 2 );
			add_action( 'add_option_woocommerce_' . $id . '_settings', $changed, 10, 2 );
			add_action( 'delete_option_woocommerce_' . $id . '_settings', [ self::class, 'request_refresh' ] );
		}
	}

	/** Ask the engine to re-evaluate this owner's contracts. */
	public static function request_refresh(): void {
		ContractEvents::request_refresh( Package::EXTENSION_SLUG );
	}

	/**
	 * The order also defines precedence at equal timestamps.
	 *
	 * @param ContractView $contract Locked contract.
	 * @param array        $state Lifecycle state.
	 * @return array<string,string> Applicable timers in UTC.
	 */
	private static function timers( ContractView $contract, array $state ): array {
		$status = $contract->get_status();
		if ( 'pending-cancellation' === $status ) {
			return array_filter( [ 'cancel_at' => $state['cancel_at'] ?? $contract->get_end_gmt() ] );
		}
		$keys  = [
			'active'    => [ 'expire_at', 'pause_at' ],
			'paused'    => [ 'expire_at', 'resume_at' ],
			'suspended' => [ 'expire_at', 'resume_at' ],
			'past-due'  => [ 'expire_at', 'retry_at' ],
		];
		$dates = [];
		foreach ( $keys[ $status ] ?? [] as $key ) {
			if ( ! empty( $state[ $key ] ) ) {
				$dates[ $key ] = $state[ $key ];
			}
		}
		asort( $dates, SORT_STRING );
		return $dates;
	}

	/**
	 * Select the next event without scheduling jobs or sending mail.
	 *
	 * @param ContractView $contract Locked contract.
	 */
	public static function next_date( ContractView $contract ): ?string {
		$state   = SubscriptionLifecycle::state( $contract->get_id() );
		$dates   = self::timers( $contract, $state );
		$dates[] = Reminders::next_date( $contract, $state );
		$dates[] = StockNotices::next_date( $contract, $state );
		$dates   = array_filter( $dates );
		return $dates ? min( $dates ) : null;
	}

	/**
	 * Run overdue state changes before considering mail. Reload after each change:
	 * a delayed tick can encounter both ends of a pause, or invalidate a retry.
	 *
	 * @param ContractView $contract Locked contract.
	 * @param array        $context Engine dispatch context.
	 */
	public static function handle( ContractView $contract, array $context ): void {
		$id   = $contract->get_id();
		$lock = $context['lock'] ?? null;
		if ( ! $lock instanceof ContractLock || $lock->get_contract_id() !== $id || Package::EXTENSION_SLUG !== $contract->get_extension_slug() ) {
			return;
		}
		HeldLocks::register( $lock );
		try {
			$attempted = [];
			$now       = gmdate( 'Y-m-d H:i:s' );
			while ( $contract ) {
				$due = array_diff_key( self::timers( $contract, SubscriptionLifecycle::state( $id ) ), $attempted );
				if ( ! $due || reset( $due ) > $now ) {
					break;
				}
				$key               = key( $due );
				$attempted[ $key ] = true;
				SubscriptionLifecycle::run_timer( $contract, $lock, $key, $due[ $key ] );
				$contract = Contracts::get( $id );
			}
			if ( $contract ) {
				Reminders::check( $contract );
				StockNotices::check( $contract );
				ContractEvents::refresh( Package::EXTENSION_SLUG, $lock );
			}
		} finally {
			// On a throw the engine keeps the lock and the old event remains due.
			HeldLocks::unregister( $lock, false );
		}
	}
}
