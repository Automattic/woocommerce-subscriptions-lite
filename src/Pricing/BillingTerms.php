<?php
/**
 * BillingTerms - Lite's reader of the billing payload it writes on its plans.
 *
 * The engine stores plan policies as opaque extension payloads; Lite owns the shape of
 * `billing_policy`:
 *   { period: day|week|month|year, interval: int, min_cycles: ?int, max_cycles: ?int,
 *     trial_duration: { length: int, unit: day|week|month|year } | null }
 * Counts are real integers, never numeric strings; a null or absent cycle bound means no limit.
 *
 * {@see self::validate()} is the write rule and reports every problem at once: the field
 * checks, then any key the payload or its trial does not define. Reads use the field checks
 * only: {@see self::is_billable()} is true when they pass, so a stored payload with an extra
 * key still reads its terms, and {@see self::from_policy()} returns terms only for a billable
 * payload. The storefront, the cart and checkout read the plan ({@see self::from_plan()}),
 * contract creation and renewal the saved terms. A missing payload reads as no terms (null).
 * Reads never throw.
 *
 * It also turns the cadence into dates: the first renewal of a new contract, the period a
 * renewal bills and the next due moment after it. Day and week steps are UTC instant
 * arithmetic. Month and year steps (a year is 12 months) are read in the store calendar
 * ({@see wp_timezone()}), keep the local time of day and land on the billing day, clamped to
 * the last day of a shorter month: billing day 31 runs 31 Jan, 28 Feb, 31 Mar, 30 Apr. Results
 * are in UTC. A due date within one day of its scheduled date (a store time zone or DST shift)
 * stays on the schedule. One further off (after the contract's cadence changed) re-anchors: the roll
 * keeps the due date's own day and returns it with the date ({@see BillingDate}) for the caller
 * to store.
 * Catch-up rule: a contract that comes back
 * due late (after a hold, an owner absence or a cron outage) bills one period - the one
 * containing now - and its next due moment is the end of that period, always in the future.
 * Periods follow the cadence from the due anchor, never from the previous cycle's end.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable billing terms.
 */
final class BillingTerms {

	private const PERIODS = [ 'day', 'week', 'month', 'year' ];

	private const FIELD = 'billing_policy';

	/**
	 * Keys the payload defines. The plans editor keeps the same list (`BILLING_KEYS` in
	 * `client/admin-react/plans/fields/builtins.js`): change both together.
	 */
	private const KEYS = [ 'period', 'interval', 'min_cycles', 'max_cycles', 'trial_duration' ];

	private const TRIAL_KEYS = [ 'length', 'unit' ];

	/**
	 * Bound on the forward roll, so a fine-grained cadence far behind cannot loop unboundedly.
	 */
	private const MAX_ROLLS = 1000;

	/**
	 * Largest interval or trial length: far beyond any real cadence, and it keeps a step of
	 * 1000 years inside four-digit years and integer month arithmetic.
	 */
	private const MAX_COUNT = 1000;

	/**
	 * Billing period.
	 *
	 * @var string
	 */
	private $period;

	/**
	 * Periods per billing cycle.
	 *
	 * @var int
	 */
	private $interval;

	/**
	 * Maximum billing cycles, or null when open-ended.
	 *
	 * @var int|null
	 */
	private $max_cycles;

	/**
	 * Free trial, or null.
	 *
	 * @var array{length: int, unit: string}|null
	 */
	private $trial_duration;

	/**
	 * Day of the month (1-31) month and year steps keep, or null to keep the day of the moment
	 * each roll starts from.
	 *
	 * @var int|null
	 */
	private $billing_day;

	/**
	 * Build from parsed values; use {@see self::from_policy()}.
	 *
	 * @param string                                $period         Billing period.
	 * @param int                                   $interval       Periods per cycle.
	 * @param int|null                              $max_cycles     Maximum cycles.
	 * @param array{length: int, unit: string}|null $trial_duration Free trial.
	 */
	private function __construct( string $period, int $interval, ?int $max_cycles, ?array $trial_duration ) {
		$this->period         = $period;
		$this->interval       = $interval;
		$this->max_cycles     = $max_cycles;
		$this->trial_duration = $trial_duration;
		$this->billing_day    = null;
	}

