<?php
/** Lite lifecycle commands and the schedule they own. */
declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\StatusRegistry;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class SubscriptionLifecycle {
	const META = '_wcsl_lifecycle';
	const TIMER = 'woocommerce_subscriptions_lite_lifecycle_timer';

	public static function register(): void {
		foreach ( [ 'paused', 'suspended', 'past-due', 'payment-pending' ] as $status ) {
			StatusRegistry::register( StatusRegistry::KIND_CONTRACT, $status );
		}
		add_action( 'add_option_wcsl_retries_enabled', [ RenewalPolicy::class, 'retry_setting_changed' ], 10, 2 );
		add_action( 'update_option_wcsl_retries_enabled', [ RenewalPolicy::class, 'retry_setting_changed' ], 10, 2 );
		add_action( self::TIMER, [ self::class, 'timer' ], 10, 3 );
		add_action( 'woocommerce_subscriptions_lite_event', [ SubscriptionAccess::class, 'on_event' ], 10, 2 );
		add_action( 'woocommerce_subscriptions_lite_dispute', [ RenewalPolicy::class, 'dispute' ], 10, 2 );
		add_action( 'before_woocommerce_pay', [ RenewalPolicy::class, 'cancelled_payment_notice' ] );
		add_action( 'woocommerce_order_refunded', [ RenewalPolicy::class, 'refunded' ], 10, 2 );
		SubscriptionAccess::register();
	}

	public static function payments_in_current_term( int $id ): int {
		$term_offset = self::state( $id )['term_offset'] ?? 0;
		$paid = 0;
		$offset = 0;
		do {
			$cycles = Contracts::get_cycles( $id, 100, $offset );
			foreach ( $cycles as $cycle ) {
				if ( $cycle->get_count() > $term_offset && 'billed' === $cycle->get_status() ) {
					++$paid;
				}
			}
			$offset += count( $cycles );
		} while ( count( $cycles ) === 100 );
		return $paid;
	}

	public static function state( int $id ): array {
		$value = Contracts::get_meta( $id, self::META, true );
		return is_array( $value ) ? $value : [];
	}

	public static function save( ContractLock $lock, array $state ): void {
		Contracts::update_meta( $lock->get_contract_id(), Package::EXTENSION_SLUG, self::META, $state, null, $lock );
	}

	public static function change( ContractLock $lock, array $fields ): ContractView {
		return Contracts::update( $lock->get_contract_id(), [ 'extension_slug' => Package::EXTENSION_SLUG ] + $fields, $lock );
	}

	public static function event( ContractView $contract, string $type, array $payload = [], string $actor = 'system', ?int $user_id = null ): void {
		if ( 'system' !== $actor && null === $user_id ) {
			$user_id = 'customer' === $actor ? $contract->get_customer_id() : get_current_user_id();
		}
		$payload['actor'] = [ 'role' => $actor, 'user_id' => $user_id ];
		History::add_with_actor( $contract, $type, $payload );
	}

	public static function has_access( ContractView $contract ): bool {
		return Package::EXTENSION_SLUG === $contract->get_extension_slug() &&
			in_array( $contract->get_status(), [ 'active', 'payment-pending', 'pending-cancellation' ], true ) &&
			( ! $contract->get_end_gmt() || $contract->get_end_gmt() > gmdate( 'Y-m-d H:i:s' ) );
	}

	public static function available( ContractView $contract, bool $merchant = false ): array {
		if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug() ) {
			return [];
		}
		$id = $contract->get_id();
		$s = self::state( $id );
		$status = $contract->get_status();
		if ( in_array( $status, [ 'draft', 'expired', 'trash' ], true ) ) {
			return [];
		}
		if ( 'cancelled' === $status ) {
			return RenewalPolicy::can_reactivate( $contract, $merchant ) ? [ 'reactivate' ] : [];
		}
		if ( 'pending-cancellation' === $status ) {
			return array_merge( [ 'undo-cancel' ], $merchant ? [ 'cancel' ] : [] );
		}
		$actions = [ 'cancel' ];
		if ( ! empty( $s['cancel_pending'] ) ) {
			return $merchant ? [ 'cancel', 'undo-cancel' ] : [ 'undo-cancel' ];
		}
		if ( $merchant && ! in_array( $status, [ 'suspended', 'paused' ], true ) ) {
			$actions[] = 'suspend';
		}
		if ( 'paused' === $status || ( $merchant && 'suspended' === $status ) ) {
			$actions[] = 'resume';
			if ( $merchant && ! empty( $s['resume_at'] ) ) {
				$actions[] = 'skip';
			}
		}
		if ( $merchant && RenewalProcessor::can_reissue( $contract ) ) {
			$actions[] = 'reissue';
		}
		if ( 'active' !== $status || ! empty( $s['expire_at'] ) ) {
			return $actions;
		}
		if ( ! empty( $s['pause_at'] ) ) {
			$actions[] = 'undo-pause';
			if ( $merchant ) {
				$actions[] = 'skip';
			}
			return $actions;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$paid_until = self::paid_until( $contract, $s );
		$gap = $paid_until && $paid_until <= $now && $contract->get_next_payment_gmt() > $paid_until;
		if ( ! $merchant && ( ! empty( $s['stock_due'] ) || ! empty( $s['skip_until'] ) || $gap ) ) {
			return $actions;
		}
		if ( empty( $s['stock_due'] ) && ( $merchant || self::within_allowance( 'pause', $s ) ) ) {
			$actions[] = 'pause';
		}
		if ( $merchant || ( self::within_allowance( 'skip', $s ) && ! RenewalPolicy::has_digital_item( $contract ) ) ) {
			$actions[] = 'skip';
		}
		return $actions;
	}

	/** The paid boundary stays on the last billed cycle when a merchant postpones the next charge. */
	private static function paid_until( ContractView $c, array $state ): ?string {
		if ( ! empty( $state['stock_due'] ) ) {
			return null;
		}
		if ( ! empty( $state['paid_until'] ) || ! empty( $state['expire_at'] ) ) {
			return $state['paid_until'] ?? $state['expire_at'];
		}
		$head = Cycles::get_latest( $c->get_id() );
		return $head && 'billed' === $head->get_status() ? $head->get_ends_at_gmt() : null;
	}

	private static function within_allowance( string $action, array $state ): bool {
		if ( 'yes' !== get_option( "wcsl_{$action}_enabled", 'no' ) ) {
			return false;
		}
		if ( 'yes' !== get_option( "wcsl_{$action}_limit_enabled", 'no' ) ) {
			return true;
		}
		$unit = get_option( "wcsl_{$action}_unit", 'month' );
		$interval = max( 1, (int) get_option( "wcsl_{$action}_interval", 12 ) );
		$unit = in_array( $unit, [ 'day', 'week', 'month', 'year' ], true ) ? $unit : 'month';
		$start = strtotime( "-$interval $unit", time() );
		$count = 0;
		foreach ( $state[ $action . '_times' ] ?? [] as $time ) {
			if ( $time > $start ) {
				++$count;
			}
		}
		return $count < max( 1, (int) get_option( "wcsl_{$action}_limit", 'pause' === $action ? 1 : 2 ) );
	}

	/** Site controllers authenticate their actor before calling this method. */
	public static function act( int $id, string $action, array $args = [], bool $merchant = false ) {
		$lock = HeldLocks::get( $id );
		$acquired = null === $lock;
		if ( $acquired ) {
			$lock = HeldLocks::acquire( $id, 'lifecycle-action' );
			if ( ! $lock ) {
				return HeldLocks::get_conflict( $id ) ?? self::error();
			}
		}
		try {
			$contract = Contracts::get( $id );
			if ( ! $contract || ! in_array( $action, self::available( $contract, $merchant ), true ) ) {
				return self::error();
			}
			return self::apply( $contract, $lock, $action, $args, $merchant );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage() );
		} finally {
			if ( $acquired ) {
				HeldLocks::release( $lock );
			}
		}
	}

	private static function apply( ContractView $c, ContractLock $lock, string $action, array $args, bool $merchant ) {
		$id = $c->get_id();
		$s = self::state( $id );
		$actor = $merchant ? 'merchant' : 'customer';
		$now = gmdate( 'Y-m-d H:i:s' );
		$due = $s['stock_due'] ?? $c->get_next_payment_gmt();
		$immediate = $merchant && ! empty( $args['immediate'] );
		$fields = [];
		$details = [];
		switch ( $action ) {
			case 'pause':
				$start = $immediate ? $now : $due;
				$cycles = filter_var( $args['cycles'] ?? 1, FILTER_VALIDATE_INT );
				if ( ! $start || $cycles < 1 || ( ! $merchant && $cycles > max( 1, (int) get_option( 'wcsl_pause_max_cycles', 2 ) ) ) ) {
					return self::error( __( 'Choose a valid number of billing cycles.', 'woocommerce-subscriptions-lite' ) );
				}
				$end = $merchant && ! empty( $args['resume_gmt'] ) ? self::future( $args['resume_gmt'], $start ) : self::advance( $c, $start, $cycles );
				$s['resume_at'] = $end;
				$s['resume_reanchors'] = $immediate || ( $merchant && ! empty( $args['resume_gmt'] ) );
				$s['paid_until'] = $due;
				$details = [ 'starts_at' => $start, 'resume_at' => $end ];
				if ( $immediate ) {
					$s['stopped_at'] = $now;
					$s['pause_times'][] = time();
					$fields = [ 'status' => 'paused', 'next_payment_gmt' => null ];
					self::schedule( $id, 'resume_at', $end );
					$event = 'paused';
				} else {
					$s['pause_at'] = $start;
					self::schedule( $id, 'pause_at', $start );
					$event = 'pause-scheduled';
				}
				break;
			case 'undo-pause':
				unset( $s['pause_at'], $s['resume_at'] );
				$event = 'pause-undone';
				break;
			case 'skip':
				if ( $merchant && ! empty( $s['resume_at'] ) && ! $due ) {
					$due = $s['resume_at'];
				}
				if ( ! $due ) {
					return self::error();
				}
				$s['paid_until'] = self::paid_until( $c, $s ) ?? $due;
				$s['skip_until'] = self::advance( $c, $due, 1 );
				$s['skip_times'][] = time();
				unset( $s['stock_due'], $s['stock_products'], $s['stock_at'], $s['bank_due'] );
				if ( ! empty( $s['pause_at'] ) ) {
					$s['pause_at'] = $s['skip_until'];
					self::schedule( $id, 'pause_at', $s['pause_at'] );
				}
				if ( ! empty( $s['resume_at'] ) ) {
					$s['resume_at'] = self::advance( $c, $s['resume_at'], 1 );
					self::schedule( $id, 'resume_at', $s['resume_at'] );
					$details['resume_at'] = $s['resume_at'];
				}
				if ( 'active' === $c->get_status() ) {
					$fields['next_payment_gmt'] = $s['skip_until'];
				}
				$details['next_payment_gmt'] = $s['skip_until'];
				$event = 'skipped';
				break;
			case 'suspend':
				return self::suspend( $c, $lock, $actor );
			case 'resume':
				if ( $merchant && ! empty( $args['resume_gmt'] ) ) {
					$s['resume_at'] = self::future( $args['resume_gmt'], $now );
					$s['resume_reanchors'] = true;
					self::schedule( $id, 'resume_at', $s['resume_at'] );
					$details['resume_at'] = $s['resume_at'];
					$event = 'resume-scheduled';
					break;
				}
				return self::resume( $c, $lock, $now, $actor );
			case 'cancel':
				$pending = 'payment-pending' === $c->get_status();
				$paid = self::paid_until( $c, $s );
				if ( ! $immediate && $pending ) {
					$s['cancel_pending'] = true;
					$event = 'cancellation-scheduled';
					break;
				}
				if ( ! $immediate && $paid > $now && ( 'active' === $c->get_status() || ( $merchant && 'pending-cancellation' !== $c->get_status() ) ) ) {
					$s['cancel_at'] = $paid;
					$s['pre_cancel_date'] = $due;
					unset( $s['pause_at'], $s['resume_at'] );
					$fields = [ 'status' => 'pending-cancellation', 'next_payment_gmt' => null, 'end_gmt' => $paid ];
					self::schedule( $id, 'cancel_at', $paid );
					$event = 'cancellation-scheduled';
					$details['end_gmt'] = $paid;
					break;
				}
				return self::cancel( $c, $lock, $actor );
			case 'undo-cancel':
				if ( ! empty( $s['cancel_at'] ) ) {
					if ( $s['cancel_at'] <= $now ) {
						return self::error();
					}
					$fields = [ 'status' => 'active', 'end_gmt' => $s['expire_at'] ?? null, 'next_payment_gmt' => empty( $s['expire_at'] ) ? ( $s['pre_cancel_date'] ?? $s['cancel_at'] ) : null ];
				}
				unset( $s['cancel_at'], $s['pre_cancel_date'], $s['cancel_pending'] );
				$event = 'cancellation-undone';
				break;
			case 'reissue':
				$order = ( new RenewalProcessor() )->reissue( $c, $lock );
				if ( ! $order ) {
					return self::error();
				}
				unset( $s['retry_at'] );
				$event = 'renewal-reissued';
				$details = [ 'order_id' => $order->get_id() ];
				break;
			case 'reactivate':
				return RenewalPolicy::reactivate( $c, $lock, $actor, $args );
			default:
				return self::error();
		}
		self::save( $lock, $s );
		$updated = $fields ? self::change( $lock, $fields ) : $c;
		self::event( $updated, $event, $details, $actor );
		return $updated;
	}

	public static function cancel( ContractView $c, ContractLock $lock, string $actor, string $reason = '' ): ContractView {
		$cycle = Cycles::get_latest( $c->get_id() );
		if ( $cycle ) {
			Cancellation::cancel_unpaid_cycle( $cycle, $lock );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$scheduled = 'pending-cancellation' === $c->get_status();
		$s = self::state( $c->get_id() );
		$s = array_intersect_key( $s, array_flip( [ 'skip_times', 'pause_times', 'term_offset' ] ) );
		self::save( $lock, $s );
		$c = self::change( $lock, [ 'status' => 'cancelled', 'next_payment_gmt' => null, 'end_gmt' => $now ] );
		self::event( $c, 'cancelled', [ 'scheduled' => $scheduled, 'reason' => $reason ], $actor );
		return $c;
	}

	public static function suspend( ContractView $c, ContractLock $lock, string $actor, string $reason = '' ): ContractView {
		$s = self::state( $c->get_id() );
		$s['paid_until'] = $s['paid_until'] ?? $c->get_next_payment_gmt();
		$s['stopped_at'] = gmdate( 'Y-m-d H:i:s' );
		$s['prior_due'] = $c->get_next_payment_gmt();
		unset( $s['pause_at'], $s['resume_at'], $s['retry_at'], $s['stock_at'], $s['bank_due'], $s['cancel_pending'] );
		self::save( $lock, $s );
		$c = self::change( $lock, [ 'status' => 'suspended', 'next_payment_gmt' => null ] );
		self::event( $c, 'suspended', [ 'reason' => $reason ], $actor );
		return $c;
	}

	private static function resume( ContractView $c, ContractLock $lock, string $date, string $actor ): ContractView {
		$s = self::state( $c->get_id() );
		if ( 'system' !== $actor || ! empty( $s['resume_reanchors'] ) ) {
			BillingDay::store( $lock, (int) self::utc( $date )->setTimezone( wp_timezone() )->format( 'j' ) );
		}
		unset( $s['resume_reanchors'] );
		unset( $s['pause_at'], $s['resume_at'], $s['paid_until'], $s['stock_due'], $s['stock_at'], $s['skip_until'] );
		self::save( $lock, $s );
		$c = self::change( $lock, [ 'status' => 'active', 'next_payment_gmt' => $date ] );
		self::event( $c, 'resumed', [], $actor );
		$moment = self::utc( $date );
		( new RenewalProcessor() )->renew( $c, $moment, $moment, true, $lock, true );
		return Contracts::get( $c->get_id() );
	}

	public static function advance( ContractView $contract, string $from, int $count ): string {
		$terms = ContractTerms::get_billing_terms_for( $contract );
		if ( ! $terms || $count < 1 || $count > 1200 ) {
			throw new \InvalidArgumentException( __( 'The billing schedule is invalid.', 'woocommerce-subscriptions-lite' ) );
		}
		$moment = self::utc( $from );
		for ( $i = 0; $i < $count; ++$i ) {
			$period = $terms->get_period_to_bill( $moment, $moment )[1];
			$moment = $period->get_moment();
			if ( $period->get_reanchored_billing_day() ) {
				$terms = $terms->with_billing_day( $period->get_reanchored_billing_day() );
			}
		}
		return $moment->format( 'Y-m-d H:i:s' );
	}

	public static function utc( string $date ): DateTimeImmutable {
		return new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) );
	}

	private static function future( $input, string $after ): string {
		if ( ! is_string( $input ) ) {
			throw new \InvalidArgumentException( __( 'Choose a future date.', 'woocommerce-subscriptions-lite' ) );
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $input, new DateTimeZone( 'UTC' ) );
		if ( ! $date || $date->format( 'Y-m-d H:i:s' ) !== $input || $input <= $after ) {
			throw new \InvalidArgumentException( __( 'Choose a date after the start of this period.', 'woocommerce-subscriptions-lite' ) );
		}
		return $input;
	}

	public static function error( string $message = '' ): WP_Error {
		return new WP_Error( 'wcsl_action_unavailable', $message ?: __( 'This action is unavailable for this subscription.', 'woocommerce-subscriptions-lite' ), [ 'status' => 409 ] );
	}

	public static function schedule( int $id, string $key, string $date ): void {
		$args = [ $id, $key, $date ];
		if ( ! as_has_scheduled_action( self::TIMER, $args, Package::EXTENSION_SLUG ) ) {
			as_schedule_single_action( self::utc( $date )->getTimestamp(), self::TIMER, $args, Package::EXTENSION_SLUG );
		}
	}

	public static function timer( int $id, string $key, string $date ): void {
		$lock = HeldLocks::acquire( $id, 'lifecycle-timer' );
		if ( ! $lock ) {
			if ( HeldLocks::get_conflict( $id ) ) {
				as_schedule_single_action( time() + 60, self::TIMER, [ $id, $key, $date ], Package::EXTENSION_SLUG );
			}
			return;
		}
		try {
			self::run_timer( Contracts::get( $id ), $lock, $key, $date );
		} finally {
			HeldLocks::release( $lock );
		}
	}

	public static function run_timer( ContractView $c, ContractLock $lock, string $key, string $date ): void {
		$s = self::state( $c->get_id() );
		if ( ( $s[ $key ] ?? '' ) !== $date || $date > gmdate( 'Y-m-d H:i:s' ) ) {
			return;
		}
		switch ( $key ) {
			case 'cancel_at':
				if ( 'pending-cancellation' === $c->get_status() ) {
					self::cancel( $c, $lock, 'system' );
				}
				break;
			case 'pause_at':
				if ( 'active' === $c->get_status() ) {
					unset( $s['pause_at'] );
					$s['stopped_at'] = $date;
					$s['pause_times'][] = time();
					self::save( $lock, $s );
					self::schedule( $c->get_id(), 'resume_at', $s['resume_at'] );
					self::event( self::change( $lock, [ 'status' => 'paused', 'next_payment_gmt' => null ] ), 'paused', [ 'scheduled' => true, 'resume_at' => $s['resume_at'] ] );
				}
				break;
			case 'resume_at':
				if ( in_array( $c->get_status(), [ 'suspended', 'paused' ], true ) ) {
					self::resume( $c, $lock, $date, 'system' );
				}
				break;
			case 'expire_at':
				if ( 'pending-cancellation' === $c->get_status() ) {
					self::cancel( $c, $lock, 'system' );
				} elseif ( ! in_array( $c->get_status(), [ 'cancelled', 'expired' ], true ) ) {
					unset( $s['expire_at'] );
					self::save( $lock, $s );
					self::event( self::change( $lock, [ 'status' => 'expired', 'next_payment_gmt' => null, 'end_gmt' => $date ] ), 'expired' );
				}
				break;
			case 'retry_at':
				RenewalPolicy::retry( $c, $lock, $s );
				break;
		}
	}
}
