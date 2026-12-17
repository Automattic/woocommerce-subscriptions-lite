<?php
/**
 * ValidationErrors - builds Lite's own plan validation errors in the engine's error shape.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an error with the `field` and `params` data the engine's errors carry, so the
 * plans REST route reports Lite's errors and the engine's the same way. The errors the
 * billing and pricing checks share have one builder each, so each message has one string.
 */
final class ValidationErrors {

	/**
	 * Code of a key the shape does not define (WordPress REST's root word). Lite's
	 * own: the engine's {@see ValidationErrorCode} has no such code.
	 */
	public const ADDITIONAL_PROPERTIES_FORBIDDEN = 'additional_properties_forbidden';

	/**
	 * Add one error with its `field` and `params` data.
	 *
	 * @param WP_Error             $errors  Error collector.
	 * @param string               $code    One of {@see ValidationErrorCode}, or {@see self::ADDITIONAL_PROPERTIES_FORBIDDEN}.
	 * @param string               $field   Field path, in dot notation (`pricing_policy.discount.value`).
	 * @param string               $message Translated, field-free message.
	 * @param array<string, mixed> $params  Values the code's message needs.
	 */
	public static function add( WP_Error $errors, string $code, string $field, string $message, array $params = [] ): void {
		$errors->add(
			$code,
			$message,
			[
				'field'  => $field,
				'params' => $params,
			]
		);
	}

	/**
	 * Whether a decoded JSON value is an object: an array that is not a non-empty list
	 * (`{}` decodes to an empty array).
	 *
	 * @param mixed $value Raw value.
	 * @phpstan-assert-if-true array<array-key, mixed> $value
	 */
	public static function is_json_object( $value ): bool {
		return is_array( $value ) && ( [] === $value || ! array_is_list( $value ) );
	}

	/**
	 * Add a `required` error.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  Field path.
	 */
	public static function add_required( WP_Error $errors, string $field ): void {
		self::add( $errors, ValidationErrorCode::REQUIRED, $field, __( 'This field is required.', 'woocommerce-subscriptions-lite' ) );
	}

	/**
	 * Add an `additional_properties_forbidden` error for each key of `$data` the shape does
	 * not define, under the key's own path (`$path.key`).
	 *
	 * @param WP_Error                $errors  Error collector.
	 * @param string                  $path    Field path of `$data`, such as `pricing_policy.discount`.
	 * @param array<array-key, mixed> $data    Object being checked.
	 * @param string[]                $defined Keys the shape defines.
	 */
	public static function validate_additional_properties( WP_Error $errors, string $path, array $data, array $defined ): void {
		foreach ( array_keys( $data ) as $key ) {
			if ( ! in_array( $key, $defined, true ) ) {
				self::add( $errors, self::ADDITIONAL_PROPERTIES_FORBIDDEN, $path . '.' . $key, __( 'Not a supported field.', 'woocommerce-subscriptions-lite' ) );
			}
		}
	}

	/**
	 * Add an `invalid_type` error for a value that is not a string.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  Field path.
	 */
	public static function add_not_string( WP_Error $errors, string $field ): void {
		self::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be a string.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'string' ]
		);
	}

	/**
	 * Add an `invalid_type` error for a value that is neither an object nor null.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  Field path.
	 */
	public static function add_not_object_or_null( WP_Error $errors, string $field ): void {
		self::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be an object or null.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'object' ]
		);
	}

	/**
	 * Add an `invalid_type` error for a value that is not a number (an int or a float).
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  Field path.
	 */
	public static function add_not_number( WP_Error $errors, string $field ): void {
		self::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be a number.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'number' ]
		);
	}

	/**
	 * Add an `invalid_type` error for a value that is not an integer.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  Field path.
	 */
	public static function add_not_integer( WP_Error $errors, string $field ): void {
		self::add(
			$errors,
			ValidationErrorCode::INVALID_TYPE,
			$field,
			__( 'Must be an integer.', 'woocommerce-subscriptions-lite' ),
			[ 'type' => 'integer' ]
		);
	}

	/**
	 * Add an `out_of_bounds` error for a number below `$min`.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  Field path.
	 * @param int      $min    Smallest allowed value.
	 */
	public static function add_below_minimum( WP_Error $errors, string $field, int $min ): void {
		self::add( $errors, ValidationErrorCode::OUT_OF_BOUNDS, $field, self::get_below_minimum_message( $min ), [ 'min' => $min ] );
	}

	/**
	 * Message for a number below `$min`: "Must not be negative." for 0.
	 *
	 * @param int $min Smallest allowed value.
	 */
	public static function get_below_minimum_message( int $min ): string {
		if ( 0 === $min ) {
			return __( 'Must not be negative.', 'woocommerce-subscriptions-lite' );
		}

		/* translators: %d: the smallest allowed value. */
		return sprintf( __( 'Must be %d or greater.', 'woocommerce-subscriptions-lite' ), $min );
	}

	/**
	 * Add an `out_of_bounds` error for a number above `$max`.
	 *
	 * @param WP_Error $errors Error collector.
	 * @param string   $field  Field path.
	 * @param int      $max    Largest allowed value.
	 */
	public static function add_above_maximum( WP_Error $errors, string $field, int $max ): void {
		self::add(
			$errors,
			ValidationErrorCode::OUT_OF_BOUNDS,
			$field,
			/* translators: %d: the largest allowed value. */
			sprintf( __( 'Must not exceed %d.', 'woocommerce-subscriptions-lite' ), $max ),
			[ 'max' => $max ]
		);
	}

	/**
	 * Add a `not_in_enum` error.
	 *
	 * @param WP_Error $errors  Error collector.
	 * @param string   $field   Field path.
	 * @param string[] $allowed The allowed values.
	 */
	public static function add_not_in_enum( WP_Error $errors, string $field, array $allowed ): void {
		self::add(
			$errors,
			ValidationErrorCode::NOT_IN_ENUM,
			$field,
			/* translators: %l: list of allowed values, such as "day, week, month, and year". */
			wp_sprintf( __( 'Must be one of %l.', 'woocommerce-subscriptions-lite' ), $allowed ),
			[ 'allowed' => $allowed ]
		);
	}
}
