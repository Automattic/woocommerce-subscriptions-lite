<?php
/**
 * OrderPayability - refuses payment of a Lite renewal order that no longer bills its subscription.
 *
 * WooCommerce lets a customer pay any unpaid order of theirs. A renewal order can be paid while
 * its billing cycle is not cancelled and its subscription is not suspended or ended. The checks
 * only answer: they change neither the order nor the subscription.
 *
 * `woocommerce_order_needs_payment` is not used, because WooCommerce completes an order that
 * needs no payment without charging it.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Renewal order payment checks.
 */
final class OrderPayability {

	/**
	 * Priority of the capability filter, after the one where WooCommerce grants `pay_for_order` (10).
	 */
	private const CAPABILITY_PRIORITY = 20;

	/**
	 * Subscription statuses in which no renewal order can be paid.
	 */
	private const UNPAYABLE_CONTRACT_STATUSES = [ ContractStatus::SUSPENDED, ContractStatus::CANCELLED, ContractStatus::EXPIRED ];

	/**
	 * Bind the payment checks.
	 */
	public static function register(): void {
		// The order payment page, when it is shown and when its form is posted.
		add_filter( 'user_has_cap', [ self::class, 'filter_pay_for_order_capability' ], self::CAPABILITY_PRIORITY, 3 );
		// The Store API, which does not ask for that capability.
		add_action( 'woocommerce_checkout_validate_order_before_payment', [ self::class, 'validate_order_before_payment' ], 10, 2 );
	}

	/**
	 * Filter callback: take `pay_for_order` away for a renewal order that cannot be paid.
	 *
	 * @param mixed $allcaps The user's capabilities.
	 * @param mixed $caps    Primitive capabilities asked for.
	 * @param mixed $args    The capability asked for, the user id and the order id.
	 * @return mixed
	 */
	public static function filter_pay_for_order_capability( $allcaps, $caps, $args ) {
		if ( ! is_array( $allcaps ) || ! is_array( $caps ) || 'pay_for_order' !== ( $caps[0] ?? null ) || empty( $allcaps['pay_for_order'] ) ) {
			return $allcaps;
		}

		$order_id = is_array( $args ) ? ( $args[2] ?? null ) : null;
		$order    = is_numeric( $order_id ) ? wc_get_order( (int) $order_id ) : false;
		if ( $order instanceof WC_Order && ! self::is_payable( $order ) ) {
			$allcaps['pay_for_order'] = false;
		}

		return $allcaps;
	}

	/**
	 * Action callback: add an error for a renewal order that cannot be paid, which stops the
	 * Store API before payment.
	 *
	 * @param mixed $order  The order about to be paid.
	 * @param mixed $errors Validation errors (a {@see WP_Error}) to add to.
	 */
	public static function validate_order_before_payment( $order, $errors ): void {
		if ( $order instanceof WC_Order && $errors instanceof WP_Error && ! self::is_payable( $order ) ) {
			$errors->add(
				'woocommerce_subscriptions_lite_order_not_payable',
				__( 'This order cannot be paid for. Please contact us if you need assistance.', 'woocommerce-subscriptions-lite' )
			);
		}
	}

	/**
	 * Whether the order still bills a Lite subscription. An order that is not a Lite renewal is
	 * always payable here: WooCommerce decides.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function is_payable( WC_Order $order ): bool {
		if ( RenewalOrderBuilder::CREATED_VIA !== $order->get_created_via() ) {
			return true;
		}

		foreach ( Contracts::find_cycles_by_order( $order->get_id() ) as $cycle ) {
			if ( CycleStatus::CANCELLED === $cycle->get_status() ) {
				continue;
			}

			$contract = Contracts::get( $cycle->get_contract_id() );
			if ( null !== $contract && Package::EXTENSION_SLUG === $contract->get_extension_slug() && ! in_array( $contract->get_status(), self::UNPAYABLE_CONTRACT_STATUSES, true ) ) {
				return true;
			}
		}

		return false;
	}
}
