<?php
/**
 * PendingOperations - finishes an interrupted operation before the next one starts on the same
 * subscription.
 *
 * An operation with several writes stores a {@see PendingOperation} before its first one and
 * removes it after the last. A flow that takes the contract's lock with {@see self::acquire()}
 * finishes a record left behind first. A scheduled retry does it when no other flow comes first;
 * a retry whose own process dies leaves the record to the next flow. After
 * {@see self::MAX_ATTEMPTS} attempts, or an error a retry cannot fix, the record is removed and a
 * history entry asks the merchant to check the subscription, so it never stays blocked.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\ScheduledActions;
use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Start, finish and retry operations that keep a record.
 */
final class PendingOperations {

	/**
	 * Operation label of a scheduled retry's contract lock.
	 */
	public const OPERATION = 'finish-operation';

	/**
	 * Contract meta holding the record; a contract has at most one.
	 */
	private const META_KEY = '_wcsl_pending_operation';

	/**
	 * Attempts, the operation's own run included, after which it is given up.
	 */
	private const MAX_ATTEMPTS = 3;

	/**
	 * Delay of a retry that must run once a contract lock taken now has expired.
	 */
	private const RETRY_AFTER_LOCK_EXPIRY_SECONDS = ContractLock::TTL_SECONDS + ScheduledActions::LOCK_RETRY_DELAY_SECONDS;

	/**
	 * Bind the scheduled retry.
	 */
	public static function register(): void {
		add_action( 'woocommerce_subscriptions_lite_finish_operation', [ self::class, 'handle_scheduled_retry' ] );
	}

	/**
	 * Take the contract's lock for `$operation` and finish what an earlier operation left. Use it
	 * in place of {@see HeldLocks::acquire()}; release the lock with {@see HeldLocks::release()}.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $operation   Operation label.
	 * @return ContractLock|null Null when the lock is taken, Lite has no such contract, or the
	 *                           earlier operation could not be finished; {@see HeldLocks::get_conflict()}
	 *                           tells a missing contract from the other two.
	 */
	public static function acquire( int $contract_id, string $operation ): ?ContractLock {
		$lock = HeldLocks::acquire( $contract_id, $operation );
		if ( null === $lock ) {
			return null;
		}

		$finished = self::finish( $lock );
		if ( ! $finished ) {
			HeldLocks::release( $lock );
			return null;
		}

		return $lock;
	}

	/**
	 * Whether the contract has a record of an operation that is not complete.
	 *
	 * @param int $contract_id Contract id.
	 * @throws RuntimeException If the read fails.
	 */
	public static function has_pending( int $contract_id ): bool {
		return [] !== Contracts::get_meta( $contract_id, self::META_KEY );
	}

	/**
	 * Store the record of an operation about to start. Its retry is scheduled first, for a process
	 * that dies at any later point; a retry that cannot be scheduled is logged and does not stop
	 * the operation.
	 *
	 * @param PendingOperation $operation The operation.
	 * @param ContractLock     $lock      The held lock on the contract.
	 * @throws RuntimeException If the record cannot be stored, the contract already has one, or the lock was lost.
	 */
	public static function add( PendingOperation $operation, ContractLock $lock ): void {
		$contract_id = $lock->get_contract_id();
		self::schedule_retry( $contract_id, self::RETRY_AFTER_LOCK_EXPIRY_SECONDS );

		$meta_id = Contracts::add_meta( $contract_id, Package::EXTENSION_SLUG, self::META_KEY, $operation->to_payload(), true, $lock );
		if ( null === $meta_id ) {
			throw new RuntimeException( 'Another operation on this subscription is not complete.' );
		}
	}

	/**
	 * Finish the operation left on the contract, if any. Never throws. An operation that never
	 * started, or that the subscription has moved on from, is dropped with nothing applied.
	 *
	 * @param ContractLock $lock The held lock on the contract.
	 * @return bool True when nothing is pending any more; false, logged, when the record is kept.
	 */
	public static function finish( ContractLock $lock ): bool {
		$contract_id = $lock->get_contract_id();
		try {
			$values = Contracts::get_meta( $contract_id, self::META_KEY );
			if ( [] === $values ) {
				return true;
			}

			$operation = PendingOperation::from_payload( $values[0] ?? null );
			if ( null === $operation || Suspension::OPERATION !== $operation->get_operation() ) {
				return self::give_up( null, $lock, 'its record cannot be read' );
			}

			$contract = Contracts::get( $contract_id );
			if ( null === $contract || ! Suspension::is_started( $contract->get_status() ) ) {
				self::log( 'info', sprintf( 'the %s operation on contract %d did not take effect or was followed by another change; its record is dropped.', $operation->get_operation(), $contract_id ), $contract_id );
				return self::remove( $lock );
			}

			if ( $operation->get_attempts() >= self::MAX_ATTEMPTS ) {
				return self::give_up( $operation, $lock, 'its last attempt was cut short' );
			}

			// Counted before the steps run, so an operation that kills the process is given up too.
			$operation = $operation->with_next_attempt();
			Contracts::update_meta( $contract_id, Package::EXTENSION_SLUG, self::META_KEY, $operation->to_payload(), null, $lock );
		} catch ( Throwable $e ) {
			// No retry is scheduled: one that cannot be counted could repeat forever.
			self::log( 'error', sprintf( 'the pending operation on contract %d could not be read or counted: %s', $contract_id, $e->getMessage() ), $contract_id );
			return false;
		}

		return self::run( $operation, $lock );
	}

