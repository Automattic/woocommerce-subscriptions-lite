<?php
/**
 * PricingTerms - Lite's pricing vocabulary for a plan's `pricing_policy` payload.
 *
 * The engine stores `pricing_policy` as an opaque extension payload; Lite owns
 * its meaning. Shape (the key is optional, no other keys):
 *   { discount: { type: percentage|fixed_amount, value: int|float } | null }
 *
 * A plan has one discount and it applies to every payment. A `fixed_amount` or
 * `price` value is in the store's currency.
 *
 * Writes accept only that shape ({@see self::validate()}): values in their canonical
 * types (no numeric strings) and no key the shape does not define, every error reported
 * at once. Reads are tolerant and never throw ({@see self::from_array()}): an unreadable
 * discount (a numeric string value included) reads as none, and other keys are ignored.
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

	public const TYPES = [ self::TYPE_PERCENTAGE, self::TYPE_FIXED_AMOUNT ];

	private const FIELD = 'pricing_policy';

	private const KEYS = [ 'discount' ];

	private const DISCOUNT_KEYS = [ 'type', 'value' ];

	/**
	 * The discount applied to every payment, or null for none.
	 *
	 * @var array{type: string, value: float}|null
	 */
	private $discount;

	/**
	 * Build from normalized values; use the named constructors.
	 *
	 * @param array{type: string, value: float}|null $discount Discount.
	 */
	private function __construct( ?array $discount ) {
		$this->discount = $discount;
	}

	/**
	 * Tolerant parse of a stored payload. A discount that is not an object, has an unknown
	 * type or a value that is not a finite JSON number in range (a numeric string included)
	 * reads as none.
	 *
	 * @param array<array-key, mixed> $data Decoded pricing_policy payload.
	 */
	public static function from_array( array $data ): self {
		return new self( self::parse_discount( $data['discount'] ?? null ) );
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
		if ( ! ValidationErrors::is_json_object( $data ) ) {
			ValidationErrors::add_not_object_or_null( $errors, self::FIELD );
			return $errors;
		}

		ValidationErrors::validate_additional_properties( $errors, self::FIELD, $data, self::KEYS );

		if ( isset( $data['discount'] ) ) {
			self::validate_discount( $errors, $data['discount'] );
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
	 * Add the validation errors of the discount.
	 *
	 * @param WP_Error $errors   Error collector.
	 * @param mixed    $discount Raw discount, not null.
	 */
	private static function validate_discount( WP_Error $errors, $discount ): void {
		$path = self::FIELD . '.discount';
		if ( ! ValidationErrors::is_json_object( $discount ) ) {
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
				'message' => __( 'Must be a finite number.', 'woocommerce-subscriptions-lite' ),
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
	 * Add a value that is not a number.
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
}
