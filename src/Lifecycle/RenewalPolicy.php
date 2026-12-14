<?php
/** Product decisions made before charging and after collecting a renewal. */
declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Payments;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use DateTimeImmutable;
use WC_Order;

defined( 'ABSPATH' ) || exit;

final class RenewalPolicy {
	/** Shared-stock variations consume the same inventory pool. */
	private static function shortages( ContractView $c ): array {
		$requested = [];
		$shortages = [];
		$terms = ContractTerms::get_snapshot_for( $c );
		$pricing = $terms ? $terms->get_pricing_terms() : null;
		$calculator = $pricing ? new \Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator( $pricing ) : null;
		$head = Cycles::get_latest( $c->get_id() );
		foreach ( $c->get_items() ?? [] as $item ) {
			$p = wc_get_product( $item['variation_id'] ?: $item['product_id'] );
			if ( ! $p || ! $p->managing_stock() || $p->backorders_allowed() ) {
				continue;
			}
			$id = $p->get_stock_managed_by_id();
			$quantity = (float) $item['quantity'];
			$bonus = $calculator && $head ? $calculator->bonus_quantity( $quantity, $head->get_count() + 1 ) : 0;
			$requested[ $id ] = ( $requested[ $id ] ?? 0 ) + $quantity + $bonus;
			if ( (float) $p->get_stock_quantity() < $requested[ $id ] ) {
				$shortages[ $id ] = $id;
			}
		}
		return array_values( $shortages );
	}

	public static function has_digital_item( ContractView $c ): bool {
		foreach ( $c->get_items() ?? [] as $item ) {
			$p = wc_get_product( $item['variation_id'] ?: $item['product_id'] );
			if ( $p && ( $p->is_virtual() || $p->is_downloadable() ) ) {
				return true;
			}
		}
		return false;
	}

	private static function usable_token( ContractView $c, int $token_id ) {
		$token = $token_id ? \WC_Payment_Tokens::get( $token_id ) : null;
		if ( ! $token || $token->get_user_id() !== $c->get_customer_id() ) {
			return null;
		}
		$gateway = WC()->payment_gateways()->payment_gateways()[ $token->get_gateway_id() ] ?? null;
		return $gateway && 'yes' === $gateway->enabled && RenewalGateways::can_charge_renewals( $token->get_gateway_id() ) ? $token : null;
	}

	public static function can_reactivate( ContractView $c, bool $merchant ): bool {
		if ( $merchant && ! self::usable_token( $c, (int) $c->get_payment_token_id() ) ) {
			return false;
		}
		if ( ( ! $merchant && (float) $c->get_billing_total() <= 0 ) || ! RenewalGateways::has_enabled_renewal_gateway() || Contracts::get_meta( $c->get_id(), '_wcsl_trash', true ) ) {
			return false;
		}
		$c = $c->get_items() === null ? Contracts::get( $c->get_id() ) : $c;
		foreach ( $c->get_items() ?? [] as $item ) {
			$product = wc_get_product( $item['variation_id'] ?: $item['product_id'] );
			if ( ! $product || 'publish' !== $product->get_status() || ( $product->get_parent_id() && 'publish' !== get_post_status( $product->get_parent_id() ) ) ) {
				return false;
			}
		}
		return ! self::shortages( $c );
	}

	public static function is_bank_debit( ContractView $c ): bool {
		return (bool) apply_filters( 'woocommerce_subscriptions_lite_is_bank_debit', false, $c );
	}