	/**
	 * A copy of these terms whose month and year steps land on `$billing_day`, clamped to the
	 * last day of a shorter month.
	 *
	 * @param int $billing_day Day of the month, 1-31.
	 * @throws InvalidArgumentException When the day is outside 1-31.
	 */
	public function with_billing_day( int $billing_day ): self {
		if ( $billing_day < 1 || $billing_day > 31 ) {
			throw new InvalidArgumentException( sprintf( 'The billing day must be between 1 and 31, %d given.', $billing_day ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an integer, not output.
		}

		$terms              = clone $this;
		$terms->billing_day = $billing_day;

		return $terms;
	}

	/**
	 * The billing day a contract starting at `$start` keeps, in the store calendar: the day of
	 * the start, or of the trial end for a trial in days or weeks. A trial in months or years
	 * keeps the start's day (31 Jan with a 1 month trial renews 28 Feb, then 31 Mar).
	 *
	 * @param DateTimeImmutable $start Contract start.
	 */
	public function get_billing_day_from( DateTimeImmutable $start ): int {
		$trial = $this->trial_duration;
		if ( null !== $trial && in_array( $trial['unit'], [ 'day', 'week' ], true ) ) {
			return self::get_store_day( self::add_instant( $start, $trial['length'], $trial['unit'] ) );
		}

		return self::get_store_day( $start );
	}

	/**
	 * Terms from a plan's `billing_policy`; null when there is no plan or it is absent or not billable
	 * (see {@see self::is_billable()}).
	 *
	 * @param PlanView|null $plan Plan.
	 */
	public static function from_plan( ?PlanView $plan ): ?self {
		return null === $plan ? null : self::from_policy( $plan->get_billing_policy() );
	}

	/**
	 * Terms from a `billing_policy` payload; null when it is absent or not billable
	 * (see {@see self::is_billable()}).
	 *
	 * @param array<string, mixed>|null $policy Billing payload.
	 */
	public static function from_policy( ?array $policy ): ?self {
		if ( null === $policy || ! self::is_billable( $policy ) ) {
			return null;
		}

		$trial = $policy['trial_duration'] ?? null;

		return new self(
			$policy['period'],
			$policy['interval'],
			$policy['max_cycles'] ?? null,
			is_array( $trial ) ? [
				'length' => $trial['length'],
				'unit'   => $trial['unit'],
			] : null
		);
	}

	/**
	 * Whether a `billing_policy` payload can be billed: the fields billing uses pass their
	 * checks. Keys the shape does not define are not read, so they do not count here.
	 *
	 * @param array<string, mixed>|null $policy Billing payload.
	 */
	public static function is_billable( ?array $policy ): bool {
		$errors = new WP_Error();
		self::validate_fields( $errors, $policy );

		return ! $errors->has_errors();
	}

	/**
	 * Write check of a `billing_policy` payload, every problem at once: field checks in field
	 * order, then keys the shape does not define. Each error carries a validation error code, a
	 * translated field-free message and `field` (dot path, such as
	 * `billing_policy.trial_duration.unit`) / `params` data.
	 *
	 * @param array<string, mixed>|null $policy Billing payload.
	 * @return WP_Error Validation errors; none when valid.
	 */
	public static function validate( ?array $policy ): WP_Error {
		$errors = new WP_Error();
		self::validate_fields( $errors, $policy );
		if ( null === $policy ) {
			return $errors;
		}

		$trial = $policy['trial_duration'] ?? null;
		if ( ValidationErrors::is_json_object( $trial ) ) {
			ValidationErrors::validate_additional_properties( $errors, self::FIELD . '.trial_duration', $trial, self::TRIAL_KEYS );
		}
		ValidationErrors::validate_additional_properties( $errors, self::FIELD, $policy, self::KEYS );

		return $errors;
	}

	/**
	 * Add the errors of the fields billing uses, in field order; a missing payload is `required`.
	 *
	 * @param WP_Error                  $errors Error collector.
	 * @param array<string, mixed>|null $policy Billing payload.
	 */
	private static function validate_fields( WP_Error $errors, ?array $policy ): void {
		if ( null === $policy ) {
			ValidationErrors::add_required( $errors, self::FIELD );
			return;
		}

		self::validate_unit( $errors, $policy, 'period', self::FIELD . '.period' );
		self::validate_count( $errors, $policy, 'interval', self::FIELD . '.interval' );
		self::validate_cycle_bounds( $errors, $policy );

		$trial = $policy['trial_duration'] ?? null;
		if ( null === $trial ) {
			return;
		}
		if ( ! ValidationErrors::is_json_object( $trial ) ) {
			ValidationErrors::add_not_object_or_null( $errors, self::FIELD . '.trial_duration' );
			return;
		}

		self::validate_count( $errors, $trial, 'length', self::FIELD . '.trial_duration.length' );
		self::validate_unit( $errors, $trial, 'unit', self::FIELD . '.trial_duration.unit' );
	}

	/**
	 * Add the error of a unit field (period, trial unit): required, a string, one of {@see self::PERIODS}.
	 *
	 * @param WP_Error                $errors Error collector.
	 * @param array<array-key, mixed> $data   Payload holding the field.
	 * @param string                  $key    Key in `$data`.
	 * @param string                  $field  Field path.
	 */
	private static function validate_unit( WP_Error $errors, array $data, string $key, string $field ): void {
		if ( ! array_key_exists( $key, $data ) ) {
			ValidationErrors::add_required( $errors, $field );
		} elseif ( ! is_string( $data[ $key ] ) ) {
			ValidationErrors::add_not_string( $errors, $field );
		} elseif ( ! in_array( $data[ $key ], self::PERIODS, true ) ) {
			ValidationErrors::add_not_in_enum( $errors, $field, self::PERIODS );
		}
	}

	/**
	 * Add the error of a count field (interval, trial length): required, a real integer, from 1
	 * to {@see self::MAX_COUNT}.
	 *
	 * @param WP_Error                $errors Error collector.
	 * @param array<array-key, mixed> $data   Payload holding the field.
	 * @param string                  $key    Key in `$data`.
	 * @param string                  $field  Field path.
	 */
	private static function validate_count( WP_Error $errors, array $data, string $key, string $field ): void {
		if ( ! array_key_exists( $key, $data ) ) {
			ValidationErrors::add_required( $errors, $field );
		} elseif ( ! is_int( $data[ $key ] ) ) {
			ValidationErrors::add_not_integer( $errors, $field );
		} elseif ( $data[ $key ] < 1 ) {
			ValidationErrors::add_below_minimum( $errors, $field, 1 );
		} elseif ( $data[ $key ] > self::MAX_COUNT ) {
			ValidationErrors::add_above_maximum( $errors, $field, self::MAX_COUNT );
		}
	}

	/**
	 * Add the cycle bound errors: each bound's own, then `min_cycles` above `max_cycles` only
	 * when both are set and passed their own checks.
	 *
	 * @param WP_Error             $errors Error collector.
	 * @param array<string, mixed> $policy Billing payload.
	 */
	private static function validate_cycle_bounds( WP_Error $errors, array $policy ): void {
		$min_field = self::FIELD . '.min_cycles';
		$min       = $policy['min_cycles'] ?? null;
		$min_ok    = true;
		if ( null !== $min && ! is_int( $min ) ) {
			ValidationErrors::add_not_integer( $errors, $min_field );
			$min_ok = false;
		} elseif ( null !== $min && $min < 0 ) {
			ValidationErrors::add_below_minimum( $errors, $min_field, 0 );
			$min_ok = false;
		}

		$max_field = self::FIELD . '.max_cycles';
		$max       = $policy['max_cycles'] ?? null;
		$max_ok    = true;
		if ( null !== $max && ! is_int( $max ) ) {
			ValidationErrors::add_not_integer( $errors, $max_field );
			$max_ok = false;
		} elseif ( null !== $max && $max < 1 ) {
			ValidationErrors::add(
				$errors,
				ValidationErrorCode::OUT_OF_BOUNDS,
				$max_field,
				__( 'Must be a positive integer, or empty for no limit.', 'woocommerce-subscriptions-lite' ),
				[ 'min' => 1 ]
			);
			$max_ok = false;
		}

		if ( $min_ok && $max_ok && null !== $min && null !== $max && $min > $max ) {
			ValidationErrors::add_above_maximum( $errors, $min_field, $max );
		}
	}

	/**
	 * The first renewal of a contract starting at `$start` (UTC): the end of the trial when the
	 * terms have one, else one cadence after the start, on {@see self::get_billing_day_from()}.
	 *
	 * @param DateTimeImmutable $start Contract start.
	 */
	public function get_first_renewal_from( DateTimeImmutable $start ): DateTimeImmutable {
		$billing_day = $this->get_billing_day_from( $start );
		$trial       = $this->trial_duration;
		if ( null === $trial ) {
			return $this->get_next_renewal_from( $start, $billing_day );
		}

		return self::add( $start, $trial['length'], $trial['unit'], $billing_day );
	}

	/**
	 * One cadence after `$anchor`, in UTC. A month or year step lands on `$billing_day`, clamped
	 * to the last day of a shorter month.
	 *
	 * @param DateTimeImmutable $anchor      The moment to add the cadence to.
	 * @param int               $billing_day Day of the month month and year steps keep.
	 */
	private function get_next_renewal_from( DateTimeImmutable $anchor, int $billing_day ): DateTimeImmutable {
		return self::add( $anchor, $this->interval, $this->period, $billing_day );
	}

	/**
	 * Where a roll from `$from` counts its steps from, and the billing day it keeps. Within one
	 * day of its scheduled date (the billing day clamped to the previous, same or next month,
	 * whichever is nearest) `$from` is on schedule: steps count from that scheduled date on the
	 * terms' day. Further off it re-anchors on its own store day. Day and week cadences and terms
	 * without a day step from `$from` itself. A path that sets a renewal date on purpose stores
	 * its day with {@see BillingDay::store()} first, or a one-day move is snapped back here.
	 *
	 * @param DateTimeImmutable $from The moment the roll starts from.
	 * @return array{0: DateTimeImmutable, 1: int} The moment steps count from, and the billing day.
	 */
	private function get_roll_origin( DateTimeImmutable $from ): array {
		if ( null === $this->billing_day || ! $this->has_month_steps() ) {
			return [ $from, $this->billing_day ?? self::get_store_day( $from ) ];
		}

		$local          = $from->setTimezone( wp_timezone() );
		$from_date      = self::get_month_date( $local, 0, (int) $local->format( 'j' ) );
		$nearest_months = 0;
		$nearest_gap    = PHP_INT_MAX;
		foreach ( [ -1, 0, 1 ] as $months ) {
			$gap = (int) $from_date->diff( self::get_month_date( $local, $months, $this->billing_day ) )->days;
			if ( $gap < $nearest_gap ) {
				$nearest_months = $months;
				$nearest_gap    = $gap;
			}
		}

		// Calendar days, not 24 hours: a zone or DST shift moves the store date by one day
		// whatever the hours, and a day across a DST change is 23 or 25 hours long.
		if ( $nearest_gap <= 1 ) {
			return [ self::add_months( $from, $nearest_months, $this->billing_day ), $this->billing_day ];
		}

		return [ $from, self::get_store_day( $from ) ];
	}

	/**
	 * Whether the cadence steps in months (a month or year period).
	 */
	private function has_month_steps(): bool {
		return in_array( $this->period, [ 'month', 'year' ], true );
	}

	/**
	 * `$moment` with the billing day the roll kept, reported as a re-anchor when the terms carry
	 * a different day and the cadence steps in months.
	 *
	 * @param DateTimeImmutable $moment      The date rolled to.
	 * @param int               $billing_day The billing day the roll kept.
	 */
	private function to_billing_date( DateTimeImmutable $moment, int $billing_day ): BillingDate {
		if ( null === $this->billing_day || ! $this->has_month_steps() || $billing_day === $this->billing_day ) {
			return new BillingDate( $moment, null );
		}

		return new BillingDate( $moment, $billing_day, $this->billing_day );
	}

	/**
	 * `$from` plus `$length` units, in UTC: days and weeks as instant arithmetic, months and
	 * years (12 months each) in the store calendar on `$billing_day`.
	 *
	 * @param DateTimeImmutable $from        The moment to add to.
	 * @param int               $length      Number of units.
	 * @param string            $unit        day, week, month or year.
	 * @param int               $billing_day Day of the month month and year steps keep.
	 */
	private static function add( DateTimeImmutable $from, int $length, string $unit, int $billing_day ): DateTimeImmutable {
		if ( 'month' === $unit ) {
			return self::add_months( $from, $length, $billing_day );
		}
		if ( 'year' === $unit ) {
			return self::add_months( $from, 12 * $length, $billing_day );
		}

		return self::add_instant( $from, $length, $unit );
	}

	/**
	 * `$from` plus `$length` days or weeks, as UTC instant arithmetic.
	 *
	 * @param DateTimeImmutable $from   The moment to add to.
	 * @param int               $length Number of units.
	 * @param string            $unit   day or week.
	 */
	private static function add_instant( DateTimeImmutable $from, int $length, string $unit ): DateTimeImmutable {
		return $from->setTimezone( new DateTimeZone( 'UTC' ) )->modify( sprintf( '+%d %s', $length, $unit ) );
	}

	/**
	 * `$from` plus `$months` in the store calendar, on `$billing_day` or the target month's last
	 * day when it is shorter, at the same local time of day; returned in UTC. Custom because PHP's
	 * `+N month` overflows a short month (31 Jan + 1 month = 3 Mar) and neither WordPress nor
	 * WooCommerce has a clamped month helper.
	 *
	 * @param DateTimeImmutable $from        The moment to add to.
	 * @param int               $months      Number of months.
	 * @param int               $billing_day Day of the month to land on, 1-31.
	 */
	private static function add_months( DateTimeImmutable $from, int $months, int $billing_day ): DateTimeImmutable {
		$local  = $from->setTimezone( wp_timezone() );
		$date   = self::get_month_date( $local, $months, $billing_day );
		$target = $local->setDate( (int) $date->format( 'Y' ), (int) $date->format( 'n' ), (int) $date->format( 'j' ) );

		return $target->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The calendar date `$months` after `$local`'s, on `$billing_day` or the target month's last
	 * day when it is shorter, as midnight UTC: a date without a time of day, so a DST gap in the
	 * store time zone cannot move it to the next day.
	 *
	 * @param DateTimeImmutable $local       A moment in the store time zone.
	 * @param int               $months      Number of months.
	 * @param int               $billing_day Day of the month to land on, 1-31.
	 */
	private static function get_month_date( DateTimeImmutable $local, int $months, int $billing_day ): DateTimeImmutable {
		$index = (int) $local->format( 'Y' ) * 12 + (int) $local->format( 'n' ) - 1 + $months;
		$year  = intdiv( $index, 12 );
		$month = $index % 12 + 1;
		$first = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new DateTimeZone( 'UTC' ) );

		return $first->setDate( $year, $month, min( $billing_day, (int) $first->format( 't' ) ) );
	}

	/**
	 * The day of the month of `$moment` in the store calendar.
	 *
	 * @param DateTimeImmutable $moment The moment.
	 */
	private static function get_store_day( DateTimeImmutable $moment ): int {
		return (int) $moment->setTimezone( wp_timezone() )->format( 'j' );
	}

	/**
	 * The period to bill: it starts at `$anchor` rolled forward by whole cadences while the
	 * following boundary is not after `$now`, so it contains `$now` (or starts at a future
	 * anchor). Month and year steps count from and keep the billing day of
	 * {@see self::get_roll_origin()}; the period still starts at the due moment. When the roll
	 * cap runs out the period starts at `$now`, on now's own day (logged).
	 *
	 * @param DateTimeImmutable $anchor The due moment the renewal was anchored on.
	 * @param DateTimeImmutable $now    The current moment.
	 * @return array{0: DateTimeImmutable, 1: BillingDate} Period start (UTC), and its end with the
	 *                                                     billing day it re-anchored to, if any.
	 */
	public function get_period_to_bill( DateTimeImmutable $anchor, DateTimeImmutable $now ): array {
		$utc   = new DateTimeZone( 'UTC' );
		$start = $anchor->setTimezone( $utc );
		$now   = $now->setTimezone( $utc );

		[ $origin, $billing_day ] = $this->get_roll_origin( $start );
		$end                      = $this->get_next_renewal_from( $origin, $billing_day );

		$rolls_left = self::MAX_ROLLS;
		while ( $end <= $now && $rolls_left-- > 0 ) {
			$start = $end;
			$end   = $this->get_next_renewal_from( $start, $billing_day );
		}

		if ( $end <= $now ) {
			self::log_cap( 'get_period_to_bill', $anchor );
			$start       = $now;
			$billing_day = self::get_store_day( $now );
			$end         = $this->get_next_renewal_from( $start, $billing_day );
		}

		return [ $start, $this->to_billing_date( $end, $billing_day ) ];
	}

	/**
	 * The next due moment from `$from`: kept when it is after `$now`, else rolled forward by
	 * whole cadences until it is. Month and year steps count from and keep the billing day of
	 * {@see self::get_roll_origin()}, so a kept `$from` off the schedule re-anchors too.
	 * When the roll cap runs out it is one cadence after `$now`, on now's own day (logged).
	 *
	 * @param DateTimeImmutable $from The moment to start from (typically a period end).
	 * @param DateTimeImmutable $now  The current moment.
	 * @return BillingDate The next due moment (UTC), with the billing day it re-anchored to, if any.
	 */
	public function get_next_due_after( DateTimeImmutable $from, DateTimeImmutable $now ): BillingDate {
		$utc  = new DateTimeZone( 'UTC' );
		$next = $from->setTimezone( $utc );
		$now  = $now->setTimezone( $utc );

		[ $origin, $billing_day ] = $this->get_roll_origin( $next );

		$rolls_left = self::MAX_ROLLS;
		while ( $next <= $now && $rolls_left-- > 0 ) {
			$next   = $this->get_next_renewal_from( $origin, $billing_day );
			$origin = $next;
		}

		if ( $next <= $now ) {
			self::log_cap( 'get_next_due_after', $from );
			$billing_day = self::get_store_day( $now );
			$next        = $this->get_next_renewal_from( $now, $billing_day );
		}

		return $this->to_billing_date( $next, $billing_day );
	}

	/**
	 * Log a roll that ran out of the cap; the caller restarts the cadence from now.
	 *
	 * @param string            $method The method that hit the cap.
	 * @param DateTimeImmutable $from   The moment it rolled from.
	 */
	private static function log_cap( string $method, DateTimeImmutable $from ): void {
		wc_get_logger()->warning(
			sprintf( 'BillingTerms::%s(): rolling forward from %s exhausted the roll cap; restarted from now, one cadence ahead.', $method, $from->format( 'Y-m-d H:i:s' ) ),
			[ 'source' => Package::EXTENSION_SLUG ]
		);
	}

	/**
	 * Billing period (day / week / month / year).
	 */
	public function get_period(): string {
		return $this->period;
	}

	/**
	 * Periods per billing cycle.
	 */
	public function get_interval(): int {
		return $this->interval;
	}

	/**
	 * Maximum billing cycles, or null when open-ended.
	 */
	public function get_max_cycles(): ?int {
		return $this->max_cycles;
	}

	/**
	 * Free trial (`length` + `unit`), or null.
	 *
	 * @return array{length: int, unit: string}|null
	 */
	public function get_trial_duration(): ?array {
		return $this->trial_duration;
	}
}
