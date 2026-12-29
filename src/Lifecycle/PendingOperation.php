<?php
/**
 * PendingOperation - the record of an operation that has started and is not complete, and the
 * schema it is stored in.
 *
 * It holds every value the remaining steps need, worked out before the operation's first write.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * A started operation, as stored on the subscription.
 */
final class PendingOperation {

	/**
	 * Version of the fields this class stores.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Every stored field.
	 */
	private const FIELDS = [ 'schema_version', 'id', 'operation', 'actor', 'created_gmt', 'attempts', 'cycle_id', 'order_id', 'next_payment_gmt' ];

	/**
	 * Roles an actor can have.
	 */
	private const ACTOR_ROLES = [ History::ROLE_CUSTOMER, History::ROLE_MERCHANT, History::ROLE_SYSTEM ];

	/**
	 * The stored fields.
	 *
	 * @var array<string, mixed>
	 */
	private $payload;

	/**
	 * Wrap a checked payload.
	 *
	 * @param array<string, mixed> $payload Payload.
	 */
	private function __construct( array $payload ) {
		$this->payload = $payload;
	}

	/**
	 * Describe an operation that starts now, on its first attempt.
	 *
	 * @param string                                 $operation        Operation label, as on the contract's lock.
	 * @param array{role: string, user_id: int|null} $actor            Who asked for it, from {@see History::get_actor()}.
	 * @param int|null                               $cycle_id         The unpaid billing cycle it cancels, if any.
	 * @param int|null                               $order_id         That cycle's order, if any.
	 * @param string|null                            $next_payment_gmt The next payment date it clears, if any.
	 * @throws InvalidArgumentException If a value does not have the stored form.
	 */
	public static function create( string $operation, array $actor, ?int $cycle_id, ?int $order_id, ?string $next_payment_gmt ): self {
		$payload = [
			'schema_version'   => self::SCHEMA_VERSION,
			'id'               => wp_generate_uuid4(),
			'operation'        => $operation,
			'actor'            => $actor,
			'created_gmt'      => gmdate( 'Y-m-d H:i:s' ),
			'attempts'         => 1,
			'cycle_id'         => $cycle_id,
			'order_id'         => $order_id,
			'next_payment_gmt' => $next_payment_gmt,
		];
		if ( ! self::is_valid( $payload ) ) {
			throw new InvalidArgumentException( 'The pending operation has a value that cannot be stored.' );
		}

		return new self( $payload );
	}

	/**
	 * Read a stored record. Nothing is converted: any other shape, type or version is unreadable.
	 *
	 * @param mixed $payload Stored value.
	 * @return self|null Null when it is unreadable.
	 */
	public static function from_payload( $payload ): ?self {
		return is_array( $payload ) && self::is_valid( $payload ) ? new self( $payload ) : null;
	}

	/**
	 * The record as stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_payload(): array {
		return $this->payload;
	}

	/**
	 * The same operation with one more attempt counted.
	 */
	public function with_next_attempt(): self {
		return new self( array_merge( $this->payload, [ 'attempts' => $this->get_attempts() + 1 ] ) );
	}

	/**
	 * Unique id of this run of the operation.
	 */
	public function get_id(): string {
		return $this->payload['id'];
	}

	/**
	 * Operation label.
	 */
	public function get_operation(): string {
		return $this->payload['operation'];
	}

	/**
	 * Who asked for the operation.
	 *
	 * @return array{role: string, user_id: int|null}
	 */
	public function get_actor(): array {
		return $this->payload['actor'];
	}

	/**
	 * When the operation started, GMT.
	 */
	public function get_created_gmt(): string {
		return $this->payload['created_gmt'];
	}

	/**
	 * Attempts started so far, from 1.
	 */
	public function get_attempts(): int {
		return $this->payload['attempts'];
	}

	/**
	 * The unpaid billing cycle the operation cancels, if any.
	 */
	public function get_cycle_id(): ?int {
		return $this->payload['cycle_id'];
	}

	/**
	 * The order of that cycle, if any.
	 */
	public function get_order_id(): ?int {
		return $this->payload['order_id'];
	}

	/**
	 * The next payment date the operation clears, GMT, if any.
	 */
	public function get_next_payment_gmt(): ?string {
		return $this->payload['next_payment_gmt'];
	}

	/**
	 * Whether the payload has exactly the stored fields, each in its stored type.
	 *
	 * @param array<array-key, mixed> $payload Payload.
	 */
	private static function is_valid( array $payload ): bool {
		if ( ! self::has_exact_keys( $payload, self::FIELDS ) ) {
			return false;
		}

		return self::SCHEMA_VERSION === $payload['schema_version']
			&& is_string( $payload['id'] ) && wp_is_uuid( $payload['id'], 4 )
			&& is_string( $payload['operation'] ) && '' !== $payload['operation']
			&& self::is_actor( $payload['actor'] )
			&& self::is_datetime( $payload['created_gmt'] )
			&& self::is_positive_int( $payload['attempts'] )
			&& ( null === $payload['cycle_id'] || self::is_positive_int( $payload['cycle_id'] ) )
			&& ( null === $payload['order_id'] || self::is_positive_int( $payload['order_id'] ) )
			&& ( null === $payload['next_payment_gmt'] || self::is_datetime( $payload['next_payment_gmt'] ) );
	}

	/**
	 * Whether the array has these keys and no other.
	 *
	 * @param array<array-key, mixed> $values Array to check.
	 * @param array<int, string>      $keys   Expected keys.
	 */
	private static function has_exact_keys( array $values, array $keys ): bool {
		return count( $values ) === count( $keys ) && [] === array_diff_key( array_flip( $keys ), $values );
	}

	/**
	 * Whether the stored value names an actor.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function is_actor( $value ): bool {
		return is_array( $value )
			&& self::has_exact_keys( $value, [ 'role', 'user_id' ] )
			&& in_array( $value['role'], self::ACTOR_ROLES, true )
			&& ( null === $value['user_id'] || self::is_positive_int( $value['user_id'] ) );
	}

	/**
	 * Whether the stored value is an integer above 0; a numeric string is not.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function is_positive_int( $value ): bool {
		return is_int( $value ) && $value > 0;
	}

	/**
	 * Whether the stored value is a `Y-m-d H:i:s` moment.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function is_datetime( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$moment = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );

		return false !== $moment && $moment->format( 'Y-m-d H:i:s' ) === $value;
	}
}
