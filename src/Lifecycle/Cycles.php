<?php
/**
 * Cycles - reads and checks on a contract's billing cycles, shared by the lifecycle operations,
 * the admin and the customer portal.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Billing cycle helpers.
 */
final class Cycles {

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
	 * processing. On the newest cycle, this tells a hold for a renewal payment from a customer
	 * hold: both leave the contract on hold with no due moment.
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

		return null !== $cycle->get_order_id() && in_array( $cycle->get_status(), [ CycleStatus::PENDING, CycleStatus::PROCESSING ], true );
	}
}
