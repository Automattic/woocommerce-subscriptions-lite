<?php
/** Builds and executes a user-scoped, expiring confirmation for subscription changes. */
namespace Automattic\WooCommerce\SubscriptionsLite\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Admin\Formatting;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

final class SubscriptionReview {
	public static function prepare( ContractView $c, string $action, array $data, bool $merchant ): array {
		$id = $c->get_id();
		$targets = [ $id => $c ];
		if ( ! $merchant && ! empty( $data['all'] ) && in_array( $action, [ 'payment','address' ], true ) ) {
			$targets += SubscriptionControls::for_customer( $c->get_customer_id() );
		}
		$summary = [];
		$base_data = $data;
		if ( 'address' === $action && count( $targets ) > 1 ) {
			$current = SubscriptionEdits::clean_addresses( $c );
			foreach ( $base_data['addresses'] ?? [] as $type => $values ) {
				$clean = array_filter( $values, static function( $v ) { return '' !== $v && null !== $v; } );
				if ( $clean == ( $current[ $type ] ?? [] ) ) { unset( $base_data['addresses'][ $type ] ); }
			}
		}
		$draft = [ 'id' => $id, 'action' => $action, 'merchant' => $merchant, 'input' => array_intersect_key( $data, array_flip( [ 'token','plan','addresses','qty','price','period','interval','add_product','add_qty','add_price','next_date','remove_coupon','all','rates' ] ) ), 'data' => [], 'hashes' => [], 'agreement' => false, 'needs_review' => false ];
		foreach ( $targets as $tid => $target ) {
			$target = Contracts::get( $tid );
			if ( ! $target || ! self::eligible( $target, $action, $merchant, $tid !== $id ) ) {
				$draft['needs_review'] = true;
				$summary[] = sprintf( '#%d will be skipped because of its status.', $tid );
				continue;
			}
			try {
				$args = self::arguments( $target, $action, $tid === $id ? $data : $base_data, $merchant );
				if ( isset( $args['quote']['shipping_options'] ) && count( $args['quote']['shipping_options'] ) > 1 ) {
					$old_rate = \Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote::get_shipping( $tid )[0]['rate_id'] ?? '';
					$args['choose_rate'] = empty( $data['rates'][ $tid ] ) && ! isset( $args['quote']['shipping_options'][ $old_rate ] );
				}
				$draft['data'][ $tid ] = $args;
				$draft['hashes'][ $tid ] = self::fingerprint( $target, $args );
				$before = (float) $target->get_billing_total();
				$after = (float) ( $args['quote']['billing_total'] ?? $before );
				if ( 'address' === $action ) {
					$q = $args['quote'];
					$old_rate = \Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote::get_shipping( $tid )[0]['rate_id'] ?? '';
					if ( $before !== $after || ( isset( $q['unpaid_after'] ) && (float) $q['unpaid_before'] !== (float) $q['unpaid_after'] ) || ( count( $q['shipping_options'] ) > 1 && ! isset( $q['shipping_options'][ $old_rate ] ) ) ) { $draft['needs_review'] = true; }
				}
				if ( in_array( $action, [ 'reactivate','subscribe-again' ], true ) || ( in_array( $action, [ 'address','resume' ], true ) && ( $before !== $after || 'resume' === $action ) ) ) { $draft['agreement'] = true; }
				$summary[] = sprintf( '#%d: %s', $tid, self::describe( $target, $action, $args ) );
			} catch ( \DomainException $e ) {
				if ( $tid === $id ) { throw $e; }
				$draft['needs_review'] = true;
				$summary[] = sprintf( '#%d will be skipped: %s', $tid, $e->getMessage() );
			}
		}
		if ( ! $draft['data'] ) { throw new \DomainException( 'There is no eligible subscription.' ); }
		if ( ! $merchant && $draft['agreement'] ) {
			$summary[] = wp_strip_all_tags( Agreement::wording( 'disclosure' ) );
			if ( ! Agreement::checkbox_required() ) { $summary[] = wp_strip_all_tags( Agreement::wording( 'agreement', SubscriptionControls::LABELS[ $action ] ) ); }
		}
		$draft['summary'] = implode( "\n", $summary );
		return $draft;
	}

	private static function eligible( ContractView $c, string $action, bool $merchant, bool $additional ): bool {
		// Applying the method to another overdue contract does not pay its unpaid order.
		if ( ! $merchant && $additional && 'payment' === $action && 'past-due' === $c->get_status() && Package::EXTENSION_SLUG === $c->get_extension_slug() ) { return true; }
		return in_array( $action, SubscriptionControls::actions( $c, $merchant ), true );
	}

