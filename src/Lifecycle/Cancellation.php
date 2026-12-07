<?php
/**
 * Cancellation - cancel a subscription now or at the end of the current period.
 *
 * Both modes clear the contract's next-due moment, which is what stops renewals, and its
 * {@see HoldAnchor}. Cancelling now also cancels a renewal order that can still be paid; one
 * whose payment awaits confirmation is left to {@see Settlement}. Both run under the engine's
 * contract lock ({@see HeldLocks}).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\Settlement;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\UnpaidRenewal;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Cancel a contract.
 */
final class Cancellation {

	/**
	 * Operation label of a cancellation's contract lock.
	 */
	public const OPERATION = 'cancel';

	/**
	 * Statuses {@see self::cancel()} moves to cancelled.
	 */
	private const CANCELLABLE_STATUSES = [ ContractStatus::DRAFT, ContractStatus::ACTIVE, ContractStatus::ON_HOLD, ContractStatus::PENDING_CANCELLATION ];

	/**
	 * Whether a contract in `$status` can be cancelled now.
	 *
	 * @param string $status Contract status slug.
	 */
	public static function can_cancel( string $status ): bool {
		return in_array( $status, self::CANCELLABLE_STATUSES, true );
	}

	/**
	 * Cancel a draft, active, on-hold or pending-cancellation contract now, under its lock, after
	 * its unpaid renewal order ({@see UnpaidRenewal::cancel()}). Cancelling a cancelled contract
	 * only cancels an order still left payable, and succeeds.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null The cancelled contract; a lock conflict when another
	 *                                    operation holds the lock; null when it does not exist or is not Lite's.
	 * @throws LifecycleNotAllowedException If the contract's status cannot be cancelled.
	 */
	public function cancel( int $contract_id ) {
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
			if ( null === $contract ) {
				return null;
			}

			$status = $contract->get_status();
			if ( ContractStatus::CANCELLED !== $status && ! self::can_cancel( $status ) ) {
				throw new LifecycleNotAllowedException( 'Only a draft, active, on-hold or pending-cancellation contract can be cancelled.' );
			}

			// Before the contract, so a cancel that fails part way can be repeated.
			UnpaidRenewal::cancel( $lock );

			$cancelled_contract = $contract;
			if ( ContractStatus::CANCELLED !== $status ) {
				$cancelled_contract = Contracts::update(
					$contract_id,
					[
						'extension_slug'   => Package::EXTENSION_SLUG,
						'status'           => ContractStatus::CANCELLED,
						'next_payment_gmt' => null,
					],
					$lock
				);
				if ( null === $cancelled_contract ) {
					return null;
				}

				History::add( $cancelled_contract, History::TYPE_CANCELLED );

				HoldAnchor::clear( $lock );
			}

			/**
			 * Fires after a contract is cancelled, also for a repeated cancel. Runs under the
			 * contract lock: a callback writes the contract with `HeldLocks::get( $id )`, since
			 * an unlocked write is refused, and passes `$contract->get_extension_slug()` as the
			 * owner; a non-owner slug throws.
			 *
			 * @param ContractView $cancelled_contract The cancelled contract.
			 */
			do_action( 'woocommerce_subscriptions_lite_contract_cancelled', $cancelled_contract );

			return $cancelled_contract;
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * Wind an active or on-hold contract down at the end of the current period, under its
	 * lock: it moves to pending-cancellation and, when it has no end date yet, ends at its
	 * next-due moment (the hold anchor for a held contract). Repeating it on a
	 * pending-cancellation contract writes nothing and still succeeds. With a renewal order that
	 * can still be paid, no paid period is left to wait for: the contract is cancelled now.
	 *
	 * @param int $contract_id Contract id.
	 * @return ContractView|WP_Error|null The pending-cancellation or cancelled contract; a lock conflict when another
	 *                                    operation holds the lock; null when it does not exist or is not Lite's.
	 * @throws LifecycleNotAllowedException If the contract is not active, on hold or pending cancellation.
	 */
	public function cancel_at_period_end( int $contract_id ) {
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
			if ( null === $contract ) {
				return null;
			}

			$status = $contract->get_status();
			if ( ! in_array( $status, [ ContractStatus::ACTIVE, ContractStatus::ON_HOLD, ContractStatus::PENDING_CANCELLATION ], true ) ) {
				throw new LifecycleNotAllowedException( 'Only an active or on-hold contract can be cancelled at period end.' );
			}

			if ( UnpaidRenewal::has_payable_order( $contract_id ) ) {
				return $this->cancel( $contract_id );
			}

			$pending_contract = $contract;
			if ( ContractStatus::PENDING_CANCELLATION !== $status ) {
				$pending_contract = Contracts::update( $contract_id, [ 'extension_slug' => Package::EXTENSION_SLUG ] + $this->get_period_end_fields( $contract ), $lock );
				if ( null === $pending_contract ) {
					return null;
				}

				History::add( $pending_contract, History::TYPE_CANCELLATION_SCHEDULED, [ 'payload' => [ 'end_gmt' => $pending_contract->get_end_gmt() ] ] );

				HoldAnchor::clear( $lock );
			}

			/**
			 * Fires after a contract is set to end with its current period, also for a repeat.
			 * Runs under the contract lock: a callback writes the contract with
			 * `HeldLocks::get( $id )`, since an unlocked write is refused, and passes
			 * `$contract->get_extension_slug()` as the owner; a non-owner slug throws.
			 *
			 * @param ContractView $pending_contract The pending-cancellation contract.
			 */
			do_action( 'woocommerce_subscriptions_lite_contract_pending_cancellation', $pending_contract );

			return $pending_contract;
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * The fields that wind `$contract` down: pending-cancellation, no next-due moment, and
	 * the period end as its end date unless one is already set.
	 *
	 * @param ContractView $contract Active or on-hold contract.
	 * @return array<string, string|null>
	 */
	private function get_period_end_fields( ContractView $contract ): array {
		$fields = [
			'status'           => ContractStatus::PENDING_CANCELLATION,
			'next_payment_gmt' => null,
		];

		$period_end = $contract->get_next_payment_gmt();
		if ( null === $period_end && ContractStatus::ON_HOLD === $contract->get_status() ) {
			$period_end = HoldAnchor::read( $contract->get_id() );
		}

		if ( null === $contract->get_end_gmt() && null !== $period_end ) {
			$fields['end_gmt'] = $period_end;
		}

		return $fields;
	}
}
