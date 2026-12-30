<?php
/**
 * AgreementRecord - what the shopper agreed to, as their checkout showed it, and the schema it is
 * stored in.
 *
 * Checkout captures the record when the order is placed ({@see \Automattic\WooCommerce\SubscriptionsLite\Checkout\AgreementCapture})
 * and keeps it on the order; contract creation copies it to the subscription's history as its
 * first entry. The record holds the texts after any merchant edit, with the order button's label
 * in place of `[order_button]`, the order summary's figures, how the shopper agreed and the state
 * of the tick-box setting. It never changes afterwards: the plan, the product, the price and the
 * settings can change without reaching it.
 *
 * Every value is stored in one canonical form (a decimal string, a GMT `Y-m-d H:i:s` moment, a
 * slug from a fixed set, a bool), and a payload with any other value, or a key the schema does
 * not define, is refused on write and unreadable on read.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\TermsAgreement
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\TermsAgreement;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * The record of an agreement.
 */
final class AgreementRecord {

	/**
	 * Version of the payload fields this class writes.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Order meta key holding {@see self::to_payload()} between checkout and the subscription's creation.
	 */
	public const ORDER_META_KEY = '_wcsl_agreement';

	/**
	 * Page: the checkout.
	 */
	public const PAGE_CHECKOUT = 'checkout';

	/**
	 * How the shopper agreed: by using the order button.
	 */
	public const MEANS_ORDER_BUTTON = 'order-button';

	/**
	 * Format of a GMT moment.
	 */
	private const GMT_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Pages an agreement can be given on.
	 */
	private const PAGES = [ self::PAGE_CHECKOUT ];

	/**
	 * Ways a shopper can agree.
	 */
	private const MEANS = [ self::MEANS_ORDER_BUTTON ];

	/**
	 * Billing periods.
	 */
	private const PERIODS = [ 'day', 'week', 'month', 'year' ];

	/**
	 * Keys of the payload, and of each of its objects.
	 */
	private const KEYS = [
		''          => [ 'schema_version', 'agreed_at_gmt', 'page', 'order_id', 'texts', 'summary', 'agreed_by', 'tick_box' ],
		'texts'     => [ 'disclosure', 'agreement_sentence' ],
		'summary'   => [ 'recurring_total', 'currency', 'period', 'interval', 'first_renewal_gmt', 'max_cycles', 'final_payment_gmt', 'shown' ],
		'shown'     => [ 'recurring_total', 'first_renewal_date', 'length' ],
		'agreed_by' => [ 'means', 'label', 'label_from_page' ],
		'tick_box'  => [ 'enabled', 'shown' ],
	];

	/**
	 * The canonical payload.
	 *
	 * @var array<string, mixed>
	 */
	private $payload;

	/**
	 * Use {@see self::create()} or {@see self::from_payload()}.
	 *
	 * @param array<string, mixed> $payload Canonical payload.
	 */
	private function __construct( array $payload ) {
		$this->payload = $payload;
	}

	/**
	 * A record from a payload. The write check: a payload with a value that is not canonical, or
	 * a key the schema does not define, is refused.
	 *
	 * @param mixed $payload Payload, as {@see self::to_payload()} returns it.
	 * @throws InvalidArgumentException With every problem, when the payload is not canonical.
	 */
	public static function create( $payload ): self {
		$problems = self::get_problems( $payload );
		if ( [] !== $problems ) {
			throw new InvalidArgumentException( esc_html( 'The agreement record is not canonical: ' . implode( '; ', $problems ) . '.' ) );
		}

		return new self( self::order_keys( $payload ) );
	}

	/**
	 * A stored record; null when it is unreadable ({@see self::get_problems()}).
	 *
	 * @param mixed $payload Stored payload.
	 */
	public static function from_payload( $payload ): ?self {
		return [] === self::get_problems( $payload ) ? new self( self::order_keys( $payload ) ) : null;
	}

	/**
	 * Whether a newer version of the plugin stored the payload, which this version cannot read.
	 *
	 * @param mixed $payload Stored payload.
	 */
	public static function is_newer_version( $payload ): bool {
		return is_array( $payload ) && is_int( $payload['schema_version'] ?? null ) && $payload['schema_version'] > self::SCHEMA_VERSION;
	}

