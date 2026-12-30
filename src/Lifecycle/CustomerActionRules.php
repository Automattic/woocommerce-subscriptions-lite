<?php
/**
 * CustomerActionRules - which lifecycle actions a customer may take in each status.
 *
 * The one rule set behind the portal's action buttons and the registered customer actions.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Customer action availability by status.
 */
final class CustomerActionRules {

	/**
	 * Statuses a customer may cancel from. Re-cancelling a winding-down contract is left to
	 * the merchant.
	 *
	 * @var array<int, string>
	 */
	private const CANCELLABLE_STATUSES = [ ContractStatus::ACTIVE, ContractStatus::SUSPENDED, ContractStatus::PAST_DUE ];

	/**
	 * Whether the customer may cancel the contract.
	 *
	 * @param string $status Contract status.
	 */
	public static function can_cancel( string $status ): bool {
		return in_array( $status, self::CANCELLABLE_STATUSES, true );
	}
}