	/** Apply the customer's explicit order-pay selection once their payment succeeds. */
	public static function apply_other_payment_methods( ContractView $source, int $token_id ): array {
		$results = [ 'changed'=>[], 'skipped'=>[] ];
		$customer = (int) $source->get_customer_id();
		if ( $customer < 1 || Package::EXTENSION_SLUG !== $source->get_extension_slug() ) { return $results; }
		$token = SubscriptionControls::tokens( $customer )[ $token_id ] ?? null;
		if ( ! $token || $token->get_user_id() !== $customer ) { return $results; }
		foreach ( SubscriptionControls::for_customer( $customer ) as $id => $row ) {
			if ( $id === $source->get_id() ) { continue; }
			$lock = HeldLocks::acquire( $id, 'change-payment-method' );
			if ( ! $lock ) { $results['skipped'][ $id ] = 'Another change is in progress.'; continue; }
			try {
				$target = Contracts::get_for_customer( $id, $customer );
				if ( ! $target || ! self::eligible( $target, 'payment', false, true ) ) {
					$results['skipped'][ $id ] = 'The payment method cannot be changed in this status.';
				} elseif ( $target->get_payment_token_id() !== $token_id ) {
					self::save_method( $target, $token, $lock );
					$results['changed'][] = $id;
				}
			} catch ( \Throwable $e ) { $results['skipped'][ $id ] = 'The payment method could not be saved.'; }
			finally { HeldLocks::release( $lock ); }
		}
		return $results;
	}

	private static function save_method( ContractView $c, $token, $lock ): void {
		$result = Contracts::update( $c->get_id(), [ 'extension_slug'=>Package::EXTENSION_SLUG, 'payment_token_id'=>$token->get_id(), 'payment_method'=>$token->get_gateway_id(), 'payment_method_title'=>$token->get_display_name() ], $lock );
		if ( ! $result ) { throw new \DomainException( 'The payment method could not be updated.' ); }
		History::add_with_actor( $result, 'payment-method-changed', [ 'actor'=>[ 'role'=>'customer','user_id'=>$c->get_customer_id() ], 'before'=>$c->get_payment_method_title(), 'after'=>$token->get_display_name() ] );
	}

	private static function arguments( ContractView $c, string $action, array $data, bool $merchant ): array {
		$args = [];
		if ( 'renew' === $action ) {
			$args['payment'] = RenewalProcessor::payment_for_review( $c );
		}
		if ( in_array( $action, [ 'address','edit' ], true ) ) {
			$args['quote'] = SubscriptionEdits::quote( $c, $action, $data );
		}
		if ( ! $merchant && in_array( $action, [ 'payment','reactivate','subscribe-again' ], true ) ) {
			$id = absint( $data['token'] ?? 0 );
			$t = \WC_Payment_Tokens::get( $id );
			if ( ! $id || ! isset( SubscriptionControls::tokens( $c->get_customer_id() )[ $id ] ) || ! $t || $t->get_user_id() !== $c->get_customer_id() ) {
				throw new \DomainException( 'Choose an available saved payment method.' );
			}
			$args['token'] = $id;
			$args['token_id'] = $id;
			$args['payment_token_id'] = $id;
		}
		if ( 'subscribe-again' === $action ) { $args += AccountPurchase::quote( $c, $data ); }
		if ( in_array( $action, [ 'pause', 'cancel' ], true ) ) { $args['immediate'] = $merchant && ! empty( $data['immediate'] ); }
		if ( 'pause' === $action ) { $args['cycles'] = max( 1, (int) ( $data['cycles'] ?? 1 ) ); }
		if ( $merchant && 'resume' === $action ) {
			$timing = $data['resume_timing'] ?? $data['timing'] ?? '';
			if ( ! in_array( $timing, [ 'now', 'date' ], true ) || ( 'date' === $timing && empty( $data['resume_date'] ) ) ) { throw new \DomainException( 'Choose when to resume.' ); }
			if ( 'now' === $timing ) { unset( $data['resume_date'] ); }
		}
		if ( $merchant && ! empty( $data['resume_date'] ) && in_array( $action, [ 'pause','resume' ], true ) ) { $args['resume_gmt'] = SubscriptionEdits::date_gmt( $data['resume_date'] ); }
		return $args;
	}

