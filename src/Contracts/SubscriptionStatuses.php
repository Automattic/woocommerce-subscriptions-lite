<?php
/**
 * Subscription statuses shown by Lite.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Contracts
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Contracts;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Shared labels for subscription screens and privacy exports.
 */
final class SubscriptionStatuses {

	/**
	 * Visible subscription statuses in admin view order.
	 *
	 * @return array<string, string> Status slug to translated label.
	 */
	public static function get_labels(): array {
		return [
			ContractStatus::ACTIVE               => __( 'Active', 'woocommerce-subscriptions-lite' ),
			ContractStatus::PENDING_CANCELLATION => __( 'Cancels soon', 'woocommerce-subscriptions-lite' ),
			ContractStatus::SUSPENDED            => __( 'Suspended', 'woocommerce-subscriptions-lite' ),
			ContractStatus::PAST_DUE             => __( 'Past due', 'woocommerce-subscriptions-lite' ),
			ContractStatus::CANCELLED            => __( 'Cancelled', 'woocommerce-subscriptions-lite' ),
			ContractStatus::EXPIRED              => __( 'Expired', 'woocommerce-subscriptions-lite' ),
		];
	}

	/**
	 * Label a stored status, including hidden statuses in privacy exports.
	 *
	 * @param string $status Contract status slug.
	 */
	public static function get_label( string $status ): string {
		if ( ContractStatus::DRAFT === $status ) {
			return __( 'Draft', 'woocommerce-subscriptions-lite' );
		}

		return self::get_labels()[ $status ] ?? ucfirst( str_replace( '-', ' ', $status ) );
	}
}
