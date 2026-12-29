<?php
/**
 * BilledItems - records what a cycle billed, in an engine snapshot the cycle links to.
 *
 * Consecutive cycles that bill the same lines and totals share one snapshot.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use RuntimeException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Store the lines and totals cycles bill.
 */
final class BilledItems {

	/**
	 * The id of the contract's snapshot of `$items`: its newest items snapshot when that one is
	 * equal, whether or not a cycle links to it, else a new one.
	 *
	 * @param ContractLock  $lock  The caller's lock on the contract.
	 * @param ItemsSnapshot $items The lines and totals the cycle bills.
	 * @return int Snapshot id.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws RuntimeException If the snapshots could not be read or written.
	 */
	public static function store_or_reuse( ContractLock $lock, ItemsSnapshot $items ): int {
		$contract_id = $lock->get_contract_id();
		$snapshots   = Contracts::get_snapshots(
			$contract_id,
			[
				'type'  => SnapshotType::ITEMS,
				'limit' => 1,
			]
		);
		$newest      = $snapshots[0] ?? null;
		if ( null !== $newest && $items->matches( $newest ) ) {
			return $newest->get_id();
		}

		$stored = Contracts::add_snapshot(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'type'           => SnapshotType::ITEMS,
				'schema_version' => ItemsSnapshot::SCHEMA_VERSION,
				'payload'        => $items->to_payload(),
			],
			$lock
		);

		return $stored->get_id();
	}
}