	/**
	 * Why a payload is not a canonical record of this version: one line per problem, in English,
	 * for the log. Empty when it is canonical.
	 *
	 * @param mixed $payload Payload.
	 * @return string[]
	 */
	public static function get_problems( $payload ): array {
		if ( ! is_array( $payload ) ) {
			return [ 'the payload is not an array' ];
		}
		if ( self::SCHEMA_VERSION !== ( $payload['schema_version'] ?? null ) ) {
			return [ 'schema_version is not ' . self::SCHEMA_VERSION ];
		}

		$problems = self::get_key_problems( '', $payload );
		$problems = array_merge( $problems, self::get_gmt_problems( 'agreed_at_gmt', $payload['agreed_at_gmt'] ?? null, false ) );
		if ( ! in_array( $payload['page'] ?? null, self::PAGES, true ) ) {
			$problems[] = 'page is not one of ' . implode( ', ', self::PAGES );
		}
		$problems = array_merge( $problems, self::get_positive_int_problems( 'order_id', $payload['order_id'] ?? null, true ) );

		$problems = array_merge( $problems, self::get_texts_problems( $payload['texts'] ?? null ) );
		$problems = array_merge( $problems, self::get_summary_problems( $payload['summary'] ?? null ) );
		$problems = array_merge( $problems, self::get_agreed_by_problems( $payload['agreed_by'] ?? null ) );
		$problems = array_merge( $problems, self::get_tick_box_problems( $payload['tick_box'] ?? null ) );

		return $problems;
	}

	/**
	 * The same record tied to its first order.
	 *
	 * @param int $order_id Order id.
	 */
	public function with_order_id( int $order_id ): self {
		return self::create( [ 'order_id' => $order_id ] + $this->payload );
	}

	/**
	 * When the shopper agreed, as a UTC moment.
	 */
	public function get_agreed_at(): DateTimeImmutable {
		return new DateTimeImmutable( $this->payload['agreed_at_gmt'], new DateTimeZone( 'UTC' ) );
	}

	/**
	 * When the shopper agreed (GMT `Y-m-d H:i:s`).
	 */
	public function get_agreed_at_gmt(): string {
		return $this->payload['agreed_at_gmt'];
	}

	/**
	 * The page the shopper agreed on: one of the `PAGE_*` constants.
	 */
	public function get_page(): string {
		return $this->payload['page'];
	}

	/**
	 * The first order; null until the record is tied to it.
	 */
	public function get_order_id(): ?int {
		return $this->payload['order_id'];
	}

	/**
	 * The texts as shown, as safe HTML: `disclosure` and `agreement_sentence`.
	 *
	 * @return array<string, string>
	 */
	public function get_texts(): array {
		return $this->payload['texts'];
	}

	/**
	 * The order summary's figures for the subscription: `recurring_total` (a decimal string),
	 * `currency`, `period`, `interval`, `first_renewal_gmt`, `max_cycles` (null without an end),
	 * `final_payment_gmt` (null without an end) and `shown`, the figures as the page showed them:
	 * `recurring_total` with how often it bills, `first_renewal_date` and `length` ('' without an end).
	 *
	 * @return array<string, mixed>
	 */
	public function get_summary(): array {
		return $this->payload['summary'];
	}

	/**
	 * How the shopper agreed: `means` (one of the `MEANS_*` constants), the `label` of the button,
	 * and `label_from_page`, whether the page reported the label it showed (else the label is the
	 * store's own, as the server knew it).
	 *
	 * @return array{means: string, label: string, label_from_page: bool}
	 */
	public function get_agreed_by(): array {
		return $this->payload['agreed_by'];
	}

	/**
	 * The tick-box setting when the shopper agreed: `enabled`, and whether the box was `shown`.
	 *
	 * @return array{enabled: bool, shown: bool}
	 */
	public function get_tick_box(): array {
		return $this->payload['tick_box'];
	}

	/**
	 * The record as stored, its schema version included.
	 *
	 * @return array<string, mixed>
	 */
	public function to_payload(): array {
		return $this->payload;
	}

