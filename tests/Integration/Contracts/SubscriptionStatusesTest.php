<?php
/**
 * Integration tests for the operations each subscription status allows.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Contracts;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses
 */
final class SubscriptionStatusesTest extends LiteIntegrationTestCase {

	/**
	 * @dataProvider provide_statuses
	 *
	 * @param string   $status  Contract status slug.
	 * @param string[] $allowed The checks that pass for it.
	 */
	public function test_each_status_allows_only_its_operations( string $status, array $allowed ): void {
		$this->assertSame(
			$allowed,
			array_keys(
				array_filter(
					[
						'renew'       => SubscriptionStatuses::can_renew( $status ),
						'pay_renewal' => SubscriptionStatuses::can_pay_renewal( $status ),
						'suspend'     => SubscriptionStatuses::can_suspend( $status ),
						'cancel'      => SubscriptionStatuses::can_cancel( $status ),
					]
				)
			)
		);
	}

	/**
	 * @return array<string, array{string, string[]}>
	 */
	public static function provide_statuses(): array {
		return [
			'active'               => [ ContractStatus::ACTIVE, [ 'renew', 'pay_renewal', 'suspend', 'cancel' ] ],
			'past due'             => [ ContractStatus::PAST_DUE, [ 'renew', 'pay_renewal', 'cancel' ] ],
			'pending cancellation' => [ ContractStatus::PENDING_CANCELLATION, [ 'pay_renewal', 'cancel' ] ],
			'suspended'            => [ ContractStatus::SUSPENDED, [ 'cancel' ] ],
			'a stuck draft'        => [ ContractStatus::DRAFT, [ 'cancel' ] ],
			'cancelled'            => [ ContractStatus::CANCELLED, [] ],
			'expired'              => [ ContractStatus::EXPIRED, [] ],
			'unknown'              => [ 'some-future-status', [] ],
		];
	}
}
