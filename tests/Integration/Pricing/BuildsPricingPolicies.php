<?php
/**
 * Test helper: `pricing_policy` discount and fee entries.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the discount and fee entries of a `pricing_policy` payload.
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

	/**
	 * A fee with every key, as the editor writes it.
	 *
	 * @param array<string, mixed> $overrides Keys to replace or add.
	 * @return array<string, mixed>
	 */
	private static function fee( array $overrides = [] ): array {
		return array_merge(
			[
				'kind'      => 'setup',
				'amount'    => 5,
				'taxable'   => true,
				'tax_class' => '',
			],
			$overrides
		);
	}

	/**
	 * A fee without one of its keys.
	 *
	 * @param string $key Key to drop.
	 * @return array<string, mixed>
	 */
	private static function fee_without( string $key ): array {
		$fee = self::fee();
		unset( $fee[ $key ] );

		return $fee;
	}
}
