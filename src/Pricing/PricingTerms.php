<?php
/**
 * PricingTerms - Lite's pricing vocabulary for a plan's `pricing_policy` payload.
 *
 * The engine stores `pricing_policy` as an opaque extension payload; Lite owns
 * its meaning. Shape (both keys optional, no other keys):
 *   {
 *     discount: { type: percentage|fixed_amount|price, value: int|float } | null,
 *     one_time_fees: [ { kind: string, amount: int|float, taxable: bool, tax_class: string|null }, ... ]
 *   }
 *
 * A plan has one discount and it applies to every payment. A `fixed_amount` or
 * `price` value is in the store's currency.
 *
 * Writes accept only that shape ({@see self::validate()}): values in their canonical
 * types (no numeric strings, a real boolean `taxable`) and no key the shape does not
 * define, every error reported at once. Reads are tolerant and never throw
 * ({@see self::from_array()}): an unreadable discount (a numeric string value included)
 * reads as none, and fees are coerced rather than rejected (a
 * non-numeric amount reads as 0, an unreadable `taxable` as false). Fee `tax_class`
 * keeps `''` (the store's Standard class) distinct from `null` (untaxed).
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable, normalized pricing terms.
 */
final class PricingTerms {

	public const TYPE_PERCENTAGE   = 'percentage';
	public const TYPE_FIXED_AMOUNT = 'fixed_amount';
	public const TYPE_PRICE        = 'price';

	public const TYPES = [ self::TYPE_PERCENTAGE, self::TYPE_FIXED_AMOUNT, self::TYPE_PRICE ];

	private const FIELD = 'pricing_policy';

	private const KEYS = [ 'discount', 'one_time_fees' ];

	private const DISCOUNT_KEYS = [ 'type', 'value' ];

	private const FEE_KEYS = [ 'kind', 'amount', 'taxable', 'tax_class' ];

	/**
	 * The discount applied to every payment, or null for none.
	 *
	 * @var array{type: string, value: float}|null
	 */
	private $discount;

	/**
	 * One-time fees.
	 *
	 * @var array<int, array{kind: string, amount: float, taxable: bool, tax_class: string|null}>
	 */
	private $one_time_fees;

	/**
	 * Build from normalized values; use the named constructors.
	 *
	 * @param array{type: string, value: float}|null                                                $discount      Discount.
	 * @param array<int, array{kind: string, amount: float, taxable: bool, tax_class: string|null}> $one_time_fees Fees.
	 */
	private function __construct( ?array $discount, array $one_time_fees ) {
		$this->discount      = $discount;
		$this->one_time_fees = $one_time_fees;
	}

	/**
	 * Tolerant parse of a stored payload. A discount that is not an object, has an unknown
	 * type or a value that is not a finite JSON number in range (a numeric string included)
	 * reads as none; fees with a negative or non-finite amount are dropped.
	 *
	 * @param array<array-key, mixed> $data Decoded pricing_policy payload.
	 */
	public static function from_array( array $data ): self {
		$fees    = [];
		$entries = isset( $data['one_time_fees'] ) && is_array( $data['one_time_fees'] ) ? $data['one_time_fees'] : [];
		foreach ( $entries as $entry ) {
			$fee = is_array( $entry ) ? self::parse_fee( $entry ) : null;
			if ( null !== $fee ) {
				$fees[] = $fee;
			}
		}

		return new self( self::parse_discount( $data['discount'] ?? null ), $fees );
	}

	/**
	 * Terms of a plan; empty terms when there is no plan or it carries no payload.
	 *
	 * @param PlanView|null $plan Plan.
	 */
	public static function from_plan( ?PlanView $plan ): self {
		return self::from_array( null !== $plan ? $plan->get_pricing_policy() ?? [] : [] );
	}

	/**
	 * Strict validation for a plan write. Null is valid (no terms). Each error carries an
	 * error code, a translated field-free message and `field` (dot path) / `params` data.
	 *
	 * @param mixed $data Raw pricing_policy payload.
	 * @return WP_Error Validation errors; none when valid.
	 */
	public static function validate( $data ): WP_Error {
		$errors = new WP_Error();
		if ( null === $data ) {
			return $errors;
		}
		if ( ! self::is_json_object( $data ) ) {
			ValidationErrors::add(
				$errors,
				ValidationErrorCode::INVALID_TYPE,
				self::FIELD,
				__( 'Must be an object or null.', 'woocommerce-subscriptions-lite' ),
				[ 'type' => 'object' ]
			);
			return $errors;
		}

		ValidationErrors::validate_additional_properties( $errors, self::FIELD, $data, self::KEYS );

		if ( isset( $data['discount'] ) ) {
			self::validate_discount( $errors, $data['discount'] );
		}

		$fees = $data['one_time_fees'] ?? null;
		if ( null !== $fees ) {
			self::validate_fees( $errors, $fees );
		}

		return $errors;
	}

