<?php
/**
 * Integration tests for the agreement record's schema: what it accepts, what it refuses, and
 * that a stored record reads back as written.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\TermsAgreement;

use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementRecord;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use InvalidArgumentException;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementRecord
 */
final class AgreementRecordTest extends LiteIntegrationTestCase {

	/**
	 * A canonical payload, with `$changes` written over it (a null value removes the key).
	 *
	 * @param array<string, mixed> $changes Changes, by dot path.
	 * @return array<string, mixed>
	 */
	public static function payload( array $changes = [] ): array {
		$payload = [
			'schema_version' => AgreementRecord::SCHEMA_VERSION,
			'agreed_at_gmt'  => '2026-01-15 10:30:00',
			'page'           => AgreementRecord::PAGE_CHECKOUT,
			'order_id'       => null,
			'texts'          => [
				'disclosure'         => 'Your cart renews. You can cancel any time from <a href="https://example.com/my-account/subscriptions/">your account</a>.',
				'agreement_sentence' => 'By selecting Pay now, you expressly agree to these charges.',
			],
			'summary'        => [
				'recurring_total'   => '18.00',
				'currency'          => 'USD',
				'period'            => 'month',
				'interval'          => 1,
				'first_renewal_gmt' => '2026-02-15 10:30:00',
				'max_cycles'        => null,
				'final_payment_gmt' => null,
				'shown'             => [
					'recurring_total'    => '$18.00 / month',
					'first_renewal_date' => 'February 15, 2026',
					'length'             => '',
				],
			],
			'agreed_by'      => [
				'means'           => AgreementRecord::MEANS_ORDER_BUTTON,
				'label'           => 'Pay now',
				'label_from_page' => true,
			],
			'tick_box'       => [
				'enabled' => false,
				'shown'   => false,
			],
		];

		foreach ( $changes as $path => $value ) {
			$keys = explode( '.', $path );
			$last = array_pop( $keys );
			$node = &$payload;
			foreach ( $keys as $key ) {
				$node = &$node[ $key ];
			}
			if ( '__unset' === $value ) {
				unset( $node[ $last ] );
			} else {
				$node[ $last ] = $value;
			}
			unset( $node );
		}

		return $payload;
	}

