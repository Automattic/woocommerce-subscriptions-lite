<?php
/**
 * Record an unpaid renewal and stop scheduled collection.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Past due subscriptions.
 */
final class PastDue {

	/**
	 * The renewal failed.
	 */
	public const REASON_RENEWAL_FAILED = 'renewal-failed';

	/**
	 * The renewal order is pending payment.
	 */
	public const REASON_AWAITING_PAYMENT = 'awaiting-payment';

	/**
	 * Mark the contract past due for its current renewal under the caller's lock.
	 * Further failures can update the attempt without repeating the status event.
	 *
	 * @param ContractLock         $lock     The caller's lock on the contract.
	 * @param ContractView         $contract The contract as read under `$lock`.
	 * @param CycleView            $cycle    The unpaid renewal's cycle.
	 * @param string               $reason   Why: {@see self::REASON_RENEWAL_FAILED} or {@see self::REASON_AWAITING_PAYMENT}.
	 * @param array<string, mixed> $fields   Further contract fields to write with the status.
	 * @throws ContractLockedException If the lock was lost.
	 */
	public static function mark( ContractLock $lock, ContractView $contract, CycleView $cycle, string $reason, array $fields = [] ): void {
		if ( ! SubscriptionStatuses::is_renewing( $contract->get_status() ) ) {
			return;
		}

		$updated = Contracts::update(
			$lock->get_contract_id(),
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'status'           => ContractStatus::PAST_DUE,
				'next_payment_gmt' => null,
			] + $fields,
			$lock
		);
		if ( null === $updated || ContractStatus::PAST_DUE === $contract->get_status() ) {
			return;
		}

		History::add_system(
			$updated->get_id(),
			History::TYPE_PAST_DUE,
			[
				'cycle_id' => $cycle->get_id(),
				'payload'  => [ 'reason' => $reason ],
			]
		);
	}
}