	/**
	 * The payload with its keys in the schema's order, at every level, so two records of the same
	 * agreement compare equal.
	 *
	 * @param array<string, mixed> $payload Canonical payload.
	 * @return array<string, mixed>
	 */
	private static function order_keys( array $payload ): array {
		$ordered = [];
		foreach ( self::KEYS[''] as $key ) {
			$ordered[ $key ] = $payload[ $key ];
		}
		foreach ( [ 'texts', 'agreed_by', 'tick_box' ] as $object ) {
			$ordered[ $object ] = self::order_object_keys( $object, $payload[ $object ] );
		}
		$ordered['summary']          = self::order_object_keys( 'summary', $payload['summary'] );
		$ordered['summary']['shown'] = self::order_object_keys( 'shown', $payload['summary']['shown'] );

		return $ordered;
	}

	/**
	 * One object of the payload with its keys in the schema's order.
	 *
	 * @param string               $name   Object name in {@see self::KEYS}.
	 * @param array<string, mixed> $values Its canonical values.
	 * @return array<string, mixed>
	 */
	private static function order_object_keys( string $name, array $values ): array {
		$ordered = [];
		foreach ( self::KEYS[ $name ] as $key ) {
			$ordered[ $key ] = $values[ $key ];
		}

		return $ordered;
	}

	/**
	 * The problems of an object's keys: a missing key, or one the schema does not define.
	 *
	 * @param string $name   Object name in {@see self::KEYS}; '' for the payload itself.
	 * @param mixed  $values Its values.
	 * @return string[]
	 */
	private static function get_key_problems( string $name, $values ): array {
		$path = '' === $name ? '' : $name . '.';
		if ( ! is_array( $values ) ) {
			return [ ( '' === $name ? 'the payload' : $name ) . ' is not an object' ];
		}

		$problems = [];
		foreach ( array_diff( self::KEYS[ $name ], array_keys( $values ) ) as $missing ) {
			$problems[] = $path . $missing . ' is missing';
		}
		foreach ( array_diff( array_keys( $values ), self::KEYS[ $name ] ) as $unknown ) {
			$problems[] = $path . $unknown . ' is not a field of the schema';
		}

		return $problems;
	}

	/**
	 * The problems of the texts.
	 *
	 * @param mixed $texts The `texts` object.
	 * @return string[]
	 */
	private static function get_texts_problems( $texts ): array {
		$problems = self::get_key_problems( 'texts', $texts );
		if ( ! is_array( $texts ) ) {
			return $problems;
		}
		foreach ( self::KEYS['texts'] as $key ) {
			if ( array_key_exists( $key, $texts ) && ! is_string( $texts[ $key ] ) ) {
				$problems[] = 'texts.' . $key . ' is not a string';
			}
		}

		return $problems;
	}

	/**
	 * The problems of the summary and the figures as shown.
	 *
	 * @param mixed $summary The `summary` object.
	 * @return string[]
	 */
	private static function get_summary_problems( $summary ): array {
		$problems = self::get_key_problems( 'summary', $summary );
		if ( ! is_array( $summary ) ) {
			return $problems;
		}

		if ( array_key_exists( 'recurring_total', $summary ) && ! self::is_decimal( $summary['recurring_total'] ) ) {
			$problems[] = 'summary.recurring_total is not a decimal string';
		}
		if ( array_key_exists( 'currency', $summary ) && ( ! is_string( $summary['currency'] ) || 1 !== preg_match( '/^[A-Z]{3}$/', $summary['currency'] ) ) ) {
			$problems[] = 'summary.currency is not a currency code';
		}
		if ( array_key_exists( 'period', $summary ) && ! in_array( $summary['period'], self::PERIODS, true ) ) {
			$problems[] = 'summary.period is not one of ' . implode( ', ', self::PERIODS );
		}
		$problems = array_merge( $problems, self::get_positive_int_problems( 'summary.interval', $summary['interval'] ?? null, false ) );
		$problems = array_merge( $problems, self::get_gmt_problems( 'summary.first_renewal_gmt', $summary['first_renewal_gmt'] ?? null, false ) );
		$problems = array_merge( $problems, self::get_positive_int_problems( 'summary.max_cycles', $summary['max_cycles'] ?? null, true ) );
		$problems = array_merge( $problems, self::get_gmt_problems( 'summary.final_payment_gmt', $summary['final_payment_gmt'] ?? null, true ) );
		if ( array_key_exists( 'max_cycles', $summary ) && array_key_exists( 'final_payment_gmt', $summary ) && ( null === $summary['max_cycles'] ) !== ( null === $summary['final_payment_gmt'] ) ) {
			$problems[] = 'summary.max_cycles and summary.final_payment_gmt are not both set or both null';
		}

		$shown    = $summary['shown'] ?? null;
		$problems = array_merge( $problems, self::get_key_problems( 'shown', $shown ) );
		if ( is_array( $shown ) ) {
			foreach ( self::KEYS['shown'] as $key ) {
				if ( array_key_exists( $key, $shown ) && ! is_string( $shown[ $key ] ) ) {
					$problems[] = 'shown.' . $key . ' is not a string';
				}
			}
		}

		return $problems;
	}

