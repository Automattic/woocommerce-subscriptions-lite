<?php
/**
 * Suspension - stop an active subscription's renewals until it is resumed or cancelled.
 *
 * Suspending takes effect at once and clears the next payment. An unpaid renewal is cancelled with
 * its order, so it cannot be paid while the subscription is suspended. Paid cycles, the end date
 * and the billing day stay as they are. So does a payment that awaits confirmation (its order is
 * On hold): if it is refused later, its order can still be paid. The history keeps the date it
 * cleared.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Suspend a contract.
 */
final class Suspension {

	/**
	 * Operation label of a suspension's contract lock.
	 */
	public const OPERATION = 'suspend';

	/**
	 * Whether a contract in `$status` can be suspended now.
	 *
	 * @param string $status Contract status slug.
	 */
	public static function can_suspend( string $status ): bool {
		return ContractStatus::ACTIVE === $status;
	}

	/**
	 * Suspend immediately for a merchant. A contract that is already suspended is
	 * returned as it is, with no new history entry.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null The suspended contract, a lock conflict, or null when Lite has no such contract.
	 * @throws LifecycleNotAllowedException If the contract is neither active nor suspended.
	 */
	public function suspend( int $contract_id ) {
		$lock     = HeldLocks::get( $contract_id );
		$acquired = null === $lock;
		if ( $acquired ) {
			$lock = HeldLocks::acquire( $contract_id, self::OPERATION );
			if ( null === $lock ) {
				return HeldLocks::get_conflict( $contract_id );
			}
		}

		try {
			$contract = Contracts::get( $contract_id );
			if ( null === $contract || Package::EXTENSION_SLUG !== $contract->get_extension_slug() ) {
				return null;
			}

			$status = $contract->get_status();
			if ( ContractStatus::SUSPENDED === $status ) {
				return $contract;
			}
			if ( ! self::can_suspend( $status ) ) {
				throw new LifecycleNotAllowedException( 'Only an active subscription can be suspended.' );
			}

			// Before the contract: if this throws, the subscription can still be suspended again.
			$latest_cycle = Cycles::get_latest( $contract_id );
			if ( null !== $latest_cycle ) {
				Cancellation::cancel_unpaid_cycle( $latest_cycle, ContractStatus::SUSPENDED, $lock );
			}

			$suspended_contract = Contracts::update(
				$contract_id,
				[
					'extension_slug'   => Package::EXTENSION_SLUG,
					'status'           => ContractStatus::SUSPENDED,
					'next_payment_gmt' => null,
				],
				$lock
			);
			if ( null === $suspended_contract ) {
				return null;
			}

			History::add( $suspended_contract, History::TYPE_SUSPENDED, [ 'payload' => [ 'next_payment_gmt' => $contract->get_next_payment_gmt() ] ] );

			return $suspended_contract;
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}
}
