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
			'price'               => [ 'price', 8 ],
			'zero fixed amount'   => [ 'fixed_amount', 0 ],
			'fractional discount' => [ 'percentage', 12.5 ],
		];
	}

	public function test_a_whole_number_value_reads_as_a_float(): void {
		$discount = PricingTerms::from_array( [ 'discount' => self::discount( 'price', 8 ) ] )->get_discount();

		$this->assertNotNull( $discount );
		$this->assertSame( 8.0, $discount['value'] );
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
			'missing type'        => [ [ 'discount' => [ 'value' => 10 ] ] ],
			'missing value'       => [ [ 'discount' => [ 'type' => 'percentage' ] ] ],
			'non-numeric value'   => [ [ 'discount' => self::discount( 'percentage', 'ten' ) ] ],
			'infinite value'      => [ [ 'discount' => self::discount( 'fixed_amount', INF ) ] ],
			'not a number value'  => [ [ 'discount' => self::discount( 'fixed_amount', NAN ) ] ],
			'negative value'      => [ [ 'discount' => self::discount( 'fixed_amount', -1 ) ] ],
			'percentage over 100' => [ [ 'discount' => self::discount( 'percentage', 150 ) ] ],
		];
	}

	public function test_fees_normalize_to_typed_shape(): void {
		$terms = PricingTerms::from_array(
			[
				'one_time_fees' => [
					[
						'kind'   => 'setup',
						'amount' => 5,
					],
					[
						'kind'      => 'service',
						'amount'    => 7,
						'tax_class' => '',
					],
					'not a fee',
				],
			]
		);

		$fees = $terms->get_one_time_fees();

		$this->assertCount( 2, $fees );
		// A fee without taxable/tax_class normalizes to taxable=false, tax_class=null.
		$this->assertFalse( $fees[0]['taxable'] );
		$this->assertNull( $fees[0]['tax_class'] );
		// A supplied empty-string tax_class is preserved, not coerced to null.
		$this->assertFalse( $fees[1]['taxable'] );
		$this->assertSame( '', $fees[1]['tax_class'] );
	}

	/**
	 * @dataProvider provide_taxable_values
	 *
	 * @param mixed $supplied Raw taxable value as it might arrive from storage.
	 * @param bool  $expected Expected normalized boolean.
	 */
	public function test_taxable_is_interpreted_as_a_real_boolean( $supplied, bool $expected ): void {
		$terms = PricingTerms::from_array(
			[
				'one_time_fees' => [
					[
						'kind'    => 'setup',
						'amount'  => 5,
						'taxable' => $supplied,
					],
				],
			]
		);

		$this->assertSame( $expected, $terms->get_one_time_fees()[0]['taxable'] );
	}

	/**
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public function provide_taxable_values(): array {
		return [
			'bool true'    => [ true, true ],
			'bool false'   => [ false, false ],
			'string true'  => [ 'true', true ],
			'string false' => [ 'false', false ],
			'string one'   => [ '1', true ],
			'string zero'  => [ '0', false ],
			'unrecognized' => [ 'maybe', false ],
		];
	}

	public function test_from_plan_without_payload_is_empty(): void {
		$terms = PricingTerms::from_plan( $this->make_plan() );

		$this->assertNull( $terms->get_discount() );
		$this->assertSame( [], $terms->get_one_time_fees() );
	}

	public function test_from_plan_reads_no_plan_as_empty_terms(): void {
		$terms = PricingTerms::from_plan( null );

		$this->assertNull( $terms->get_discount() );
		$this->assertSame( [], $terms->get_one_time_fees() );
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
			'null discount'     => [
				[
					'discount'      => null,
					'one_time_fees' => [],
				],
			],
			'integer value'     => [ [ 'discount' => self::discount( 'percentage', 10 ) ] ],
			'float value'       => [ [ 'discount' => self::discount( 'fixed_amount', 2.5 ) ] ],
			'percentage at 100' => [ [ 'discount' => self::discount( 'percentage', 100 ) ] ],
			'price'             => [ [ 'discount' => self::discount( 'price', 8 ) ] ],
			'full fee'          => [ [ 'one_time_fees' => [ self::fee() ] ] ],
			'untaxed fee'       => [ [ 'one_time_fees' => [ self::fee( [ 'tax_class' => null ] ) ] ] ],
			'discount and fee'  => [
				[
					'discount'      => self::discount( 'percentage', 10 ),
					'one_time_fees' => [ self::fee( [ 'amount' => 4.99 ] ) ],
				],
			],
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
			'non-string type'           => [ [ 'discount' => self::discount( 1, 10 ) ], [ [ 'invalid_type', 'pricing_policy.discount.type', [ 'type' => 'string' ] ] ] ],
			'infinite value'            => [ [ 'discount' => self::discount( 'fixed_amount', INF ) ], [ [ 'invalid_value', 'pricing_policy.discount.value', [] ] ] ],
			'negative value'            => [ [ 'discount' => self::discount( 'fixed_amount', -1 ) ], [ [ 'out_of_bounds', 'pricing_policy.discount.value', [ 'min' => 0 ] ] ] ],
			'percentage over 100'       => [ [ 'discount' => self::discount( 'percentage', 150 ) ], [ [ 'out_of_bounds', 'pricing_policy.discount.value', [ 'max' => 100 ] ] ] ],
			'discount field marker'     => [ [ 'discount' => self::discount( 'percentage', 10, [ 'field' => 'discount' ] ) ], [ [ $unknown, 'pricing_policy.discount.field', [] ] ] ],
			'discount duration cycles'  => [ [ 'discount' => self::discount( 'percentage', 10, [ 'duration_cycles' => 3 ] ) ], [ [ $unknown, 'pricing_policy.discount.duration_cycles', [] ] ] ],
			'discount starting cycle'   => [ [ 'discount' => self::discount( 'percentage', 10, [ 'starting_cycle' => 2 ] ) ], [ [ $unknown, 'pricing_policy.discount.starting_cycle', [] ] ] ],
			'fees not a list'           => [ [ 'one_time_fees' => 'none' ], [ [ 'invalid_type', 'pricing_policy.one_time_fees', [ 'type' => 'array' ] ] ] ],
			'non-object fee'            => [ [ 'one_time_fees' => [ 5 ] ], [ [ 'invalid_type', 'pricing_policy.one_time_fees.0', $object ] ] ],
			'fee string amount'         => [ [ 'one_time_fees' => [ self::fee( [ 'amount' => '5' ] ) ] ], [ [ 'invalid_type', 'pricing_policy.one_time_fees.0.amount', $number ] ] ],
			'fee negative amount'       => [ [ 'one_time_fees' => [ self::fee( [ 'amount' => -5 ] ) ] ], [ [ 'out_of_bounds', 'pricing_policy.one_time_fees.0.amount', [ 'min' => 0 ] ] ] ],
			'fee infinite amount'       => [ [ 'one_time_fees' => [ self::fee( [ 'amount' => INF ] ) ] ], [ [ 'invalid_value', 'pricing_policy.one_time_fees.0.amount', [] ] ] ],
			'fee string false taxable'  => [ [ 'one_time_fees' => [ self::fee( [ 'taxable' => 'false' ] ) ] ], [ [ 'invalid_type', 'pricing_policy.one_time_fees.0.taxable', [ 'type' => 'boolean' ] ] ] ],
			'fee int taxable'           => [ [ 'one_time_fees' => [ self::fee( [ 'taxable' => 1 ] ) ] ], [ [ 'invalid_type', 'pricing_policy.one_time_fees.0.taxable', [ 'type' => 'boolean' ] ] ] ],
			'fee non-string kind'       => [ [ 'one_time_fees' => [ self::fee( [ 'kind' => 1 ] ) ] ], [ [ 'invalid_type', 'pricing_policy.one_time_fees.0.kind', [ 'type' => 'string' ] ] ] ],
			'fee non-string tax class'  => [ [ 'one_time_fees' => [ self::fee( [ 'tax_class' => 1 ] ) ] ], [ [ 'invalid_type', 'pricing_policy.one_time_fees.0.tax_class', [ 'type' => 'string' ] ] ] ],
			'fee missing kind'          => [ [ 'one_time_fees' => [ self::fee_without( 'kind' ) ] ], [ [ 'required', 'pricing_policy.one_time_fees.0.kind', [] ] ] ],
			'fee missing amount'        => [ [ 'one_time_fees' => [ self::fee_without( 'amount' ) ] ], [ [ 'required', 'pricing_policy.one_time_fees.0.amount', [] ] ] ],
			'fee missing taxable'       => [ [ 'one_time_fees' => [ self::fee_without( 'taxable' ) ] ], [ [ 'required', 'pricing_policy.one_time_fees.0.taxable', [] ] ] ],
			'fee missing tax class'     => [ [ 'one_time_fees' => [ self::fee_without( 'tax_class' ) ] ], [ [ 'required', 'pricing_policy.one_time_fees.0.tax_class', [] ] ] ],
			'fee unknown key'           => [ [ 'one_time_fees' => [ self::fee( [ 'label' => 'Setup' ] ) ] ], [ [ $unknown, 'pricing_policy.one_time_fees.0.label', [] ] ] ],
			'second fee reports index'  => [ [ 'one_time_fees' => [ self::fee(), self::fee( [ 'amount' => -1 ] ) ] ], [ [ 'out_of_bounds', 'pricing_policy.one_time_fees.1.amount', [ 'min' => 0 ] ] ] ],
			'every error at once'       => [
				[
					'policies'      => [],
					'discount'      => self::discount( 'percentage', '150', [ 'field' => 'discount' ] ),
					'one_time_fees' => [
						[
							'amount'    => -5,
							'taxable'   => 'maybe',
							'tax_class' => [ 'reduced' ],
						],
					],
				],
				[
					[ $unknown, 'pricing_policy.policies', [] ],
					[ $unknown, 'pricing_policy.discount.field', [] ],
					[ 'invalid_type', 'pricing_policy.discount.value', $number ],
					[ 'invalid_type', 'pricing_policy.one_time_fees.0.taxable', [ 'type' => 'boolean' ] ],
					[ 'invalid_type', 'pricing_policy.one_time_fees.0.tax_class', [ 'type' => 'string' ] ],
					[ 'required', 'pricing_policy.one_time_fees.0.kind', [] ],
					[ 'out_of_bounds', 'pricing_policy.one_time_fees.0.amount', [ 'min' => 0 ] ],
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
			'not a list'          => [ [ 'one_time_fees' => 'none' ] ],
			'non-object discount' => [ [ 'discount' => 'percentage' ] ],
			'unknown type'        => [ [ 'discount' => self::discount( 'mystery', 1 ) ] ],
			'non-string type'     => [ [ 'discount' => self::discount( 1, 1 ) ] ],
			'missing value'       => [ [ 'discount' => [ 'type' => 'percentage' ] ] ],
			'string value'        => [ [ 'discount' => self::discount( 'percentage', '10' ) ] ],
			'infinite amount'     => [ [ 'one_time_fees' => [ self::fee( [ 'amount' => INF ] ) ] ] ],
			'negative amount'     => [ [ 'one_time_fees' => [ self::fee( [ 'amount' => -5 ] ) ] ] ],
			'percentage over 100' => [ [ 'discount' => self::discount( 'percentage', 150 ) ] ],
			'unknown key'         => [ [ 'policies' => [] ] ],
			'non-bool taxable'    => [ [ 'one_time_fees' => [ self::fee( [ 'taxable' => 'maybe' ] ) ] ] ],
			'non-string class'    => [ [ 'one_time_fees' => [ self::fee( [ 'tax_class' => 1 ] ) ] ] ],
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
			'plain message' => [ [ 'one_time_fees' => 'none' ], 'Must be a list.' ],
			'type list'     => [ [ 'discount' => self::discount( 'mystery', 1 ) ], 'Must be one of percentage, fixed_amount, and price.' ],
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
			'list message'        => [ [ 'one_time_fees' => 'none' ], 'Must be a list.' ],
			'unknown key message' => [ [ 'policies' => [] ], 'Not a supported field.' ],
		];
	}

	/**
	 * A discount.
	 *
	 * @param mixed                $type  Discount type.
	 * @param mixed                $value Discount value.
	 * @param array<string, mixed> $extra Extra keys.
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
