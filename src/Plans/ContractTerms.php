<?php
/**
 * ContractTerms - the plan terms a contract keeps, in the engine snapshot it links to.
 *
 * Contract creation stores the terms the customer bought, and every later read uses them, so an
 * edited or deleted plan never changes an existing subscription.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Plans
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Plans;

use RuntimeException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;

defined( 'ABSPATH' ) || exit;

/**
 * Store and read a contract's terms.
 */
final class ContractTerms {

	/**
	 * Store `$snapshot` as the locked contract's terms. Earlier terms stay stored, unlinked.
	 *
	 * @param ContractLock $lock     The caller's lock on the contract.
	 * @param PlanSnapshot $snapshot Terms.
	 * @return ContractView|null The contract with its new terms; null when it is gone.
	 * @throws ContractLockedException If the lock was lost.
	 * @throws RuntimeException If the terms could not be stored.
	 */
	public static function store( ContractLock $lock, PlanSnapshot $snapshot ): ?ContractView {
		$contract_id = $lock->get_contract_id();
		$saved       = $snapshot->to_array();
		$stored      = Contracts::add_snapshot(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'type'           => SnapshotType::PLAN,
				'parent_id'      => $snapshot->get_selling_plan_id(),
				'schema_version' => $saved['schema_version'],
				'payload'        => $saved['payload'],
			],
			$lock
		);

		return Contracts::update(
			$contract_id,
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'plan_snapshot_id' => $stored->get_id(),
			],
			$lock
		);
	}

	/**
	 * The terms of a contract, from the view alone; null when it has none or Lite does not own it
	 * (another extension's terms have another schema).
	 *
	 * @param ContractView $contract Contract.
	 */
	public static function get_snapshot_for( ContractView $contract ): ?PlanSnapshot {
		$view = Package::EXTENSION_SLUG === $contract->get_extension_slug() ? $contract->get_plan_snapshot() : null;

		return null === $view ? null : PlanSnapshot::from_view( $view );
	}

	/**
	 * The billing terms of a contract as saved, without its billing day: enough to show the cadence.
	 * Null when it has no terms, or terms that cannot be billed.
	 *
	 * @param ContractView $contract Contract.
	 */
	public static function get_saved_billing_terms_for( ContractView $contract ): ?BillingTerms {
		$snapshot = self::get_snapshot_for( $contract );

		return null === $snapshot ? null : $snapshot->get_billing_terms();
	}

	/**
	 * The pricing terms of a contract; null when it has no terms.
	 *
	 * @param ContractView $contract Contract.
	 */
	public static function get_pricing_terms_for( ContractView $contract ): ?PricingTerms {
		$snapshot = self::get_snapshot_for( $contract );

		return null === $snapshot ? null : $snapshot->get_pricing_terms();
	}

	/**
	 * The billing terms of a contract, on its stored billing day when it has one; null when it has
	 * no terms, or terms that cannot be billed.
	 *
	 * @param ContractView $contract Contract.
	 */
	public static function get_billing_terms_for( ContractView $contract ): ?BillingTerms {
		$terms = self::get_saved_billing_terms_for( $contract );
		if ( null === $terms ) {
			return null;
		}

		$billing_day = BillingDay::read( $contract->get_id() );

		return null === $billing_day ? $terms : $terms->with_billing_day( $billing_day );
	}
}