	/**
	 * The problems of how the shopper agreed.
	 *
	 * @param mixed $agreed_by The `agreed_by` object.
	 * @return string[]
	 */
	private static function get_agreed_by_problems( $agreed_by ): array {
		$problems = self::get_key_problems( 'agreed_by', $agreed_by );
		if ( ! is_array( $agreed_by ) ) {
			return $problems;
		}
		if ( array_key_exists( 'means', $agreed_by ) && ! in_array( $agreed_by['means'], self::MEANS, true ) ) {
			$problems[] = 'agreed_by.means is not one of ' . implode( ', ', self::MEANS );
		}
		if ( array_key_exists( 'label', $agreed_by ) && ( ! is_string( $agreed_by['label'] ) || '' === $agreed_by['label'] ) ) {
			$problems[] = 'agreed_by.label is not a non-empty string';
		}
		if ( array_key_exists( 'label_from_page', $agreed_by ) && ! is_bool( $agreed_by['label_from_page'] ) ) {
			$problems[] = 'agreed_by.label_from_page is not a bool';
		}

		return $problems;
	}

	/**
	 * The problems of the tick-box state.
	 *
	 * @param mixed $tick_box The `tick_box` object.
	 * @return string[]
	 */
	private static function get_tick_box_problems( $tick_box ): array {
		$problems = self::get_key_problems( 'tick_box', $tick_box );
		if ( ! is_array( $tick_box ) ) {
			return $problems;
		}
		foreach ( self::KEYS['tick_box'] as $key ) {
			if ( array_key_exists( $key, $tick_box ) && ! is_bool( $tick_box[ $key ] ) ) {
				$problems[] = 'tick_box.' . $key . ' is not a bool';
			}
		}
		if ( ( $tick_box['shown'] ?? false ) === true && ( $tick_box['enabled'] ?? null ) === false ) {
			$problems[] = 'tick_box.shown is true while tick_box.enabled is false';
		}

		return $problems;
	}

	/**
	 * The problem of a GMT moment that is not `Y-m-d H:i:s`, as a list; empty when it is, or when
	 * it is null and may be.
	 *
	 * @param string $path     Field path.
	 * @param mixed  $value    Value.
	 * @param bool   $nullable Whether null is canonical.
	 * @return string[]
	 */
	private static function get_gmt_problems( string $path, $value, bool $nullable ): array {
		if ( null === $value && $nullable ) {
			return [];
		}
		if ( is_string( $value ) ) {
			$moment = DateTimeImmutable::createFromFormat( '!' . self::GMT_FORMAT, $value, new DateTimeZone( 'UTC' ) );
			if ( false !== $moment && $moment->format( self::GMT_FORMAT ) === $value ) {
				return [];
			}
		}

		return [ $path . ' is not a GMT moment in ' . self::GMT_FORMAT . ' form' ];
	}

	/**
	 * The problem of a value that is not a positive int, as a list; empty when it is, or when it
	 * is null and may be.
	 *
	 * @param string $path     Field path.
	 * @param mixed  $value    Value.
	 * @param bool   $nullable Whether null is canonical.
	 * @return string[]
	 */
	private static function get_positive_int_problems( string $path, $value, bool $nullable ): array {
		if ( ( null === $value && $nullable ) || ( is_int( $value ) && $value > 0 ) ) {
			return [];
		}

		return [ $path . ' is not a positive integer' ];
	}

	/**
	 * Whether a value is a decimal string: digits with an optional fraction and sign, as
	 * `wc_format_decimal()` writes them.
	 *
	 * @param mixed $value Value.
	 */
	private static function is_decimal( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^-?\d+(\.\d+)?$/', $value );
	}
}
