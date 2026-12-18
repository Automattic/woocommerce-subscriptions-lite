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
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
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