	/**
	 * Run the steps of a started operation and remove its record. Never throws: a storage failure
	 * or a lost lock schedules a retry, and the last attempt or any other failure gives up.
	 *
	 * @param PendingOperation $operation The operation, with this attempt counted.
	 * @param ContractLock     $lock      The held lock on the contract.
	 * @return bool True when nothing is pending any more; false, logged, when the record is kept.
	 */
	public static function run( PendingOperation $operation, ContractLock $lock ): bool {
		$contract_id = $lock->get_contract_id();
		try {
			( new Suspension() )->finish( $operation, $lock );
		} catch ( ContractLockedException $e ) {
			HeldLocks::log_refused_write( $e );
			self::schedule_retry( $contract_id, ScheduledActions::LOCK_RETRY_DELAY_SECONDS );
			return false;
		} catch ( RuntimeException $e ) {
			if ( $operation->get_attempts() >= self::MAX_ATTEMPTS ) {
				return self::give_up( $operation, $lock, $e->getMessage() );
			}

			self::log( 'error', sprintf( 'attempt %d to complete the %s operation on contract %d failed: %s', $operation->get_attempts(), $operation->get_operation(), $contract_id, $e->getMessage() ), $contract_id );
			self::schedule_retry( $contract_id, ScheduledActions::LOCK_RETRY_DELAY_SECONDS );
			return false;
		} catch ( Throwable $e ) {
			return self::give_up( $operation, $lock, $e->getMessage() );
		}

		return self::remove( $lock );
	}

	/**
	 * Action Scheduler entry point: finish the operation left on the contract. Another operation
	 * holding the lock postpones it.
	 *
	 * @param mixed $contract_id Contract id.
	 */
	public static function handle_scheduled_retry( $contract_id ): void {
		if ( is_numeric( $contract_id ) ) {
			self::retry( (int) $contract_id );
		}
	}

	/**
	 * Finish the operation left on the contract under a lock of its own.
	 *
	 * @param int $contract_id Contract id.
	 */
	private static function retry( int $contract_id ): void {
		if ( ! self::has_pending( $contract_id ) ) {
			return;
		}

		$lock = HeldLocks::acquire( $contract_id, self::OPERATION );
		if ( null === $lock ) {
			if ( null !== HeldLocks::get_conflict( $contract_id ) ) {
				self::schedule_retry( $contract_id, ScheduledActions::LOCK_RETRY_DELAY_SECONDS );
			}
			return;
		}

		try {
			self::finish( $lock );
		} finally {
			HeldLocks::release( $lock );
		}
	}

	/**
	 * Stop trying: ask the merchant in the history to check the subscription, and remove the
	 * record. A warning that cannot be written is logged and does not keep the record.
	 *
	 * @param PendingOperation|null $operation The operation, or null when its record is unreadable.
	 * @param ContractLock          $lock      The held lock on the contract.
	 * @param string                $reason    Why, for the log.
	 * @return bool True when the record is removed.
	 */
	private static function give_up( ?PendingOperation $operation, ContractLock $lock, string $reason ): bool {
		$contract_id = $lock->get_contract_id();
		$fields      = [
			'payload' => [
				'text' => null === $operation
					? __( 'A change to this subscription was interrupted and could not be completed. Check the subscription and its latest renewal order.', 'woocommerce-subscriptions-lite' )
					: Suspension::get_unfinished_message( $operation ),
			],
		];
		if ( null !== $operation && null !== $operation->get_order_id() ) {
			$fields['payload']['order_id'] = $operation->get_order_id();
		}
		if ( null !== $operation ) {
			// One warning per operation, also when its record cannot be removed.
			$fields['creation_key'] = 'action-needed-' . $operation->get_id();
		}

		self::log(
			'error',
			null === $operation
				? sprintf( 'gave up an operation on contract %d: %s.', $contract_id, $reason )
				: sprintf( 'gave up the %s operation started on contract %d at %s GMT: %s', $operation->get_operation(), $contract_id, $operation->get_created_gmt(), $reason ),
			$contract_id
		);
		History::add_system( $contract_id, History::TYPE_ACTION_NEEDED, $fields );

		return self::remove( $lock );
	}

	/**
	 * Remove the contract's record.
	 *
	 * @param ContractLock $lock The held lock on the contract.
	 * @return bool False, logged, when it cannot be removed.
	 */
	private static function remove( ContractLock $lock ): bool {
		$contract_id = $lock->get_contract_id();
		try {
			Contracts::delete_meta( $contract_id, Package::EXTENSION_SLUG, self::META_KEY, null, $lock );
		} catch ( Throwable $e ) {
			self::log( 'error', sprintf( 'the record of the operation on contract %d could not be removed: %s', $contract_id, $e->getMessage() ), $contract_id );
			return false;
		}

		return true;
	}

	/**
	 * Schedule a retry unless one is pending to run by then. A failure to schedule it is logged.
	 *
	 * @param int $contract_id   Contract id.
	 * @param int $delay_seconds Seconds from now.
	 */
	private static function schedule_retry( int $contract_id, int $delay_seconds ): void {
		try {
			$scheduled = ScheduledActions::schedule_once( 'woocommerce_subscriptions_lite_finish_operation', [ 'contract_id' => $contract_id ], $delay_seconds );
		} catch ( Throwable $e ) {
			$scheduled = false;
		}

		if ( ! $scheduled ) {
			self::log( 'error', sprintf( 'the retry of the operation on contract %d could not be scheduled.', $contract_id ), $contract_id );
		}
	}

	/**
	 * Log under the Lite source.
	 *
	 * @param string $level       Log level.
	 * @param string $message     Message.
	 * @param int    $contract_id Contract id.
	 */
	private static function log( string $level, string $message, int $contract_id ): void {
		wc_get_logger()->log(
			$level,
			'PendingOperations: ' . $message,
			[
				'source'      => Package::EXTENSION_SLUG,
				'contract_id' => $contract_id,
			]
		);
	}
}
