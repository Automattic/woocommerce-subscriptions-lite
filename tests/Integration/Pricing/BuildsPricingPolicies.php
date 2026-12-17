<?php
/**
 * Test helper: `pricing_policy` discount entries.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the discount entry of a `pricing_policy` payload.
 */
trait BuildsPricingPolicies {

	/**
	 * A discount.
	 *
	 * @param mixed                $type  Discount type.
	 * @param mixed                $value Discount value.
	 * @param array<string, mixed> $extra Keys to add.
	 * @return array<string, mixed>
	 */
	private static function discount( $type, $value, array $extra = [] ): array {
		return array_merge(
			[
				'type'  => $type,
				'value' => $value,
			],
			$extra
		);
	}
}
