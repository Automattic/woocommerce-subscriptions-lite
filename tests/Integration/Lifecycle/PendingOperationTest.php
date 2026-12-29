<?php
/**
 * Integration tests for the record of a pending operation.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperation;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use InvalidArgumentException;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperation
 */
final class PendingOperationTest extends LiteIntegrationTestCase {

	private const ACTOR = [
		'role'    => History::ROLE_MERCHANT,
		'user_id' => 7,
	];

	public function test_a_record_reads_back_from_contract_meta_as_it_was_stored(): void {
		$contract_id = $this->seed_contract();
		$operation   = PendingOperation::create( Suspension::OPERATION, self::ACTOR, 12, 34, '2026-03-01 10:00:00' );
		Contracts::add_meta( $contract_id, Package::EXTENSION_SLUG, 'pending_test', $operation->to_payload() );

		$read = PendingOperation::from_payload( Contracts::get_meta( $contract_id, 'pending_test', true ) );

		$this->assertNotNull( $read );
		$this->assertSame( $operation->to_payload(), $read->to_payload() );
		$this->assertTrue( wp_is_uuid( $read->get_id(), 4 ) );
		$this->assertSame( Suspension::OPERATION, $read->get_operation() );
		$this->assertSame( self::ACTOR, $read->get_actor() );
		$this->assertSame( 1, $read->get_attempts() );
		$this->assertSame( 12, $read->get_cycle_id() );
		$this->assertSame( 34, $read->get_order_id() );
		$this->assertSame( '2026-03-01 10:00:00', $read->get_next_payment_gmt() );
		$this->assertEqualsWithDelta( time(), strtotime( $read->get_created_gmt() . ' UTC' ), 60 );
	}

	public function test_an_operation_without_an_unpaid_renewal_or_a_next_payment_is_stored(): void {
		$actor = [
			'role'    => History::ROLE_SYSTEM,
			'user_id' => null,
		];

		$read = PendingOperation::from_payload( PendingOperation::create( Suspension::OPERATION, $actor, null, null, null )->to_payload() );

		$this->assertNotNull( $read );
		$this->assertNull( $read->get_cycle_id() );
		$this->assertNull( $read->get_order_id() );
		$this->assertNull( $read->get_next_payment_gmt() );
	}

	public function test_counting_an_attempt_changes_nothing_else(): void {
		$operation = PendingOperation::create( Suspension::OPERATION, self::ACTOR, 12, 34, null );

		$next = $operation->with_next_attempt();

		$this->assertSame( 1, $operation->get_attempts() );
		$this->assertSame( array_merge( $operation->to_payload(), [ 'attempts' => 2 ] ), $next->to_payload() );
		$this->assertSame( 2, $next->get_attempts() );
	}

	/**
	 * Stored values that are not a record of this version.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function unreadable_changes(): array {
		return [
			'another version'         => [ [ 'schema_version' => 2 ] ],
			'version as a string'     => [ [ 'schema_version' => '1' ] ],
			'an unknown field'        => [ [ 'extra' => true ] ],
			'an id that is no uuid'   => [ [ 'id' => 'abc' ] ],
			'an empty operation'      => [ [ 'operation' => '' ] ],
			'attempts as a string'    => [ [ 'attempts' => '1' ] ],
			'no attempts'             => [ [ 'attempts' => 0 ] ],
			'a cycle id as a string'  => [ [ 'cycle_id' => '12' ] ],
			'an order id of 0'        => [ [ 'order_id' => 0 ] ],
			'an impossible date'      => [ [ 'next_payment_gmt' => '2026-02-31 00:00:00' ] ],
			'a date without a time'   => [ [ 'created_gmt' => '2026-02-01' ] ],
			'an unknown role'         => [
				[
					'actor' => [
						'role'    => 'robot',
						'user_id' => null,
					],
				],
			],
			'a user id as a string'   => [
				[
					'actor' => [
						'role'    => 'merchant',
						'user_id' => '7',
					],
				],
			],
			'an actor without a user' => [ [ 'actor' => [ 'role' => 'merchant' ] ] ],
		];
	}

	/**
	 * @dataProvider unreadable_changes
	 *
	 * @param array<string, mixed> $change Fields changed in a valid record.
	 */
	public function test_any_other_shape_is_unreadable( array $change ): void {
		$payload = PendingOperation::create( Suspension::OPERATION, self::ACTOR, 12, 34, null )->to_payload();

		$this->assertNull( PendingOperation::from_payload( array_merge( $payload, $change ) ) );
	}

	public function test_a_missing_field_or_another_type_is_unreadable(): void {
		$payload = PendingOperation::create( Suspension::OPERATION, self::ACTOR, 12, 34, null )->to_payload();
		unset( $payload['order_id'] );

		$this->assertNull( PendingOperation::from_payload( $payload ) );
		$this->assertNull( PendingOperation::from_payload( 'suspend' ) );
		$this->assertNull( PendingOperation::from_payload( null ) );
	}

	public function test_a_value_that_cannot_be_stored_is_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		PendingOperation::create( Suspension::OPERATION, self::ACTOR, 12, 34, 'tomorrow' );
	}
}
