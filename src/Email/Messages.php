<?php
namespace Automattic\WooCommerce\SubscriptionsLite\Email;

use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Admin\StatusLabels;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;

defined( 'ABSPATH' ) || exit;

final class Messages {
	public const SUBJECTS = [
		'renewal-reminder' => 'Your subscription is about to renew',
		'promo-first' => 'Your promotional price is ending', 'promo-second' => 'Reminder of your upcoming price change',
		'pause-scheduled' => 'Your subscription pause is scheduled', 'pause-undone' => 'Your pause has been undone',
		'resume-scheduled' => 'Your subscription has a new resume date', 'suspended' => 'Subscription suspended',
		'skipped' => 'Renewal skipped', 'cancellation-scheduled' => 'Cancellation scheduled',
		'cancelled' => 'Subscription cancelled', 'cancellation-undone' => 'Cancellation undone',
		'past-due' => 'Payment needed for your subscription', 'retry-exhausted' => 'Final payment attempt failed',
		'expired' => 'Subscription ended', 'reactivated' => 'Subscription reactivated',
		'method-needed' => 'Add a payment method for your next renewal', 'public-note' => 'A note from your store',
		'address-changed' => 'Your address and recurring total have changed', 'stock-delayed' => 'Your subscription order is delayed',
		'dispute-opened' => 'Subscription payment disputed', 'dispute-won' => 'Payment dispute won',
		'dispute-lost' => 'Payment dispute lost', 'late-payment' => 'Payment received for a stopped subscription',
		'stock-first' => 'Product holding subscription renewals', 'stock-weekly' => 'Products still holding renewals',
	];
	public const MERCHANT = [ 'cancellation-scheduled','cancelled','cancellation-undone','reactivated','past-due','retry-exhausted','expired','dispute-opened','dispute-won','dispute-lost','late-payment','stock-first','stock-weekly' ];
	public const STORE_ONLY = [ 'dispute-opened','dispute-won','dispute-lost','late-payment','stock-first','stock-weekly' ];

	public static function price( $amount, $contract ): string {
		return wc_price( $amount, [ 'currency' => $contract->get_currency() ] );
	}

