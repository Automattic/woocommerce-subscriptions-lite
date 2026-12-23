<?php
/**
 * Cycles - reads and checks on a contract's billing cycles, shared by the lifecycle operations,
 * the admin and the customer portal.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Billing cycle helpers.
 */
final class Cycles {

	/**
	 * Statuses of a cycle whose payment has neither succeeded nor failed yet.
	 */
	public const OPEN_STATUSES = [ CycleStatus::PENDING, CycleStatus::PROCESSING ];

	/**
	 * Statuses of a renewal order the customer can still pay. An on-hold order is not one: its
	 * payment awaits confirmation.
	 */
	private const PAYABLE_ORDER_STATUSES = [ OrderStatus::PENDING, OrderStatus::FAILED ];

	/**
	 * The contract's newest billing cycle, or null when it has none.
	 *
	 * @param int $contract_id Contract id.
	 */
	public static function get_latest( int $contract_id ): ?CycleView {
		return Contracts::get_cycles( $contract_id, 1 )[0] ?? null;
	}

	/**
	 * Whether settlement billed the latest renewal but still needs to update
	 * the subscription's schedule. Checkout also creates a billed cycle.
	 *
	 * @param ContractView   $contract     The subscription.
	 * @param CycleView|null $latest_cycle Its newest cycle, if any.
	 */
	public static function needs_payment_recovery( ContractView $contract, ?CycleView $latest_cycle ): bool {
		if ( null === $latest_cycle || CycleStatus::BILLED !== $latest_cycle->get_status()
			|| null === $latest_cycle->get_order_id() || $contract->get_origin_order_id() === $latest_cycle->get_order_id() ) {
			return false;
		}

		$status = $contract->get_status();
		if ( ContractStatus::ACTIVE !== $status ) {
			return ContractStatus::PAST_DUE === $status;
		}

		$next_payment = $contract->get_next_payment_gmt();
		// A subscription without billable terms intentionally has no next payment.
		return null === $next_payment
			? null !== ContractTerms::get_saved_billing_terms_for( $contract )
			: $next_payment < $latest_cycle->get_ends_at_gmt();
	}

	/**
	 * Whether the cycle's payment is outstanding: it failed, or it has an order and is pending or
	 * processing. An outstanding charge in progress must not be retried.
	 *
	 * @param CycleView|null $cycle The cycle; null needs no payment.
	 */
	public static function needs_payment( ?CycleView $cycle ): bool {
		if ( null === $cycle ) {
			return false;
		}

		if ( CycleStatus::FAILED === $cycle->get_status() ) {
			return true;
		}

		return null !== $cycle->get_order_id() && in_array( $cycle->get_status(), self::OPEN_STATUSES, true );
	}

	/**
	 * The order of an unbilled cycle when the customer can still pay it, else null.
	 *
	 * @param CycleView $cycle The cycle.
	 */
	public static function get_payable_order( CycleView $cycle ): ?WC_Order {
		// A cancelled cycle may still need its order cancelled after an interruption.
		if ( null === $cycle->get_order_id() || in_array( $cycle->get_status(), [ CycleStatus::BILLED, CycleStatus::PROCESSING ], true ) ) {
			return null;
		}

		$order = wc_get_order( (int) $cycle->get_order_id() );

		return $order instanceof WC_Order && $order->has_status( self::PAYABLE_ORDER_STATUSES ) ? $order : null;
	}
}
