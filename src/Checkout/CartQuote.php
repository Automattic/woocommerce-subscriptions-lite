<?php
/**
 * One recurring shipment and price schedule per plan purchased.
 * @package Automattic\WooCommerce\SubscriptionsLite
 */
namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote;
use DateTimeImmutable;
use WC_Discounts;
use WC_Order;

final class CartQuote {
	/** The cart and order-pay routes share the same projection sent to checkout and agreement history. */
	public static function get( ?WC_Order $order = null ): array {
		$plans = $groups = $allocations = $limits = $schedules = [];
		if ( $order ) {
			foreach ( $order->get_items() as $line ) {
				$plan = PlanSnapshot::from_order_item( $line );
				if ( $plan ) {
					$id = $plan->get_selling_plan_id();
					$plans[ $id ] = $plan;
					$schedules[ $id ] = CouponTerms::for_order( $order, $id );
				}
			}
		} elseif ( WC()->cart && WC()->customer ) {
			$cart = WC()->cart;
			$resolver = new ProductPlanResolver();
			foreach ( $cart->get_cart() as $key => $row ) {
				$id = (int) ( $row[ CartPlanHooks::SELLING_PLAN_ID_KEY ] ?? 0 );
				if ( ! $id ) {
					continue;
				}
				$plan = $resolver->get_line_plan( $id );
				if ( ! $plan ) {
					continue;
				}
				$plans[ $id ] = PlanSnapshot::from_plan( $plan );
				$value = $row['line_subtotal'] ?? (float) $row['data']->get_price() * $row['quantity'];
				$groups[ $id ][ $key ] = [ 'item_name' => $row['data']->get_name(), 'item_type' => 'line_item', 'product_id' => $row['product_id'], 'variation_id' => $row['variation_id'] ?? 0, 'quantity' => (string) $row['quantity'], 'subtotal' => $value, 'total' => $row['line_total'] ?? $value, 'taxes' => $row['line_tax_data'] ?? [] ];
			}
			if ( $groups && $cart->get_applied_coupons() ) {
				$discounts = new WC_Discounts( $cart );
				foreach ( $cart->get_coupons() as $code => $coupon ) {
					$discounts->apply_coupon( $coupon, false );
					$limits[ $code ] = CouponTerms::payment_count( $coupon );
				}
				foreach ( $discounts->get_discounts() as $code => $lines ) {
					foreach ( $lines as $key => $value ) {
						$allocations[ $key ][ $code ] = (float) $value;
					}
				}
			}
			$preferred = ( WC()->session ? WC()->session->get( 'chosen_shipping_methods', [] ) : [] )[0] ?? '';
			$address = WC()->customer->get_shipping();
			if ( empty( $address['country'] ) ) {
				$address = WC()->customer->get_billing();
			}
			foreach ( $groups as $id => $items ) {
				$eligible = [];
				$physical = false;
				foreach ( $items as $key => $line ) {
					$item_product = wc_get_product( $line['variation_id'] ?: $line['product_id'] );
					$physical = $physical || ( $item_product && $item_product->needs_shipping() );
					foreach ( $allocations[ $key ] ?? [] as $code => $amount ) {
						if ( $amount > 0 ) {
							$eligible[ $code ] = $limits[ $code ];
						}
					}
				}
				if ( $physical ) {
					foreach ( $cart->get_coupons() as $code => $coupon ) {
						if ( $coupon->get_free_shipping() ) {
							$eligible[ $code ] = $limits[ $code ];
						}
					}
				}
				$schedules[ $id ] = CouponTerms::schedule( $items, $eligible, $allocations, static function ( $rows, $codes ) use ( $address, $preferred ) {
					return ContractQuote::quote_shipping( $rows, $address, $preferred, $codes );
				} );
			}
		}

		$summary = [];
		$now = new DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		foreach ( $plans as $id => $plan ) {
			$terms = $plan->get_billing_terms();
			if ( ! $terms ) {
				continue;
			}
			$terms = $terms->with_billing_day( $terms->get_billing_day_from( $now ) );
			$next = $terms->get_first_renewal_from( $now );
			$dates = [ 1 => $now, 2 => $next ];
			$max = $terms->get_max_cycles();
			$required = array_keys( $schedules[ $id ]['steps'] );
			if ( $max ) {
				$required[] = $max;
			}
			sort( $required );
			foreach ( $required as $number ) {
				if ( isset( $dates[ $number ] ) ) {
					continue;
				}
				// Jump close to the date before applying the anchored calendar rule.
				// Month/year steps always use the original billing day.
				$months = 'year' === $terms->get_period() ? 12 : ( 'month' === $terms->get_period() ? 1 : 0 );
				if ( $months ) {
					$candidate = $now->setTimezone( wp_timezone() )->modify( 'first day of this month' )->modify( '+' . ( ( $number - 1 ) * $terms->get_interval() * $months ) . ' months' );
					$day = min( (int) $now->setTimezone( wp_timezone() )->format( 'j' ), (int) $candidate->format( 't' ) );
					$dates[ $number ] = $candidate->setDate( (int) $candidate->format( 'Y' ), (int) $candidate->format( 'n' ), $day );
				} else {
					$dates[ $number ] = $now->modify( '+' . ( ( $number - 1 ) * $terms->get_interval() ) . ' ' . $terms->get_period() );
				}
			}
			$steps = $schedules[ $id ]['steps'];
			$name = $plan->to_payload()['name'] ?? '';
			$entry = [ 'plan' => is_string( $name ) ? $name : '', 'interval' => $terms->get_interval(), 'period' => $terms->get_period(), 'currency' => $order ? $order->get_currency() : get_woocommerce_currency(),
				'amount' => ( $steps[2] ?? $steps[1] )['billing_total'], 'first_renewal' => 1 === $max ? null : $next->setTimezone( wp_timezone() )->format( 'Y-m-d' ),
				'payments' => $max, 'last_payment' => $max ? $dates[ $max ]->setTimezone( wp_timezone() )->format( 'Y-m-d' ) : null,
				'coupons' => $schedules[ $id ]['coupons'], 'price_changes' => [] ];
			foreach ( $steps as $number => $quote ) {
				if ( $number > 1 && ( ! $max || $number <= $max ) ) {
					$entry['price_changes'][] = [ 'payment' => $number, 'amount' => $quote['billing_total'], 'date' => $dates[ $number ]->setTimezone( wp_timezone() )->format( 'Y-m-d' ) ];
				}
			}
			$summary[ $id ] = $entry;
		}
		return [ 'summary' => $summary, 'schedules' => $schedules ];
	}
}
