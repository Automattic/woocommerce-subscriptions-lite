<?php
/**
 * Freeze dated price steps using WooCommerce's actual allocation of checkout coupons.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */
namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote;
use WC_Order;
use WC_Coupon;

final class CouponTerms {
	const ORDER_META = '_wcsl_price_steps';
	const META = '_wcsl_coupon_schedule';

	public static function register(): void {
		add_action( 'woocommerce_coupon_options', [ self::class, 'fields' ] );
		add_action( 'woocommerce_coupon_options_save', [ self::class, 'save' ] );
	}
	public static function fields( $id ): void {
		$coupon = new WC_Coupon( $id );
		woocommerce_wp_select( [ 'id' => '_wcsl_payment_scope', 'label' => __( 'Subscription payments', 'woocommerce-subscriptions-lite' ), 'value' => $coupon->get_meta( '_wcsl_payment_scope' ) ?: 'first', 'options' => [
			'first' => __( 'First payment only', 'woocommerce-subscriptions-lite' ), 'limited' => __( 'A number of payments, including the first', 'woocommerce-subscriptions-lite' ), 'all' => __( 'Every payment', 'woocommerce-subscriptions-lite' ),
		] ] );
		woocommerce_wp_text_input( [ 'id' => '_wcsl_payment_count', 'label' => __( 'Number of payments', 'woocommerce-subscriptions-lite' ), 'value' => $coupon->get_meta( '_wcsl_payment_count' ) ?: 2, 'type' => 'number', 'custom_attributes' => [ 'min' => 1, 'step' => 1 ] ] );
	}
	public static function save( $id ): void {
		if ( ! isset( $_POST['_wcsl_payment_scope'] ) ) {
			return;
		}
		$coupon = new WC_Coupon( $id );
		$scope = sanitize_key( wp_unslash( $_POST['_wcsl_payment_scope'] ) );
		$coupon->update_meta_data( '_wcsl_payment_scope', in_array( $scope, [ 'first','limited','all' ], true ) ? $scope : 'first' );
		$coupon->update_meta_data( '_wcsl_payment_count', max( 1, absint( $_POST['_wcsl_payment_count'] ?? 1 ) ) );
		$coupon->save_meta_data();
	}

	public static function payment_count( WC_Coupon $coupon ): int {
		$scope = $coupon->get_meta( '_wcsl_payment_scope' );
		return 'all' === $scope ? 0 : ( 'limited' === $scope ? max( 1, (int) $coupon->get_meta( '_wcsl_payment_count' ) ) : 1 );
	}

	/** Given the original priced rows, calculate each distinct future price only once. */
	public static function schedule( array $items, array $coupons, array $allocations, callable $shipping ): array {
		$starts = [ 1 => true ];
		foreach ( $coupons as $code => $limit ) {
			if ( $limit ) {
				$starts[ $limit + 1 ] = true;
			}
		}
		ksort( $starts );
		$steps = [];
		foreach ( array_keys( $starts ) as $payment ) {
			$active = array_filter( $coupons, static function ( $limit ) use ( $payment ) { return 0 === $limit || $payment <= $limit; } );
			$priced = $items;
			foreach ( $priced as $key => &$row ) {
				$all_discounts = array_sum( $allocations[ $key ] ?? [] );
				if ( 1 === $payment || $all_discounts <= 0 ) {
					continue;
				}
				// Woo's line totals already reflect its rounding and tax configuration.
				// Restore the share belonging to coupons whose signed term has ended.
				$removed = array_sum( array_diff_key( $allocations[ $key ], $active ) ) / $all_discounts;
				$row['total'] = wc_format_decimal( (float) $row['total'] + ( $row['subtotal'] - $row['total'] ) * $removed, wc_get_price_decimals() );
				foreach ( $row['taxes']['subtotal'] ?? [] as $id => $tax ) {
					$old = (float) ( $row['taxes']['total'][ $id ] ?? 0 );
					$row['taxes']['total'][ $id ] = wc_format_decimal( $old + ( $tax - $old ) * $removed, wc_get_rounding_precision() );
				}
			}
			unset( $row );
			$steps[ $payment ] = ContractQuote::totals( array_values( $priced ), $shipping( $priced, array_keys( $active ) ) );
		}
		$weights = [];
		foreach ( $items as $key => $item ) {
			$weights[ self::line_key( $item ) ] = $allocations[ $key ] ?? [];
		}
		return [ 'coupons' => $coupons, 'steps' => $steps, 'allocations' => $weights ];
	}