	public static function date( $gmt ): string {
		return $gmt ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) ) : '';
	}

	public static function body( string $kind, $c, array $p, bool $merchant ): array {
		$id = $c->get_id();
		$status = $c->get_status();
		$url = $merchant ? PageController::page_url( [ 'action' => 'view', 'id' => $id ] ) : wc_get_account_endpoint_url( Endpoints::LIST_ENDPOINT );
		if ( ! $merchant ) {
			$url = wc_get_endpoint_url( Endpoints::DETAIL_ENDPOINT, $id, wc_get_page_permalink( 'myaccount' ) );
		}
		$label = $merchant ? 'Open subscription' : 'Manage subscription';
		$names = array_column( $c->get_items() ?? [], 'item_name' );
		$lines = [ sprintf( 'Subscription #%d: %s', $id, esc_html( implode( ', ', $names ) ) ), 'Status: ' . esc_html( StatusLabels::contract_label( $status ) ) ];
		$amount = self::price( $c->get_billing_total(), $c );
		$terms = ContractTerms::get_billing_terms_for( $c );
		if ( $terms ) {
			$n = $terms->get_interval();
			$lines[] = sprintf( 'Recurring total: %s every %d %s.', $amount, $n, esc_html( $terms->get_period() . ( $n > 1 ? 's' : '' ) ) );
			if ( $terms->get_max_cycles() ) {
				$paid = SubscriptionLifecycle::payments_in_current_term( $id );
				$lines[] = sprintf( 'Payments made: %d of %d.', $paid, $terms->get_max_cycles() );
			}
		}
		$due = $c->get_next_payment_gmt();
		$resume = $p['resume_at'] ?? ( SubscriptionLifecycle::state( $id )['resume_at'] ?? null );
		if ( $due ) { $lines[] = 'Next renewal: ' . self::date( $due ); }
		if ( $resume ) { $lines[] = 'Payments resume on ' . self::date( $resume ) . '. You will be charged that day.'; }
		if ( $c->get_end_gmt() ) { $lines[] = 'End date: ' . self::date( $c->get_end_gmt() ); }
		if ( 'suspended' === $kind ) { $lines[] = 'The store has stopped your subscription. No further payments will be taken while it is suspended.'; }
		if ( 'stock-delayed' === $kind ) { $lines[] = 'Your next order is waiting for stock. You have not been charged.'; }
		if ( 'pause-scheduled' === $kind && isset( $p['starts_at'] ) ) { $lines[] = 'Your pause starts on ' . self::date( $p['starts_at'] ) . '.'; }
		if ( in_array( $kind, [ 'cancelled', 'cancellation-scheduled' ], true ) ) {
			$lines[] = 'Cancellation request received: ' . self::date( $p['requested_at'] ?? gmdate( 'Y-m-d H:i:s' ) );
			if ( 'cancellation-scheduled' === $kind ) { $lines[] = 'You keep access through the end of the paid period.'; }
		}
		if ( 'past-due' === $kind || 'retry-exhausted' === $kind ) {
			$order = wc_get_order( $p['order_id'] ?? 0 );
			$lines[] = 'The store could not charge your payment method. Amount owed: ' . ( $order ? $order->get_formatted_order_total() : $amount );
			if ( $order && ! $merchant && 'past-due' === $status ) {
				return [ $lines, $order->get_checkout_payment_url(), 'Pay now' ];
			}
		}
		if ( 'method-needed' === $kind ) { $lines[] = 'Your subscription has started. Add a saved payment method before the next renewal.'; }
		if ( 'public-note' === $kind ) { $lines[] = esc_html( $p['text'] ?? '' ); }
		if ( 'renewal-reminder' === $kind ) {
			if ( ! empty( $p['stock_restored'] ) ) { $lines[] = 'Your products are back in stock. Your bank debit will be taken on the new payment date shown above.'; }
			$lines[] = $c->get_payment_token_id() ? 'We will charge ' . esc_html( $c->get_payment_method_title() ) . ' on the payment date unless you cancel beforehand.' : 'Add a payment method on your subscription page before the next renewal.';
			$lines[] = 'Store contact: ' . esc_html( get_option( 'admin_email' ) );
		}
		if ( in_array( $kind, [ 'promo-first', 'promo-second' ], true ) ) {
			$lines[] = 'Your agreed starting price is ending. Last payment: ' . self::price( $p['previous_amount'], $c ) . '. New payment: ' . self::price( $p['amount'], $c ) . ' on ' . self::date( $p['date_gmt'] ) . '.';
		}
		if ( 'address-changed' === $kind ) {
			$lines[] = 'Previous total: ' . self::price( $p['before'] ?? 0, $c ) . '. New total: ' . $amount;
			foreach ( $p['new_addresses'] ?? [] as $address ) { $lines[] = WC()->countries->get_formatted_address( $address ); }
		}
		if ( $merchant && ! empty( $p['summary'] ) ) { $lines[] = esc_html( $p['summary'] ); }
		if ( 'late-payment' === $kind ) { $lines[] = sprintf( 'Order #%d was paid after billing stopped. Review whether to refund it.', $p['order_id'] ?? 0 ); }
		if ( ! $merchant ) {
			if ( 'cancelled' === $status ) {
				$can = in_array( 'reactivate', SubscriptionLifecycle::available( $c ), true );
				$label = $can && 'order' !== $kind ? 'Reactivate subscription' : 'View subscription';
				if ( $can && 'order' !== $kind ) { $lines[] = 'You can reactivate this subscription from your account.'; }
			} elseif ( 'expired' === $status ) {
				$can = apply_filters( 'wcsl_can_subscribe_again', false, $c );
				$label = $can && 'expired' === $kind ? 'Subscribe again' : 'View subscription';
				if ( $can ) { $lines[] = 'You can start a new subscription from your account.'; }
			} elseif ( ! in_array( $status, [ 'draft', 'pending-cancellation' ], true ) ) {
				$lines[] = class_exists( Agreement::class ) ? Agreement::wording( 'cancellation_instructions' ) : 'You can cancel anytime from your account.';
			}
		}
		return [ $lines, $url, $label ];
	}
}