	public function test_a_canonical_payload_is_accepted_and_reads_back_as_written(): void {
		$record = AgreementRecord::create( self::payload() );

		$this->assertSame( self::payload(), $record->to_payload() );
		$this->assertSame( '2026-01-15 10:30:00', $record->get_agreed_at_gmt() );
		$this->assertSame( '2026-01-15 10:30:00', $record->get_agreed_at()->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( 'UTC', $record->get_agreed_at()->getTimezone()->getName() );
		$this->assertSame( AgreementRecord::PAGE_CHECKOUT, $record->get_page() );
		$this->assertNull( $record->get_order_id() );
		$this->assertSame( 'Pay now', $record->get_agreed_by()['label'] );
		$this->assertFalse( $record->get_tick_box()['enabled'] );
		$this->assertSame( '18.00', $record->get_summary()['recurring_total'] );
		$this->assertEquals( $record, AgreementRecord::from_payload( self::payload() ) );
	}

	public function test_a_fixed_length_record_holds_its_end(): void {
		$payload = self::payload(
			[
				'summary.max_cycles'        => 12,
				'summary.final_payment_gmt' => '2027-01-15 10:30:00',
				'summary.shown.length'      => '12 payments, last one on January 15, 2027',
			]
		);

		$this->assertSame( [], AgreementRecord::get_problems( $payload ) );
	}

	public function test_the_keys_are_stored_in_the_schemas_order(): void {
		$shuffled = array_reverse( self::payload(), true );

		$this->assertSame( array_keys( self::payload() ), array_keys( AgreementRecord::create( $shuffled )->to_payload() ) );
	}

	public function test_with_order_id_ties_the_record_to_its_order_and_changes_nothing_else(): void {
		$record = AgreementRecord::create( self::payload() )->with_order_id( 42 );

		$this->assertSame( 42, $record->get_order_id() );
		$this->assertSame( self::payload( [ 'order_id' => 42 ] ), $record->to_payload() );
	}

	/**
	 * Values that are not canonical, by the problem each is refused for.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public function provide_non_canonical_values(): array {
		return [
			'not an array'                          => [ [ '__root' => 'text' ], 'the payload is not an array' ],
			'another schema version'                => [ [ 'schema_version' => 2 ], 'schema_version is not 1' ],
			'a missing key'                         => [ [ 'page' => '__unset' ], 'page is missing' ],
			'an unknown key'                        => [ [ 'coupon' => 'SAVE10' ], 'coupon is not a field of the schema' ],
			'an unknown nested key'                 => [ [ 'texts.tick_box_label' => 'I agree' ], 'texts.tick_box_label is not a field of the schema' ],
			'a date with a time zone'               => [ [ 'agreed_at_gmt' => '2026-01-15T10:30:00+02:00' ], 'agreed_at_gmt is not a GMT moment in Y-m-d H:i:s form' ],
			'an impossible date'                    => [ [ 'agreed_at_gmt' => '2026-02-30 10:30:00' ], 'agreed_at_gmt is not a GMT moment in Y-m-d H:i:s form' ],
			'an unknown page'                       => [ [ 'page' => 'order-pay' ], 'page is not one of checkout' ],
			'an order id of zero'                   => [ [ 'order_id' => 0 ], 'order_id is not a positive integer' ],
			'an order id as a string'               => [ [ 'order_id' => '42' ], 'order_id is not a positive integer' ],
			'a text that is not a string'           => [ [ 'texts.disclosure' => null ], 'texts.disclosure is not a string' ],
			'a total as a number'                   => [ [ 'summary.recurring_total' => 18.0 ], 'summary.recurring_total is not a decimal string' ],
			'a total with a thousands mark'         => [ [ 'summary.recurring_total' => '1,018.00' ], 'summary.recurring_total is not a decimal string' ],
			'a lower-case currency'                 => [ [ 'summary.currency' => 'usd' ], 'summary.currency is not a currency code' ],
			'an unknown period'                     => [ [ 'summary.period' => 'fortnight' ], 'summary.period is not one of day, week, month, year' ],
			'an interval as a string'               => [ [ 'summary.interval' => '1' ], 'summary.interval is not a positive integer' ],
			'an end without its date'               => [ [ 'summary.max_cycles' => 12 ], 'summary.max_cycles and summary.final_payment_gmt are not both set or both null' ],
			'a shown figure that is not text'       => [ [ 'summary.shown.length' => null ], 'shown.length is not a string' ],
			'an unknown means'                      => [ [ 'agreed_by.means' => 'express-button' ], 'agreed_by.means is not one of order-button' ],
			'an empty label'                        => [ [ 'agreed_by.label' => '' ], 'agreed_by.label is not a non-empty string' ],
			'a flag as a string'                    => [ [ 'agreed_by.label_from_page' => 'yes' ], 'agreed_by.label_from_page is not a bool' ],
			'a tick box flag as an int'             => [ [ 'tick_box.enabled' => 0 ], 'tick_box.enabled is not a bool' ],
			'a box shown while the setting was off' => [ [ 'tick_box.shown' => true ], 'tick_box.shown is true while tick_box.enabled is false' ],
		];
	}

	/**
	 * @dataProvider provide_non_canonical_values
	 *
	 * @param array<string, mixed> $changes Changes to the canonical payload.
	 * @param string               $problem The problem reported.
	 */
	public function test_a_non_canonical_value_is_refused_on_write_and_unreadable( array $changes, string $problem ): void {
		$payload = isset( $changes['__root'] ) ? $changes['__root'] : self::payload( $changes );

		$this->assertContains( $problem, AgreementRecord::get_problems( $payload ) );
		$this->assertNull( AgreementRecord::from_payload( $payload ) );

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( $problem );
		AgreementRecord::create( $payload );
	}

	public function test_every_problem_is_reported_at_once(): void {
		$problems = AgreementRecord::get_problems(
			self::payload(
				[
					'page'             => 'my-account',
					'summary.currency' => 'dollars',
					'agreed_by.label'  => '',
				]
			)
		);

		$this->assertCount( 3, $problems );
	}

	public function test_a_record_of_a_newer_version_is_known_as_such(): void {
		$newer = self::payload( [ 'schema_version' => AgreementRecord::SCHEMA_VERSION + 1 ] );

		$this->assertNull( AgreementRecord::from_payload( $newer ) );
		$this->assertTrue( AgreementRecord::is_newer_version( $newer ) );
		$this->assertFalse( AgreementRecord::is_newer_version( self::payload() ) );
		$this->assertFalse( AgreementRecord::is_newer_version( 'text' ) );
	}
}