	/**
	 * The discount applied to every payment, or null for none.
	 *
	 * @return array{type: string, value: float}|null
	 */
	public function get_discount(): ?array {
		return $this->discount;
	}

	/**
	 * One-time fees.
	 *
	 * @return array<int, array{kind: string, amount: float, taxable: bool, tax_class: string|null}>
	 */
	public function get_one_time_fees(): array {
		return $this->one_time_fees;
	}

	/**
	 * Parse the stored discount, or null when there is none or it is unreadable.
	 *
	 * @param mixed $discount Raw discount.
	 * @return array{type: string, value: float}|null
	 */
	private static function parse_discount( $discount ): ?array {
		if ( ! is_array( $discount ) || ! isset( $discount['type'] ) || ! in_array( $discount['type'], self::TYPES, true ) ) {
			return null;
		}

		$value = $discount['value'] ?? null;
		if ( ! self::is_json_number( $value ) || null !== self::value_error( (string) $discount['type'], (float) $value ) ) {
			return null;
		}

		return [
			'type'  => (string) $discount['type'],
			'value' => (float) $value,
		];
	}

	/**
	 * Normalize one fee entry (float amount, real boolean taxable, scalar
	 * tax_class), or null when its amount is negative or not finite.
	 *
	 * @param array<array-key, mixed> $entry Raw entry.
	 * @return array{kind: string, amount: float, taxable: bool, tax_class: string|null}|null
	 */
	private static function parse_fee( array $entry ): ?array {
		$amount = isset( $entry['amount'] ) && is_numeric( $entry['amount'] ) ? (float) $entry['amount'] : 0.0;
		if ( ! is_finite( $amount ) || $amount < 0 ) {
			return null;
		}

		// A stored 'false' string must not read as taxable.
		$taxable = false;
		if ( array_key_exists( 'taxable', $entry ) ) {
			$taxable = (bool) filter_var( $entry['taxable'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		}

		return [
			'kind'      => isset( $entry['kind'] ) && is_scalar( $entry['kind'] ) ? (string) $entry['kind'] : '',
			'amount'    => $amount,
			'taxable'   => $taxable,
			'tax_class' => array_key_exists( 'tax_class', $entry ) && is_scalar( $entry['tax_class'] ) ? (string) $entry['tax_class'] : null,
		];
	}

	/**
	 * Add the validation errors of the discount.
	 *
	 * @param WP_Error $errors   Error collector.
	 * @param mixed    $discount Raw discount, not null.
	 */
	private static function validate_discount( WP_Error $errors, $discount ): void {
		$path = self::FIELD . '.discount';
		if ( ! self::is_json_object( $discount ) ) {
			self::add_not_object( $errors, $path );
			return;
		}

		$type       = $discount['type'] ?? null;
		$type_field = $path . '.type';
		if ( ! array_key_exists( 'type', $discount ) ) {
			ValidationErrors::add_required( $errors, $type_field );
		} elseif ( ! is_string( $type ) ) {
			ValidationErrors::add_not_string( $errors, $type_field );
		} elseif ( ! in_array( $type, self::TYPES, true ) ) {
			ValidationErrors::add_not_in_enum( $errors, $type_field, self::TYPES );
		}

		$value_field = $path . '.value';
		if ( ! array_key_exists( 'value', $discount ) ) {
			ValidationErrors::add_required( $errors, $value_field );
		} elseif ( ! self::is_json_number( $discount['value'] ) ) {
			self::add_not_number( $errors, $value_field );
		} else {
			$error = self::value_error( is_string( $type ) ? $type : '', (float) $discount['value'] );
			if ( null !== $error ) {
				ValidationErrors::add( $errors, $error['code'], $value_field, $error['message'], $error['params'] );
			}
		}

		ValidationErrors::validate_additional_properties( $errors, $path, $discount, self::DISCOUNT_KEYS );
	}

	/**
	 * Range error for a discount value, shared by the write check and the tolerant read:
	 * the error code, its params and a translated, field-free message.
	 *
	 * @param string $type  Discount type.
	 * @param float  $value Numeric value.
	 * @return array{code: string, message: string, params: array<string, int>}|null
	 */
	private static function value_error( string $type, float $value ): ?array {
		if ( ! is_finite( $value ) ) {
			return [
				'code'    => ValidationErrorCode::INVALID_VALUE,
				'message' => self::get_finite_message(),
				'params'  => [],
			];
		}
		if ( $value < 0 ) {
			return [
				'code'    => ValidationErrorCode::OUT_OF_BOUNDS,
				'message' => ValidationErrors::get_below_minimum_message( 0 ),
				'params'  => [ 'min' => 0 ],
			];
		}
		if ( self::TYPE_PERCENTAGE === $type && $value > 100 ) {
			return [
				'code'    => ValidationErrorCode::OUT_OF_BOUNDS,
				'message' => __( 'Must not exceed 100 for a percentage discount.', 'woocommerce-subscriptions-lite' ),
				'params'  => [ 'max' => 100 ],
			];
		}

		return null;
	}

	/**
	 * Add the validation errors of the fee list and each of its entries.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param mixed    $fees   Raw fee list, not null.
	 */
	private static function validate_fees( WP_Error $errors, $fees ): void {
		$path = self::FIELD . '.one_time_fees';
		if ( ! is_array( $fees ) || ! array_is_list( $fees ) ) {
			ValidationErrors::add(
				$errors,
				ValidationErrorCode::INVALID_TYPE,
				$path,
				__( 'Must be a list.', 'woocommerce-subscriptions-lite' ),
				[ 'type' => 'array' ]
			);
			return;
		}

		foreach ( $fees as $index => $entry ) {
			self::validate_fee( $errors, $path . '.' . $index, $entry );
		}
	}

	/**
	 * Add the validation errors of one fee entry.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $path   The entry's field path, such as `pricing_policy.one_time_fees.0`.
	 * @param mixed    $entry  Raw entry.
	 */
	private static function validate_fee( WP_Error $errors, string $path, $entry ): void {
		if ( ! self::is_json_object( $entry ) ) {
			self::add_not_object( $errors, $path );
			return;
		}

		foreach ( self::FEE_KEYS as $key ) {
			if ( ! array_key_exists( $key, $entry ) ) {
				ValidationErrors::add_required( $errors, $path . '.' . $key );
			}
		}

		if ( array_key_exists( 'kind', $entry ) && ! is_string( $entry['kind'] ) ) {
			ValidationErrors::add_not_string( $errors, $path . '.kind' );
		}

		if ( array_key_exists( 'amount', $entry ) ) {
			self::validate_fee_amount( $errors, $path . '.amount', $entry['amount'] );
		}

		if ( array_key_exists( 'taxable', $entry ) && ! is_bool( $entry['taxable'] ) ) {
			self::add_not_boolean( $errors, $path . '.taxable' );
		}

		if ( isset( $entry['tax_class'] ) && ! is_string( $entry['tax_class'] ) ) {
			self::add_not_string_or_null( $errors, $path . '.tax_class' );
		}

		ValidationErrors::validate_additional_properties( $errors, $path, $entry, self::FEE_KEYS );
	}

	/**
	 * Add the error of a fee amount: a JSON number, finite, not negative.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  The amount's field path.
	 * @param mixed    $amount Raw amount.
	 */
	private static function validate_fee_amount( WP_Error $errors, string $field, $amount ): void {
		if ( ! self::is_json_number( $amount ) ) {
			self::add_not_number( $errors, $field );
		} elseif ( ! is_finite( (float) $amount ) ) {
			ValidationErrors::add( $errors, ValidationErrorCode::INVALID_VALUE, $field, self::get_finite_message() );
		} elseif ( $amount < 0 ) {
			ValidationErrors::add_below_minimum( $errors, $field, 0 );
		}
	}

	/**
	 * Whether a decoded JSON value is an object: an array that is not a non-empty list
	 * (`{}` decodes to an empty array).
	 *
	 * @param mixed $value Raw value.
	 * @phpstan-assert-if-true array<array-key, mixed> $value
	 */
	private static function is_json_object( $value ): bool {
		return is_array( $value ) && ( [] === $value || ! array_is_list( $value ) );
	}

	/**
	 * Whether a value is a JSON number: an int or a float, never a numeric string or a boolean.
	 *
	 * @param mixed $value Raw value.
	 * @phpstan-assert-if-true int|float $value
	 */
	private static function is_json_number( $value ): bool {
		return is_int( $value ) || is_float( $value );
	}

	/**
	 * Add a value that is not an object.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  The value's field path.
	 */
	private static function add_not_object( WP_Error $errors, string $field ): void {
		ValidationErrors::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be an object.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'object' ]
		);
	}

	/**
	 * Add a value or amount that is not a number.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  The value's field path.
	 */
	private static function add_not_number( WP_Error $errors, string $field ): void {
		ValidationErrors::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be a number.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'number' ]
		);
	}

	/**
	 * Add a fee `taxable` that is not a boolean.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  The value's field path.
	 */
	private static function add_not_boolean( WP_Error $errors, string $field ): void {
		ValidationErrors::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be true or false.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'boolean' ]
		);
	}

	/**
	 * Add a fee `tax_class` that is neither a string nor null.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  The value's field path.
	 */
	private static function add_not_string_or_null( WP_Error $errors, string $field ): void {
		ValidationErrors::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be a string or null.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'string' ]
		);
	}

	/**
	 * Message for a number that is not finite, shared by discount values and fee amounts.
	 */
	private static function get_finite_message(): string {
		return __( 'Must be a finite number.', 'woocommerce-subscriptions-lite' );
	}
}
