<?php
/**
 * Integration tests for Cycles.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles
 */
final class CyclesTest extends LiteIntegrationTestCase {

	/**
	 * A contract whose newest cycle is a renewal in `$cycle_status`.
	 *
	 * @param string $cycle_status Cycle status.
	 * @param string $order_status Renewal order status.
	 */
	private function contract_with_renewal( string $cycle_status, string $order_status = 'pending' ): int {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => $order_status,
				'cycle_status' => $cycle_status,
			]
		);

		return $contract_id;
	}

	public function test_a_failed_cycle_needs_payment(): void {
		$contract_id = $this->contract_with_renewal( CycleStatus::FAILED, 'failed' );

		$this->assertTrue( Cycles::needs_payment( Cycles::get_latest( $contract_id ) ) );
	}

	public function test_a_pending_cycle_with_an_order_needs_payment(): void {
		$this->assertTrue( Cycles::needs_payment( Cycles::get_latest( $this->contract_with_renewal( CycleStatus::PENDING ) ) ) );
	}

	public function test_a_processing_cycle_with_an_order_needs_payment(): void {
		$this->assertTrue( Cycles::needs_payment( Cycles::get_latest( $this->contract_with_renewal( CycleStatus::PROCESSING, 'on-hold' ) ) ) );
	}

	public function test_a_pending_cycle_without_an_order_needs_no_payment(): void {
		$contract_id = $this->create_contract( $this->create_customer(), [ 'payment_method' => 'cod' ] );
		$this->add_cycle_with_lock(
			$contract_id,
			[
				'status'         => CycleStatus::PENDING,
				'count'          => 2,
				'starts_at_gmt'  => '2026-02-15 00:00:00',
				'ends_at_gmt'    => '2026-03-15 00:00:00',
				'expected_total' => '19.99',
				'currency'       => 'USD',
			]
		);

		$this->assertFalse( Cycles::needs_payment( Cycles::get_latest( $contract_id ) ) );
	}

	public function test_a_billed_cycle_needs_no_payment(): void {
		$this->assertFalse( Cycles::needs_payment( Cycles::get_latest( $this->contract_with_renewal( CycleStatus::BILLED, 'completed' ) ) ) );
	}

	/**
	 * @dataProvider provide_payable_orders
	 *
	 * @param string $cycle_status Cycle status.
	 * @param string $order_status Renewal order status.
	 * @param bool   $payable      Whether the order can still be paid.
	 */
	public function test_the_payable_order_of_a_cycle( string $cycle_status, string $order_status, bool $payable ): void {
		$latest = Cycles::get_latest( $this->contract_with_renewal( $cycle_status, $order_status ) );
		$order  = Cycles::get_payable_order( $latest );

		$this->assertSame( $payable ? $latest->get_order_id() : null, null === $order ? null : $order->get_id() );
	}

	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public function provide_payable_orders(): array {
		return [
			'pending order'                  => [ CycleStatus::PENDING, 'pending', true ],
			'failed order'                   => [ CycleStatus::FAILED, 'failed', true ],
			'on-hold order'                  => [ CycleStatus::PROCESSING, 'on-hold', false ],
			'pending order in flight'        => [ CycleStatus::PROCESSING, 'pending', false ],
			'interrupted cancellation'       => [ CycleStatus::CANCELLED, 'pending', true ],
			'paid order'                     => [ CycleStatus::BILLED, 'completed', false ],
			'billed cycle, order set failed' => [ CycleStatus::BILLED, 'failed', false ],
		];
	}

	public function test_the_latest_cycle_is_the_newest(): void {
		$latest = Cycles::get_latest( $this->contract_with_renewal( CycleStatus::PENDING ) );

		$this->assertInstanceOf( CycleView::class, $latest );
		$this->assertSame( 2, $latest->get_count() );
	}

	public function test_a_contract_without_cycles_has_no_latest_cycle_and_needs_no_payment(): void {
		$latest = Cycles::get_latest( $this->seed_contract() );

		$this->assertNull( $latest );
		$this->assertFalse( Cycles::needs_payment( $latest ) );
	}
}