	/** Return the period to bill, or null when the renewal must wait. */
	public static function before_renew( ContractView $c, DateTimeImmutable $anchor, DateTimeImmutable $now, bool $manual, ContractLock $lock, CycleView $head, ?int $length ): ?DateTimeImmutable {
		$s = SubscriptionLifecycle::state( $c->get_id() );
		if ( ! empty( $s['expire_at'] ) ) {
			SubscriptionLifecycle::run_timer( $c, $lock, 'expire_at', $s['expire_at'] );
			return null;
		}
		// A missing expiry marker is not permission to collect another payment.
		if ( self::term_paid( $c, $head, $length ) ) {
			self::schedule_expiry( $c, $lock, $c->get_end_gmt() ?? $head->get_ends_at_gmt() );
			return null;
		}
		if ( ! empty( $s['pause_at'] ) && $s['pause_at'] <= $now->format( 'Y-m-d H:i:s' ) ) {
			SubscriptionLifecycle::run_timer( $c, $lock, 'pause_at', $s['pause_at'] );
			return null;
		}
		if ( 'active' !== $c->get_status() ) {
			return $manual && 'past-due' === $c->get_status() ? $anchor : null;
		}
		$shortages = self::shortages( $c );
		if ( $shortages && ! $manual && empty( $s['oversell'] ) ) {
			$first = empty( $s['stock_due'] );
			$s['stock_due'] = $s['stock_due'] ?? $anchor->format( 'Y-m-d H:i:s' );
			$s['stock_products'] = $shortages;
			$s['stock_at'] = $now->modify( '+1 day' )->format( 'Y-m-d H:i:s' );
			unset( $s['bank_due'] );
			SubscriptionLifecycle::save( $lock, $s );
			$c = SubscriptionLifecycle::change( $lock, [ 'next_payment_gmt' => $s['stock_at'] ] );
			if ( $first ) {
				SubscriptionLifecycle::event( $c, 'stock-delayed', [ 'product_ids' => $shortages, 'due_at' => $s['stock_due'] ] );
			}
			return null;
		}
		if ( ! empty( $s['stock_due'] ) ) {
			if ( self::is_bank_debit( $c ) && 'yes' === get_option( 'wcsl_bank_notice', 'no' ) ) {
				if ( empty( $s['bank_due'] ) ) {
					$days = max( 1, (int) get_option( 'wcsl_bank_days', 14 ) );
					$s['bank_due'] = $now->modify( "+$days days" )->format( 'Y-m-d H:i:s' );
					$s['oversell'] = $manual && ! empty( $shortages );
					SubscriptionLifecycle::save( $lock, $s );
					$c = SubscriptionLifecycle::change( $lock, [ 'next_payment_gmt' => $s['bank_due'] ] );
					SubscriptionLifecycle::event( $c, 'stock-restored', [ 'next_payment_gmt' => $s['bank_due'] ] );
					return null;
				}
				if ( $now < SubscriptionLifecycle::utc( $s['bank_due'] ) ) {
					return null;
				}
			}
			$anchor = $now;
			\Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay::store( $lock, (int) $now->setTimezone( wp_timezone() )->format( 'j' ) );
			unset( $s['stock_due'], $s['stock_products'], $s['stock_at'], $s['bank_due'], $s['oversell'] );
			SubscriptionLifecycle::save( $lock, $s );
		}
		return $anchor;
	}

	public static function failed( ContractView $c, ContractLock $lock, CycleView $cycle, string $reason = Hold::REASON_RENEWAL_FAILED, array $fields = [] ): void {
		HoldAnchor::clear( $lock );
		$s = SubscriptionLifecycle::state( $c->get_id() );
		if ( ! empty( $s['cancel_pending'] ) ) {
			SubscriptionLifecycle::cancel( $c, $lock, 'system' );
			return;
		}
		$order_id = (int) $cycle->get_order_id();
		$order = $order_id ? wc_get_order( $order_id ) : false;
		$first = 'past-due' !== $c->get_status();
		if ( $first ) {
			$s['retry_remaining'] = max( 1, min( 5, (int) get_option( 'wcsl_retry_attempts', 3 ) ) );
			$s['retry_generation'] = (int) get_option( 'wcsl_retry_generation', 0 );
			$s['retry_gap_days'] = max( 1, (int) get_option( 'wcsl_retry_days', 1 ) );
			$s['retry_final'] = get_option( 'wcsl_retry_final', 'past-due' );
		}
		$approval = $order && 'authentication_required' === $order->get_meta( '_wcsl_payment_outcome' );
		$s['approval_required'] = $approval;
		$retry = $order && $order->has_status( 'failed' ) && 'yes' === get_option( 'wcsl_retries_enabled', 'yes' ) && ! empty( $s['retry_remaining'] );
		if ( $retry ) {
			$days = (int) $s['retry_gap_days'] * ( $approval ? $s['retry_remaining'] : 1 );
			$s['retry_at'] = gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
			SubscriptionLifecycle::schedule( $c->get_id(), 'retry_at', $s['retry_at'] );
		} else {
			unset( $s['retry_at'] );
		}
		SubscriptionLifecycle::save( $lock, $s );
		$c = SubscriptionLifecycle::change( $lock, [ 'status' => 'past-due', 'next_payment_gmt' => null, 'last_attempt_gmt' => $fields['last_attempt_gmt'] ?? gmdate( 'Y-m-d H:i:s' ) ] );
		if ( $first ) {
			SubscriptionLifecycle::event( $c, 'past-due', [ 'order_id' => $order_id, 'cycle_id' => $cycle->get_id(), 'reason' => $reason, 'approval_required' => $approval ] );
		} elseif ( ! $retry && empty( $s['retry_remaining'] ) && empty( $s['exhausted'] ) ) {
			self::exhaust( $c, $lock, $s, $order_id );
		}
	}