	/** Orders created directly keep their captured totals when no cart exists. */
	public static function for_order( WC_Order $order, int $plan_id ): array {
		$saved = (array) $order->get_meta( self::ORDER_META );
		if ( isset( $saved[ $plan_id ]['steps'][1] ) ) {
			return $saved[ $plan_id ];
		}
		$items = [];
		foreach ( $order->get_items() as $line ) {
			$plan = PlanSnapshot::from_order_item( $line );
			if ( $plan && $plan->get_selling_plan_id() === $plan_id ) {
				$items[] = [ 'item_name' => $line->get_name(), 'item_type' => 'line_item', 'product_id' => $line->get_product_id(), 'variation_id' => $line->get_variation_id(), 'quantity' => $line->get_quantity(), 'total' => $line->get_total(), 'subtotal' => $line->get_subtotal(), 'taxes' => $line->get_taxes() ];
			}
		}
		$shipping = [];
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			$shipping[] = [ 'rate_id' => $line->get_method_id() . ':' . $line->get_instance_id(), 'instance_id' => $line->get_instance_id(), 'method_id' => $line->get_method_id(), 'name' => $line->get_method_title(), 'total' => $line->get_total(), 'taxes' => $line->get_taxes()['total'] ];
		}
		if ( $shipping && count( $items ) !== count( $order->get_items() ) ) {
			$shipping = ContractQuote::quote_shipping( $items, $order->get_address( 'shipping' ), $shipping[0]['rate_id'] );
		}
		return [ 'coupons' => [], 'steps' => [ 1 => ContractQuote::totals( $items, $shipping ) ] ];
	}

	public static function next_price_change( ContractView $contract ): ?array {
		$schedule = Contracts::get_meta( $contract->get_id(), self::META, true );
		$terms = ContractTerms::get_billing_terms_for( $contract );
		$date = $contract->get_next_payment_gmt();
		if ( ! is_array( $schedule ) || ! $date || ! $terms ) {
			return null;
		}
		$date = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
		$payment = self::paid_count( $contract->get_id() ) + 1;
		foreach ( $schedule['steps'] as $start => $quote ) {
			if ( $start < $payment || (float) $quote['billing_total'] <= (float) $contract->get_billing_total() ) {
				continue;
			}
			for ( $i = $payment; $i < $start; ++$i ) {
				$date = $terms->get_next_due_after( $date, $date )->get_moment();
			}
			return [ 'amount' => $quote['billing_total'], 'date_gmt' => $date ];
		}
		return null;
	}
	/** The number already paid is independent of skipped or paused dates. */
	public static function summary( ContractView $contract ): string {
		$schedule = Contracts::get_meta( $contract->get_id(), self::META, true );
		if ( empty( $schedule['coupons'] ) ) {
			return '';
		}
		$paid = self::paid_count( $contract->get_id() );
		$parts = [];
		foreach ( $schedule['coupons'] as $code => $limit ) {
			$parts[] = $limit ? sprintf( __( '%1$s: %2$d discounted payments left.', 'woocommerce-subscriptions-lite' ), $code, max( 0, $limit - $paid ) ) : sprintf( __( '%s: every payment.', 'woocommerce-subscriptions-lite' ), $code );
		}
		$change = self::next_price_change( $contract );
		if ( $change ) {
			$parts[] = sprintf( __( 'Later price: %s.', 'woocommerce-subscriptions-lite' ), html_entity_decode( wp_strip_all_tags( wc_price( $change['amount'], [ 'currency' => $contract->get_currency() ] ) ) ) );
		}
		return implode( ' ', $parts );
	}
	private static function line_key( array $item ): string {
		return $item['product_id'] . ':' . ( $item['variation_id'] ?? 0 );
	}
	public static function remove_from_quote( ContractView $contract, string $code, array $items ): array {
		$schedule = Contracts::get_meta( $contract->get_id(), self::META, true );
		if ( ! isset( $schedule['coupons'][ $code ] ) ) {
			return $items;
		}
		$paid = self::paid_count( $contract->get_id() );
		$active = array_filter( $schedule['coupons'], static function ( $limit ) use ( $paid ) { return ! $limit || $limit > $paid; } );
		if ( ! isset( $active[ $code ] ) ) {
			return $items;
		}
		foreach ( $items as &$row ) {
			$weights = array_intersect_key( $schedule['allocations'][ self::line_key( $row ) ] ?? array_fill_keys( array_keys( $active ), 1 ), $active );
			$share = array_sum( $weights ) ? ( $weights[ $code ] ?? 0 ) / array_sum( $weights ) : 0;
			$row['total'] = wc_format_decimal( $row['total'] + $share * ( $row['subtotal'] - $row['total'] ), wc_get_price_decimals() );
		}
		unset( $row );
		return $items;
	}

	/** Explicit edits rebase outstanding coupon steps on the new items and shipping. */
	public static function save_edit( ContractView $contract, ContractLock $lock, array $quote, string $removed = '' ): void {
		$saved = Contracts::get_meta( $contract->get_id(), self::META, true );
		if ( empty( $saved['coupons'] ) ) {
			return;
		}
		$paid = self::paid_count( $contract->get_id() );
		unset( $saved['coupons'][ $removed ] );
		$remaining = [];
		foreach ( $saved['coupons'] as $code => $limit ) {
			if ( ! $limit || $limit > $paid ) {
				$remaining[ $code ] = $limit ? $limit - $paid : 0;
			}
		}
		$weights = [];
		foreach ( $quote['items'] as $i => $line ) {
			$weights[ $i ] = array_intersect_key( $saved['allocations'][ self::line_key( $line ) ] ?? array_fill_keys( array_keys( $remaining ), 1 ), $remaining );
		}
		$address = $quote['addresses']['shipping'] ?? ( $contract->get_addresses()['shipping'] ?? [] );
		$new = self::schedule( $quote['items'], $remaining, $weights, static function ( $items, $codes ) use ( $address, $quote ) {
			return ContractQuote::quote_shipping( $items, $address, $quote['shipping_lines'][0]['rate_id'] ?? '', $codes );
		} );
		$saved['steps'] = [];
		foreach ( $new['steps'] as $n => $value ) {
			$saved['steps'][ $n + $paid ] = $value;
		}
		$saved['allocations'] = $new['allocations'];
		Contracts::update_meta( $contract->get_id(), Package::EXTENSION_SLUG, self::META, $saved, null, $lock );
	}
	private static function paid_count( int $id ): int {
		$count = $offset = 0;
		do {
			$cycles = Contracts::get_cycles( $id, 100, $offset );
			foreach ( $cycles as $cycle ) {
				if ( 'billed' === $cycle->get_status() ) {
					++$count;
				}
			}
			$offset += count( $cycles );
		} while ( 100 === count( $cycles ) );
		return $count;
	}
	public static function after_payment( ContractView $contract, ContractLock $lock, ?WC_Order $order = null ): void {
		$id = $contract->get_id();
		if ( $order ) {
			$tokens = $order->get_payment_tokens();
			$token = $tokens ? \WC_Payment_Tokens::get( (int) end( $tokens ) ) : null;
			if ( $token && $token->get_user_id() === $contract->get_customer_id() && $token->get_gateway_id() === $order->get_payment_method() && (int) $contract->get_payment_token_id() !== $token->get_id() ) {
				Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG, 'payment_token_id' => $token->get_id(), 'payment_method' => $token->get_gateway_id(), 'payment_method_title' => $order->get_payment_method_title() ], $lock );
			}
			if ( $token && $token->get_user_id() === $contract->get_customer_id() && 'yes' === $order->get_meta( '_wcsl_apply_other_methods' ) ) {
				$outcome = \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionReview::apply_other_payment_methods( $contract, $token->get_id() );
				$order->update_meta_data( '_wcsl_apply_other_methods', 'done' );
				$order->save_meta_data();
				if ( ! empty( $outcome['skipped'] ) ) {
					$ids = implode( ', ', array_map( 'absint', array_keys( $outcome['skipped'] ) ) );
					//$order is customer-owned and the IDs were scoped to the same subscriber.
					$order->add_order_note( sprintf( __( 'The new payment method could not be applied to subscriptions %s. Review their payment methods in your account.', 'woocommerce-subscriptions-lite' ), $ids ), true );
				}
			}
		}
		$schedule = Contracts::get_meta( $id, self::META, true );
		if ( empty( $schedule['coupons'] ) ) {
			return;
		}
		$payment = self::paid_count( $id ) + 1;
		if ( ! isset( $schedule['steps'][ $payment ] ) ) {
			return;
		}
		$quote = $schedule['steps'][ $payment ];
		ContractQuote::save_shipping( $lock, $quote['shipping_lines'] );
		unset( $quote['shipping_lines'] );
		Contracts::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG ] + $quote, $lock );
	}
}
