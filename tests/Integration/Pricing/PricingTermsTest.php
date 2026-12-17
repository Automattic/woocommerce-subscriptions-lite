<?php
/**
 * Integration tests for Lite's pricing terms: tolerant reads, strict write
 * validation, and the normalized shape.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms
 */
final class PricingTermsTest extends LiteIntegrationTestCase {

	use BuildsPricingPolicies;
	use ListsValidationErrors;

	/**
	 * @dataProvider provide_stored_discounts
	 *
	 * @param string    $type  Discount type.
	 * @param int|float $value Stored value.
	 */
	public function test_a_valid_discount_reads_back( string $type, $value ): void {
		$terms = PricingTerms::from_array( [ 'discount' => self::discount( $type, $value ) ] );

		$this->assertSame(
			[
				'type'  => $type,
				'value' => (float) $value,
			],
			$terms->get_discount()
		);
	}

	/**
	 * @return array<string, array{0: string, 1: int|float}>
	 */
	public function provide_stored_discounts(): array {
		return [
			'percentage'          => [ 'percentage', 10 ],
			'percentage at 100'   => [ 'percentage', 100 ],
			'fixed amount'        => [ 'fixed_amount', 2.5 ],
			'whole-number amount' => [ 'fixed_amount', 8 ],
			'zero fixed amount'   => [ 'fixed_amount', 0 ],
			'fractional discount' => [ 'percentage', 12.5 ],
		];
	}

