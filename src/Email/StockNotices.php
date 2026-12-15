<?php
/**
 * First-hold and weekly merchant emails for out-of-stock renewals.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Email;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/** Waiting contracts share merchant delivery receipts, never a separate cron job. */
final class StockNotices {
	private const FIRST  = 'woocommerce_subscriptions_lite_stock_first_';
	private const WEEKLY = 'woocommerce_subscriptions_lite_stock_weekly';

	/**
	 * A new shortage requires an immediate first notice. Other contracts
	 * waiting for the same product follow the store's weekly receipt.
	 *
	 * @param ContractView $contract Locked contract.
	 * @param array        $state Lifecycle details.
	 */
	public static function next_date( ContractView $contract, array $state ): ?string {
		if ( 'active' !== $contract->get_status() || empty( $state['stock_products'] ) || ! empty( $state['bank_due'] ) ) {
			return null;
		}
		foreach ( $state['stock_products'] as $id ) {
			if ( ! get_option( self::FIRST . $id ) ) {
				return $state['stock_due'];
			}
		}
		return gmdate( 'Y-m-d H:i:s', (int) get_option( self::WEEKLY ) + WEEK_IN_SECONDS );
	}

	/**
	 * Only the lowest waiting contract ID for each message can send it.
	 * Its engine lock serializes delivery even when several workers run.
	 *
	 * @param ContractView $contract Contract currently held by the engine.
	 */
	public static function check( ContractView $contract ): void {
		$id  = $contract->get_id();
		$due = self::next_date( $contract, SubscriptionLifecycle::state( $id ) );
		if ( ! $due || $due > gmdate( 'Y-m-d H:i:s' ) ) {
			return;
		}
		$waiting = self::waiting();
		$summary = [];
		$last    = (int) get_option( self::WEEKLY );
		foreach ( $waiting as $product => $ids ) {
			$line      = get_the_title( $product ) . ' (#' . $product . '): ' . count( $ids ) . ' waiting';
			$summary[] = $line;
			if ( $id === $ids[0] && ! get_option( self::FIRST . $product ) && self::deliver( 'stock-first', $contract, $line ) ) {
				update_option( self::FIRST . $product, true, false );
				add_option( self::WEEKLY, time(), '', false );
			}
		}
		if ( $last && time() >= $last + WEEK_IN_SECONDS && $waiting && reset( $waiting )[0] === $id && self::deliver( 'stock-weekly', $contract, implode( '. ', $summary ) ) ) {
			update_option( self::WEEKLY, time(), false );
		}
	}

	/**
	 * Disabled messages are skipped for this period. A failed transport stays due.
	 *
	 * @param string       $kind Email type.
	 * @param ContractView $contract Waiting subscription.
	 * @param string       $summary Products and counts.
	 */
	private static function deliver( string $kind, ContractView $contract, string $summary ): bool {
		$email = WC()->mailer()->get_emails()[ 'wcsl_merchant_' . str_replace( '-', '_', $kind ) ] ?? null;
		try {
			return $email && ( ! $email->is_enabled() || Notifications::send( $kind, $contract, [ 'summary' => $summary ], true ) );
		} catch ( \Throwable $error ) {
			wc_get_logger()->error( $error->getMessage(), [ 'source' => Package::EXTENSION_SLUG ] );
			return false;
		}
	}

	/**
	 * End each shortage when its final subscription stops waiting.
	 *
	 * @param array $removed Products previously blocking the renewal.
	 */
	public static function resolved( array $removed ): void {
		if ( ! $removed ) {
			return;
		}
		$waiting = self::waiting();
		foreach ( $removed as $product ) {
			if ( empty( $waiting[ $product ] ) ) {
				delete_option( self::FIRST . $product );
			}
		}
		if ( ! $waiting ) {
			delete_option( self::WEEKLY );
		}
	}

	/** Read lifecycle data in pages, only when a message is due or stock clears. */
	private static function waiting(): array {
		$waiting = [];
		$cursor  = 0;
		do {
			$rows   = Contracts::list(
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'status'         => 'active',
					'limit'          => 100,
					'order'          => 'ASC',
					'after_id'       => $cursor,
				]
			);
			$ids    = array_map(
				static function ( $row ) {
					return $row->get_id();
				},
				$rows
			);
			$states = Contracts::get_meta_for_contracts( $ids, SubscriptionLifecycle::META );
			foreach ( $ids as $cursor ) {
				if ( empty( $states[ $cursor ]['bank_due'] ) ) {
					foreach ( $states[ $cursor ]['stock_products'] ?? [] as $product ) {
						$waiting[ $product ][] = $cursor;
					}
				}
			}
			$more = 100 === count( $rows );
		} while ( $more );
		return $waiting;
	}
}