	private static function fingerprint( ContractView $c, array $args ): string {
		return hash( 'sha256', wp_json_encode( [ $c->get_customer_id(), $c->get_status(), $c->get_currency(), $c->get_payment_method(), $c->get_payment_token_id(), $c->get_billing_total(), $c->get_next_payment_gmt(), $c->get_end_gmt(), $c->get_items(), $c->get_addresses(), $c->get_plan_snapshot() ? $c->get_plan_snapshot()->get_id() : null, SubscriptionLifecycle::state( $c->get_id() ), $args ] ) );
	}

	/** Check the terms in a server-prepared review against the current contract. */
	public static function matches( ContractView $contract, array $draft ): bool {
		$id = $contract->get_id();
		return isset( $draft['data'][ $id ], $draft['hashes'][ $id ] )
			&& self::fingerprint( $contract, $draft['data'][ $id ] ) === $draft['hashes'][ $id ];
	}

	public static function describe( ContractView $c, string $action, array $args ): string {
		$format = static function( $n ) use ( $c ) { return html_entity_decode( wp_strip_all_tags( wc_price( $n, [ 'currency' => $c->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' ); };
		$price = $format( $c->get_billing_total() );
		$next = $c->get_next_payment_gmt() ? Formatting::date( $c->get_next_payment_gmt() ) : '';
		switch ( $action ) {
			case 'payment':
				$t = \WC_Payment_Tokens::get( $args['token'] );
				return sprintf( 'Nothing is charged now. Future renewals of %s will use %s. %s', $price, $t->get_display_name(), $next ? 'Next renewal: ' . $next . '.' : 'No renewal is currently scheduled.' );
			case 'cancel':
				if ( 'payment-pending' === $c->get_status() ) { return 'Your latest payment is processing. If it succeeds, access ends at the end of the period being paid for. If it fails, access ends immediately.'; }
				return ( empty( $args['immediate'] ) && empty( SubscriptionLifecycle::state( $c->get_id() )['stock_due'] ) && SubscriptionLifecycle::has_access( $c ) ) ? 'Stop future charges. Access continues until ' . ( Formatting::date( $c->get_end_gmt() ?: $c->get_next_payment_gmt() ) ) . '. You can undo cancellation before then.' : 'Access and renewals end immediately. Payments already made are not refunded.';
			case 'edit':
			case 'address':
				$q = $args['quote'];
				$description = 'Recurring total: ' . $price . ' before, ' . $format( $q['billing_total'] ) . ' after. ' . ( $next ? 'First charge at this price: ' . Formatting::date( $q['next_payment_gmt'] ?? $c->get_next_payment_gmt() ) . '.' : 'Applies when billing resumes.' );
				if ( isset( $q['unpaid_after'] ) ) { $description .= ' Unpaid order: ' . $format( $q['unpaid_before'] ) . ' before, ' . $format( $q['unpaid_after'] ) . ' after.'; }
				return $description . ( 'edit' === $action ? ' Check local requirements for notifying the customer of a price or terms change. No change notification will be sent.' : ' Confirm your updated address and recurring payment.' );
			case 'reactivate':
				$today = gmdate( 'Y-m-d H:i:s' );
				$terms = \Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms::get_billing_terms_for( $c );
				$token = ! empty( $args['token'] ) ? \WC_Payment_Tokens::get( $args['token'] ) : null;
				$method = $token ? $token->get_display_name() : $c->get_payment_method_title();
				$description = sprintf( '%s will be charged today using %s. The next renewal is %s.', $price, $method, Formatting::date( SubscriptionLifecycle::advance( $c, $today, 1 ) ) );
				if ( $terms && $terms->get_max_cycles() ) { $description .= sprintf( ' Fixed term: %d payments, ending %s.', $terms->get_max_cycles(), Formatting::date( SubscriptionLifecycle::advance( $c, $today, $terms->get_max_cycles() ) ) ); }
				return $description;
			case 'resume':
				return sprintf( '%s will be charged %s. This starts a new paid billing period.', $price, ! empty( $args['resume_gmt'] ) ? 'on ' . Formatting::date( $args['resume_gmt'] ) : 'today' );
			case 'subscribe-again':
				return AccountPurchase::describe( $c, $args );
			case 'skip':
				$state = SubscriptionLifecycle::state( $c->get_id() );
				$stopped = in_array( $c->get_status(), [ 'paused', 'suspended' ], true );
				$due = $stopped ? $state['resume_at'] ?? '' : $c->get_next_payment_gmt();
				if ( ! $due ) { throw new \DomainException( 'There is no scheduled charge to skip.' ); }
				$following = Formatting::date( SubscriptionLifecycle::advance( $c, $due, 1 ) );
				if ( $stopped ) { return 'Skip the charge on ' . Formatting::date( $due ) . '. The subscription will stay stopped until it resumes and charges on ' . $following . '.'; }
				$copy = 'Skip the next renewal on ' . Formatting::date( $due ) . '. The next charge will be on ' . $following . '. No order or charge is made for the skipped renewal. Access continues, including digital products.';
				if ( ! empty( $state['pause_at'] ) ) { $copy .= ' The scheduled pause and its resume date will also move one billing cycle later.'; }
				return $copy;
			case 'pause':
				$pause = ! empty( $args['immediate'] ) ? gmdate( 'Y-m-d H:i:s' ) : $c->get_next_payment_gmt();
				$resume = $args['resume_gmt'] ?? SubscriptionLifecycle::advance( $c, $pause, max( 1, $args['cycles'] ) );
				return sprintf( 'Pause on %s and resume on %s. No payments are taken while paused. Recurring charges restart on the resume date.', Formatting::date( $pause ), Formatting::date( $resume ) );
			case 'suspend': return 'Access and renewals stop immediately. A payment already being processed may still complete.';
			case 'reissue': return 'Create a replacement for the cancelled renewal using current subscription terms. Send the invoice from the order if needed.';
			case 'renew':
				$payment = $args['payment'];
				$amount = html_entity_decode( wp_strip_all_tags( wc_price( $payment['total'], [ 'currency' => $payment['currency'] ] ) ), ENT_QUOTES, 'UTF-8' );
				$charge = $payment['order_id']
					? sprintf( __( 'Charge %1$s %2$s today for unpaid renewal order #%3$d.', 'woocommerce-subscriptions-lite' ), $amount, $payment['currency'], $payment['order_id'] )
					: sprintf( __( 'Create and charge a renewal today for %1$s %2$s.', 'woocommerce-subscriptions-lite' ), $amount, $payment['currency'] );
				return $charge . ' ' . __( 'Continuing while stock is insufficient can oversell the product.', 'woocommerce-subscriptions-lite' );
			case 'trash': return 'Move this ended subscription to Trash? Its orders and history are kept.';
			case 'delete': return 'Permanently delete this subscription, its history and all recorded customer agreements? Local rules may require you to keep these records. WooCommerce orders remain. This cannot be undone.';
			case 'restore': return 'Return this subscription to the list with its previous status.';
			default: return 'Confirm ' . strtolower( SubscriptionControls::LABELS[ $action ] ) . '.';
		}
	}

	public static function apply( ContractView $c, array $draft, bool $checked ): array {
		$action = $draft['action'];
		$merchant = $draft['merchant'];
		$message = [];
		$changed = [];
		$url = null;
		foreach ( $draft['data'] as $id => $args ) {
			$target = $merchant ? Contracts::get( $id ) : Contracts::get_for_customer( $id, get_current_user_id() );
			if ( ! $target || ! self::eligible( $target, $action, $merchant, $id !== $draft['id'] ) || ! self::matches( $target, $draft ) ) {
				$message[] = "#$id changed since the review. Review it again.";
				continue;
			}
			$lock = null;
			try {
				if ( ! in_array( $action, [ 'subscribe-again', 'edit', 'address', 'payment', 'trash', 'restore', 'delete' ], true ) ) {
					$lock = HeldLocks::acquire( $id, 'reviewed-action' );
					if ( ! $lock ) {
						throw new \DomainException( __( 'Another change is in progress. Try again.', 'woocommerce-subscriptions-lite' ) );
					}
					$target = $merchant ? Contracts::get( $id ) : Contracts::get_for_customer( $id, get_current_user_id() );
					if ( ! $target || ! self::eligible( $target, $action, $merchant, $id !== $draft['id'] ) || ! self::matches( $target, $draft ) ) {
						throw new \DomainException( __( 'This subscription changed. Review it again.', 'woocommerce-subscriptions-lite' ) );
					}
				}
				if ( 'subscribe-again' === $action ) {
					$url = AccountPurchase::confirm( $target, $args, $draft['summary'], $checked, $paid );
					if ( ! $paid ) { $message[] = 'The purchase is awaiting payment. No new subscription has started.'; continue; }
				} elseif ( in_array( $action, [ 'edit','address','payment','trash','restore','delete' ], true ) ) {
					self::edit( $target, $action, $args, $draft, $checked );
					if ( in_array( $action, [ 'delete','trash' ], true ) ) { $url = \Automattic\WooCommerce\SubscriptionsLite\Admin\PageController::page_url(); }
				} elseif ( 'renew' === $action ) {
					$order = ( new RenewalProcessor() )->renew_now( $id, $args['payment'] ?? [] );
					if ( is_wp_error( $order ) || ! $order ) { throw new \DomainException( is_wp_error( $order ) ? $order->get_error_message() : 'Renewal could not be started.' ); }
					$message[] = sprintf( 'Renewal order #%d is %s.', $order->get_id(), wc_get_order_status_name( $order->get_status() ) );
				} else {
					$args['agreement'] = $draft['summary'];
					if ( ! $merchant && 'reactivate' === $action ) {
						$args['consent_record'] = Agreement::change_record( $action, $draft['summary'], SubscriptionControls::LABELS[ $action ], $checked, $target->get_billing_total(), $target->get_billing_total() );
					}
					$result = SubscriptionLifecycle::act( $id, $action, $args, $merchant );
					if ( is_wp_error( $result ) ) { throw new \DomainException( $result->get_error_message() ); }
					if ( ! $merchant && $draft['agreement'] && 'reactivate' !== $action ) {
						Agreement::record_change( $result, $action, $draft['summary'], SubscriptionControls::LABELS[ $action ], $checked, $target->get_billing_total(), $result->get_billing_total() );
					}
					if ( 'reactivate' === $action && 'cancelled' === $result->get_status() ) {
						$order = wc_get_order( SubscriptionLifecycle::state( $id )['reactivation_order'] ?? 0 );
						if ( ! $merchant && $order && $order->needs_payment() ) { $url = $order->get_checkout_payment_url(); }
						$message[] = sprintf( 'Payment has not completed. Subscription #%d remains cancelled.', $id );
						continue;
					}
					if ( 'cancel' === $action ) {
						$changed[] = $id;
						$message[] = sprintf( 'Cancellation received for #%d on %s. Access ends %s.', $id, wp_date( 'M j, Y H:i T' ), $result->get_end_gmt() ? Formatting::date( $result->get_end_gmt() ) : 'now' );
						continue;
					}
				}
				$changed[] = $id;
				$message[] = "#$id: " . SubscriptionControls::LABELS[ $action ] . ' completed.';
			} catch ( \Throwable $e ) {
				if ( count( $draft['data'] ) === 1 ) { throw $e; }
				$message[] = "#$id left unchanged: " . $e->getMessage();
			} finally {
				if ( $lock ) {
					HeldLocks::release( $lock );
				}
			}
		}
		return [ 'url' => $url, 'message' => implode( ' ', $message ), 'changed' => $changed ];
	}

	private static function edit( ContractView $c, string $action, array $args, array $draft, bool $checked ): void {
		$id = $c->get_id();
		$lock = HeldLocks::acquire( $id, 'subscription-edit' );
		if ( ! $lock ) { throw new \DomainException( 'Another change is in progress. Try again.' ); }
		try {
			$c = Contracts::get( $id );
			if ( ! $c || ! self::matches( $c, $draft ) || ! self::eligible( $c, $action, $draft['merchant'], $id !== $draft['id'] ) ) { throw new \DomainException( 'This subscription changed. Review it again.' ); }
			switch ( $action ) {
				case 'trash':
					Contracts::update_meta( $id, Package::EXTENSION_SLUG, '_wcsl_trash', $c->get_status(), null, $lock );
					Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'status' => 'trash' ], $lock ); break;
				case 'restore':
					$prior = Contracts::get_meta( $id, '_wcsl_trash', true );
					Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'status' => 'expired' === $prior ? 'expired' : 'cancelled' ], $lock );
					Contracts::delete_meta( $id, Package::EXTENSION_SLUG, '_wcsl_trash', null, $lock ); break;
				case 'delete':
					Contracts::delete( $id, Package::EXTENSION_SLUG, $lock ); break;
				case 'payment':
					$t = SubscriptionControls::tokens( $c->get_customer_id() )[ $args['token'] ] ?? null;
					if ( ! $t ) { throw new \DomainException( 'The chosen payment method is unavailable.' ); }
					self::save_method( $c, $t, $lock );
					break;
				default:
					$result = SubscriptionEdits::save( $c, $args['quote'], $lock, $action );
					if ( ! $draft['merchant'] && $draft['agreement'] ) {
						Agreement::record_change( $result, $action, $draft['summary'], SubscriptionControls::LABELS[ $action ], $checked, $c->get_billing_total(), $result->get_billing_total() );
					}
			}
		} finally { HeldLocks::release( $lock ); }
	}
}