	private static function exhaust( ContractView $c, ContractLock $lock, array $s, int $order_id ): void {
		$s['exhausted'] = true;
		unset( $s['retry_at'] );
		SubscriptionLifecycle::save( $lock, $s );
		if ( 'cancelled' === $s['retry_final'] ) {
			$c = SubscriptionLifecycle::cancel( $c, $lock, 'system', 'retry-exhausted' );
		}
		SubscriptionLifecycle::event( $c, 'retry-exhausted', [ 'order_id' => $order_id, 'final' => $s['retry_final'] ] );
	}

	public static function retry_setting_changed( $old_value, $new_value ): void {
		if ( 'no' === $new_value && 'no' !== $old_value ) {
			// A later switch back on starts new sequences only.
			update_option( 'wcsl_retry_generation', (int) get_option( 'wcsl_retry_generation', 0 ) + 1, false );
		}
	}

	public static function retry( ContractView $c, ContractLock $lock, array $s ): void {
		unset( $s['retry_at'] );
		SubscriptionLifecycle::save( $lock, $s );
		if ( 'past-due' !== $c->get_status() || 'yes' !== get_option( 'wcsl_retries_enabled', 'yes' ) || (int) ( $s['retry_generation'] ?? 0 ) !== (int) get_option( 'wcsl_retry_generation', 0 ) ) {
			return;
		}
		$cycle = Cycles::get_latest( $c->get_id() );
		$order = $cycle ? Cycles::get_payable_order( $cycle ) : null;
		if ( ! $order ) {
			return;
		}
		if ( ! empty( $s['approval_required'] ) ) {
			self::exhaust( $c, $lock, $s, $order->get_id() );
			return;
		}
		--$s['retry_remaining'];
		$order->update_meta_data( '_wcsl_automatic_retry', 'yes' );
		$order->save_meta_data();
		SubscriptionLifecycle::save( $lock, $s );
		( new RenewalProcessor() )->renew_now( $c->get_id() );
	}

	public static function paid( ContractView $c, CycleView $cycle, WC_Order $order, ContractLock $lock ): void {
		if ( ! in_array( $c->get_status(), [ 'active', 'pending-cancellation' ], true ) ) {
			return;
		}
		$id = $c->get_id();
		$s = SubscriptionLifecycle::state( $id );
		unset( $s['retry_at'], $s['retry_remaining'], $s['retry_final'], $s['approval_required'], $s['exhausted'], $s['paid_until'], $s['skip_until'] );
		if ( ! empty( $s['reactivation_order'] ) && (int) $s['reactivation_order'] === $order->get_id() ) {
			$s['term_offset'] = $cycle->get_count() - 1;
			$actor = $s['reactivation_actor'];
			$user_id = $s['reactivation_user_id'] ?? null;
			$agreement = $s['reactivation_agreement'] ?? '';
			if ( 'customer' === $actor && ! empty( $s['reactivation_consent'] ) ) {
				History::add_with_actor( $c, 'agreement', [
					'actor' => [ 'role' => 'customer', 'user_id' => $c->get_customer_id() ],
					'agreement' => $s['reactivation_consent'],
					'order_id' => $order->get_id(),
				] );
			}
			unset( $s['reactivation_order'], $s['reactivation_actor'], $s['reactivation_user_id'], $s['reactivation_agreement'], $s['reactivation_consent'] );
			SubscriptionLifecycle::event( $c, 'reactivated', [ 'order_id' => $order->get_id(), 'agreement' => $agreement ], $actor, $user_id );
		}
		SubscriptionLifecycle::save( $lock, $s );
		if ( ! empty( $s['cancel_pending'] ) ) {
			unset( $s['cancel_pending'] );
			$s['cancel_at'] = $c->get_next_payment_gmt();
			$s['pre_cancel_date'] = $s['cancel_at'];
			SubscriptionLifecycle::save( $lock, $s );
			SubscriptionLifecycle::schedule( $id, 'cancel_at', $s['cancel_at'] );
			SubscriptionLifecycle::change( $lock, [ 'status' => 'pending-cancellation', 'end_gmt' => $s['cancel_at'], 'next_payment_gmt' => null ] );
		} else {
			self::set_term_end( $c, $lock, $cycle );
		}
	}