	/**
	 * @dataProvider provide_unreadable_discounts
	 *
	 * @param array<string, mixed> $data Stored payload.
	 */
	public function test_an_unreadable_or_absent_discount_reads_as_none( array $data ): void {
		$this->assertNull( PricingTerms::from_array( $data )->get_discount() );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function provide_unreadable_discounts(): array {
		return [
			'absent'              => [ [] ],
			'null'                => [ [ 'discount' => null ] ],
			'not an object'       => [ [ 'discount' => 'percentage' ] ],
			'unknown type'        => [ [ 'discount' => self::discount( 'bogo', 0 ) ] ],
			'set price'           => [ [ 'discount' => self::discount( 'price', 8 ) ] ],
			'missing type'        => [ [ 'discount' => [ 'value' => 10 ] ] ],
			'missing value'       => [ [ 'discount' => [ 'type' => 'percentage' ] ] ],
			'non-numeric value'   => [ [ 'discount' => self::discount( 'percentage', 'ten' ) ] ],
			'numeric string'      => [ [ 'discount' => self::discount( 'percentage', '10' ) ] ],
			'boolean value'       => [ [ 'discount' => self::discount( 'percentage', true ) ] ],
			'infinite value'      => [ [ 'discount' => self::discount( 'fixed_amount', INF ) ] ],
			'not a number value'  => [ [ 'discount' => self::discount( 'fixed_amount', NAN ) ] ],
			'negative value'      => [ [ 'discount' => self::discount( 'fixed_amount', -1 ) ] ],
			'percentage over 100' => [ [ 'discount' => self::discount( 'percentage', 150 ) ] ],
		];
	}

	public function test_a_stored_key_the_shape_does_not_define_is_ignored_on_read(): void {
		$terms = PricingTerms::from_array(
			[
				'discount'      => self::discount( 'percentage', 10 ),
				'one_time_fees' => [ [ 'amount' => 5 ] ],
			]
		);

		$this->assertSame(
			[
				'type'  => 'percentage',
				'value' => 10.0,
			],
			$terms->get_discount()
		);
	}

	public function test_from_plan_without_payload_is_empty(): void {
		$terms = PricingTerms::from_plan( $this->make_plan() );

		$this->assertNull( $terms->get_discount() );
	}

	public function test_from_plan_reads_no_plan_as_empty_terms(): void {
		$terms = PricingTerms::from_plan( null );

		$this->assertNull( $terms->get_discount() );
	}

	/**
	 * @dataProvider provide_valid_payloads
	 *
	 * @param mixed $payload Valid payload.
	 */
	public function test_validate_accepts_valid_payloads( $payload ): void {
		$this->assertFalse( PricingTerms::validate( $payload )->has_errors() );
	}

	/**
	 * Payloads in the editor's shape.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function provide_valid_payloads(): array {
		return [
			'null'              => [ null ],
			'empty object'      => [ [] ],
			'null discount'     => [ [ 'discount' => null ] ],
			'integer value'     => [ [ 'discount' => self::discount( 'percentage', 10 ) ] ],
			'float value'       => [ [ 'discount' => self::discount( 'fixed_amount', 2.5 ) ] ],
			'percentage at 100' => [ [ 'discount' => self::discount( 'percentage', 100 ) ] ],
		];
	}

	/**
	 * @dataProvider provide_invalid_payloads
	 *
	 * @param mixed                                                      $payload  Invalid payload.
	 * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $expected Every error as code, field and params.
	 */
	public function test_validate_rejects_invalid_payloads( $payload, array $expected ): void {
		$this->assertSame( $expected, $this->get_validation_errors( PricingTerms::validate( $payload ) ) );
	}

	/**
	 * One row per wrong form, each refused under its own field path and code.
	 *
	 * @return array<string, array{0: mixed, 1: list<array{0: string, 1: string, 2: array<string, mixed>}>}>
	 */
	public function provide_invalid_payloads(): array {
		$allowed = [ 'allowed' => PricingTerms::TYPES ];
		$object  = [ 'type' => 'object' ];
		$number  = [ 'type' => 'number' ];
		$unknown = 'additional_properties_forbidden';

		return [
			'non-object'                => [ 'discount', [ [ 'invalid_type', 'pricing_policy', $object ] ] ],
			'list payload'              => [ [ self::discount( 'percentage', 10 ) ], [ [ 'invalid_type', 'pricing_policy', $object ] ] ],
			'top-level policies'        => [ [ 'policies' => [ self::discount( 'percentage', 10 ) ] ], [ [ $unknown, 'pricing_policy.policies', [] ] ] ],
			'top-level starting cycle'  => [ [ 'starting_cycle' => 2 ], [ [ $unknown, 'pricing_policy.starting_cycle', [] ] ] ],
			'top-level duration cycles' => [ [ 'duration_cycles' => 2 ], [ [ $unknown, 'pricing_policy.duration_cycles', [] ] ] ],
			'top-level unknown key'     => [ [ 'currency_overrides' => [ 'EUR' => 5 ] ], [ [ $unknown, 'pricing_policy.currency_overrides', [] ] ] ],
			'non-object discount'       => [ [ 'discount' => 'percentage' ], [ [ 'invalid_type', 'pricing_policy.discount', $object ] ] ],
			'list discount'             => [ [ 'discount' => [ self::discount( 'percentage', 10 ) ] ], [ [ 'invalid_type', 'pricing_policy.discount', $object ] ] ],
			'string value'              => [ [ 'discount' => self::discount( 'percentage', '10' ) ], [ [ 'invalid_type', 'pricing_policy.discount.value', $number ] ] ],
			'bool value'                => [ [ 'discount' => self::discount( 'percentage', true ) ], [ [ 'invalid_type', 'pricing_policy.discount.value', $number ] ] ],
			'null value'                => [ [ 'discount' => self::discount( 'percentage', null ) ], [ [ 'invalid_type', 'pricing_policy.discount.value', $number ] ] ],
			'missing type'              => [ [ 'discount' => [ 'value' => 10 ] ], [ [ 'required', 'pricing_policy.discount.type', [] ] ] ],
			'missing value'             => [ [ 'discount' => [ 'type' => 'percentage' ] ], [ [ 'required', 'pricing_policy.discount.value', [] ] ] ],
			'empty discount'            => [
				[ 'discount' => [] ],
				[
					[ 'required', 'pricing_policy.discount.type', [] ],
					[ 'required', 'pricing_policy.discount.value', [] ],
				],
			],
			'bogo type'                 => [ [ 'discount' => self::discount( 'bogo', 0 ) ], [ [ 'not_in_enum', 'pricing_policy.discount.type', $allowed ] ] ],
			'set price type'            => [ [ 'discount' => self::discount( 'price', 8 ) ], [ [ 'not_in_enum', 'pricing_policy.discount.type', $allowed ] ] ],
			'non-string type'           => [ [ 'discount' => self::discount( 1, 10 ) ], [ [ 'invalid_type', 'pricing_policy.discount.type', [ 'type' => 'string' ] ] ] ],
			'infinite value'            => [ [ 'discount' => self::discount( 'fixed_amount', INF ) ], [ [ 'invalid_value', 'pricing_policy.discount.value', [] ] ] ],
			'negative value'            => [ [ 'discount' => self::discount( 'fixed_amount', -1 ) ], [ [ 'out_of_bounds', 'pricing_policy.discount.value', [ 'min' => 0 ] ] ] ],
			'percentage over 100'       => [ [ 'discount' => self::discount( 'percentage', 150 ) ], [ [ 'out_of_bounds', 'pricing_policy.discount.value', [ 'max' => 100 ] ] ] ],
			'discount field marker'     => [ [ 'discount' => self::discount( 'percentage', 10, [ 'field' => 'discount' ] ) ], [ [ $unknown, 'pricing_policy.discount.field', [] ] ] ],
			'discount duration cycles'  => [ [ 'discount' => self::discount( 'percentage', 10, [ 'duration_cycles' => 3 ] ) ], [ [ $unknown, 'pricing_policy.discount.duration_cycles', [] ] ] ],
			'discount starting cycle'   => [ [ 'discount' => self::discount( 'percentage', 10, [ 'starting_cycle' => 2 ] ) ], [ [ $unknown, 'pricing_policy.discount.starting_cycle', [] ] ] ],
			'one-time fees'             => [ [ 'one_time_fees' => [] ], [ [ $unknown, 'pricing_policy.one_time_fees', [] ] ] ],
			'every error at once'       => [
				[
					'policies'      => [],
					'one_time_fees' => [],
					'discount'      => self::discount( 1, '150', [ 'field' => 'discount' ] ),
				],
				[
					[ $unknown, 'pricing_policy.policies', [] ],
					[ $unknown, 'pricing_policy.one_time_fees', [] ],
					[ $unknown, 'pricing_policy.discount.field', [] ],
					[ 'invalid_type', 'pricing_policy.discount.type', [ 'type' => 'string' ] ],
					[ 'invalid_type', 'pricing_policy.discount.value', $number ],
				],
			],
		];
	}

	/**
	 * Every message is non-empty and names no field: the field rides in the error data.
	 *
	 * @dataProvider provide_single_error_payloads
	 *
	 * @param mixed $payload Invalid payload with one error.
	 */
	public function test_validate_reports_a_field_free_message( $payload ): void {
		$errors   = PricingTerms::validate( $payload );
		$messages = $errors->get_error_messages();

		$this->assertCount( 1, $messages );
		$this->assertNotSame( '', $messages[0] );
		$this->assertStringNotContainsString( 'pricing_policy', $messages[0] );
		$this->assertStringNotContainsString( $errors->get_error_data()['field'], $messages[0] );
	}

	/**
	 * One row per message family.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function provide_single_error_payloads(): array {
		return [
			'non-object payload'  => [ 'discount' ],
			'non-object discount' => [ [ 'discount' => 'percentage' ] ],
			'unknown type'        => [ [ 'discount' => self::discount( 'mystery', 1 ) ] ],
			'non-string type'     => [ [ 'discount' => self::discount( 1, 1 ) ] ],
			'missing value'       => [ [ 'discount' => [ 'type' => 'percentage' ] ] ],
			'string value'        => [ [ 'discount' => self::discount( 'percentage', '10' ) ] ],
			'infinite value'      => [ [ 'discount' => self::discount( 'fixed_amount', INF ) ] ],
			'negative value'      => [ [ 'discount' => self::discount( 'fixed_amount', -5 ) ] ],
			'percentage over 100' => [ [ 'discount' => self::discount( 'percentage', 150 ) ] ],
			'unknown key'         => [ [ 'policies' => [] ] ],
		];
	}

	/**
	 * @dataProvider provide_message_wording
	 *
	 * @param mixed  $payload Invalid payload with one error.
	 * @param string $message Expected message.
	 */
	public function test_validate_message_wording( $payload, string $message ): void {
		$this->assertSame( [ $message ], PricingTerms::validate( $payload )->get_error_messages() );
	}

	/**
	 * A plain message, the type list joined by `wp_sprintf( '%l' )` and the undefined-key message.
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public function provide_message_wording(): array {
		return [
			'plain message' => [ 'discount', 'Must be an object or null.' ],
			'type list'     => [ [ 'discount' => self::discount( 'mystery', 1 ) ], 'Must be one of percentage and fixed_amount.' ],
			'unknown key'   => [ [ 'policies' => [] ], 'Not a supported field.' ],
		];
	}

	/**
	 * @dataProvider provide_translated_messages
	 *
	 * @param mixed  $payload Invalid payload with one error.
	 * @param string $text    Source message.
	 */
	public function test_validate_translates_its_messages( $payload, string $text ): void {
		$translate = static function ( string $translation, string $source, string $domain ) use ( $text ): string {
			return 'woocommerce-subscriptions-lite' === $domain && $text === $source ? 'Translated message' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );

		try {
			$errors = PricingTerms::validate( $payload );
		} finally {
			remove_filter( 'gettext', $translate, 10 );
		}

		$this->assertSame( 'Translated message', $errors->get_error_message() );
	}

	/**
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public function provide_translated_messages(): array {
		return [
			'plain message'       => [ 'discount', 'Must be an object or null.' ],
			'unknown key message' => [ [ 'policies' => [] ], 'Not a supported field.' ],
		];
	}
}
