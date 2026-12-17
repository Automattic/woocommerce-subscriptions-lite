<?php
/**
 * CustomerVisibility - which contracts a customer sees.
 *
 * Apply the same status and ownership rules to list queries and individual reads.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Contracts
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Contracts;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * The customer-visible contract rule.
 */
final class CustomerVisibility {

	/**
	 * Whether the customer may see `$contract`.
	 *
	 * @param ContractView $contract The contract.
	 */
	public static function is_visible( ContractView $contract ): bool {
		return Package::EXTENSION_SLUG === $contract->get_extension_slug()
			&& isset( SubscriptionStatuses::get_labels()[ $contract->get_status() ] );
	}

	/**
	 * Restrict the customer query to Lite's visible subscriptions before pagination.
	 *
	 * @return array{status: array<int, string>, extension_slug: string}
	 */
	public static function get_list_args(): array {
		return [
			'status'         => array_keys( SubscriptionStatuses::get_labels() ),
			'extension_slug' => Package::EXTENSION_SLUG,
		];
	}
}