	private static function term_paid( ContractView $c, CycleView $cycle, ?int $length ): bool {
		return $length && $cycle->get_count() >= $length && SubscriptionLifecycle::payments_in_current_term( $c->get_id() ) >= $length;
	}

	private static function set_term_end( ContractView $c, ContractLock $lock, CycleView $cycle ): void {
		$terms = ContractTerms::get_billing_terms_for( $c );
		$length = $terms ? $terms->get_max_cycles() : null;
		if ( $c->get_next_payment_gmt() && self::term_paid( $c, $cycle, $length ) ) {
			self::schedule_expiry( $c, $lock, $c->get_next_payment_gmt() );
		}
	}

	public static function schedule_expiry( ContractView $c, ContractLock $lock, string $end ): void {
		if ( null !== $c->get_next_payment_gmt() || $c->get_end_gmt() !== $end ) {
			SubscriptionLifecycle::change( $lock, [ 'next_payment_gmt' => null, 'end_gmt' => $end ] );
		}
		$s = SubscriptionLifecycle::state( $c->get_id() );
		$s['expire_at'] = $end;
		SubscriptionLifecycle::save( $lock, $s );
		SubscriptionLifecycle::schedule( $c->get_id(), 'expire_at', $end );
	}

	public static function reactivate( ContractView $c, ContractLock $lock, string $actor, array $args ) {
		$id = $c->get_id();
		$s = SubscriptionLifecycle::state( $id );
		$token_id = 'merchant' === $actor ? (int) $c->get_payment_token_id() : (int) ( $args['payment_token_id'] ?? 0 );
		$token = self::usable_token( $c, $token_id );
		if ( $token_id && ! $token ) {
			return SubscriptionLifecycle::error( __( 'Choose an available payment method for this customer.', 'woocommerce-subscriptions-lite' ) );
		}
		$s['reactivation_actor'] = $actor;
		$s['reactivation_user_id'] = 'customer' === $actor ? $c->get_customer_id() : get_current_user_id();
		$s['reactivation_agreement'] = 'customer' === $actor ? sanitize_textarea_field( $args['agreement'] ?? '' ) : '';
		$s['reactivation_consent'] = 'customer' === $actor && is_array( $args['consent_record'] ?? null ) ? $args['consent_record'] : [];
		$previous = ! empty( $s['reactivation_order'] ) ? wc_get_order( $s['reactivation_order'] ) : false;
		if ( $previous && ! in_array( $previous->get_status(), [ 'cancelled', 'trash', 'refunded' ], true ) ) {
			if ( $previous->needs_payment() ) {
				$cycle = Cycles::get_latest( $id );
				if ( $cycle && 'failed' === $cycle->get_status() && $cycle->get_order_id() === $previous->get_id() ) {
					if ( ! Contracts::transition_cycle( $cycle->get_id(), [ 'extension_slug' => Package::EXTENSION_SLUG, 'from_status' => 'failed', 'to_status' => 'pending' ], $lock ) ) {
						return SubscriptionLifecycle::error();
					}
					$previous->update_status( 'pending' );
				}
				SubscriptionLifecycle::save( $lock, $s );
				if ( $token ) {
					self::charge_reactivation( $previous, $token );
				}
			}
			return Contracts::get( $id );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$head = Cycles::get_latest( $id );
		$cycle = Contracts::add_cycle( $id, [
			'extension_slug' => Package::EXTENSION_SLUG,
			'count' => $head ? $head->get_count() + 1 : 1,
			'status' => 'pending',
			'starts_at_gmt' => $now,
			'ends_at_gmt' => SubscriptionLifecycle::advance( $c, $now, 1 ),
			'expected_total' => $c->get_billing_total(),
			'currency' => $c->get_currency(),
			'plan_snapshot_id' => $c->get_plan_snapshot()->get_id(),
		], $lock );
		if ( ! $cycle ) {
			return SubscriptionLifecycle::error();
		}
		$builder = new RenewalOrderBuilder();
		$billed_items = $builder->get_billed_items( $c, $cycle );
		$order = $builder->build( $c, $cycle, $billed_items );
		if ( ! $order ) {
			return SubscriptionLifecycle::error();
		}
		Contracts::transition_cycle( $cycle->get_id(), [
			'extension_slug' => Package::EXTENSION_SLUG, 'from_status' => 'pending', 'to_status' => 'pending',
			'order_id' => $order->get_id(), 'items_snapshot_id' => BilledItems::store_or_reuse( $lock, $c, $billed_items ),
		], $lock );
		$s['reactivation_order'] = $order->get_id();
		SubscriptionLifecycle::save( $lock, $s );
		$order->update_status( 'pending' );
		if ( (float) $order->get_total() <= 0 ) {
			$order->payment_complete();
		} elseif ( $token ) {
			self::charge_reactivation( $order, $token );
		}
		return Contracts::get( $id );
	}

	private static function charge_reactivation( WC_Order $order, \WC_Payment_Token $token ): void {
		$gateway = WC()->payment_gateways()->payment_gateways()[ $token->get_gateway_id() ];
		$order->set_payment_method( $gateway );
		$order->save();
		$order->get_data_store()->update_payment_token_ids( $order, [ $token->get_id() ] );
		Payments::process_scheduled_payment( $order );
	}

	public static function dispute( int $order_id, string $event ): void {
		if ( ! in_array( $event, [ 'opened', 'won', 'lost' ], true ) ) {
			return;
		}
		foreach ( Contracts::find_cycles_by_order( $order_id ) as $cycle ) {
			$id = $cycle->get_contract_id();
			$lock = HeldLocks::acquire( $id, 'dispute' );
			if ( ! $lock ) {
				if ( HeldLocks::get_conflict( $id ) ) {
					as_schedule_single_action( time() + 60, 'woocommerce_subscriptions_lite_dispute', [ $order_id, $event ], Package::EXTENSION_SLUG, true );
				}
				continue;
			}
			try {
				$c = Contracts::get( $id );
				$key = '_wcsl_dispute_' . $order_id . '_' . $event;
				if ( ! Contracts::add_meta( $id, Package::EXTENSION_SLUG, $key, true, true, $lock ) ) {
					continue;
				}
				SubscriptionLifecycle::event( $c, 'dispute-' . $event, [ 'order_id' => $order_id, 'cycle_id' => $cycle->get_id() ] );
				if ( 'opened' === $event && 'suspend' === get_option( 'wcsl_dispute_action', 'continue' ) && 'active' === $c->get_status() && $cycle->get_id() === Cycles::get_latest( $id )->get_id() ) {
					SubscriptionLifecycle::suspend( $c, $lock, 'system', 'dispute' );
				}
			} finally {
				HeldLocks::release( $lock );
			}
		}
	}

	public static function cancelled_payment_notice(): void {
		$id = absint( get_query_var( 'order-pay' ) );
		$order = $id ? wc_get_order( $id ) : null;
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! $order || ! $order->has_status( 'cancelled' ) || RenewalOrderBuilder::CREATED_VIA !== $order->get_created_via()
			|| ! $order->get_customer_id() || $order->get_customer_id() !== get_current_user_id() || ! hash_equals( $order->get_order_key(), $key ) ) {
			return;
		}
		foreach ( Contracts::find_cycles_by_order( $id ) as $cycle ) {
			$c = Contracts::get_for_customer( $cycle->get_contract_id(), get_current_user_id() );
			if ( $c && Package::EXTENSION_SLUG === $c->get_extension_slug() && 'trash' !== $c->get_status() ) {
				$url = wc_get_endpoint_url( \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints::DETAIL_ENDPOINT, $c->get_id(), wc_get_page_permalink( 'myaccount' ) );
				wc_print_notice( sprintf( __( 'This renewal was cancelled and can no longer be paid. <a href="%s">View your subscription</a>.', 'woocommerce-subscriptions-lite' ), esc_url( $url ) ), 'notice' );
				break;
			}
		}
	}

	public static function refunded( int $order_id, int $refund_id ): void {
		foreach ( Contracts::find_cycles_by_order( $order_id ) as $cycle ) {
			$c = Contracts::get( $cycle->get_contract_id() );
			if ( $c && Package::EXTENSION_SLUG === $c->get_extension_slug() ) {
				History::add( $c, 'order-refunded', [ 'cycle_id' => $cycle->get_id(), 'creation_key' => 'refund-' . $refund_id, 'payload' => [ 'order_id' => $order_id, 'refund_id' => $refund_id ] ] );
			}
		}
	}
}
