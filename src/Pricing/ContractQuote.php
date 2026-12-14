<?php
/**
 * Quotes at signup or on an explicit edit. Renewal orders replay the saved figures.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */
namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use DomainException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Shipping_Zones;
use WC_Tax;

final class ContractQuote {
	const SHIPPING_META = '_wcsl_shipping_lines';

	/** Recalculate only in response to a change the shopper or merchant requested. */
	public static function calculate( ContractView $contract, array $items, array $shipping, array $billing ): array {
		$destination = ! empty( $shipping['country'] ) ? $shipping : $billing;
		$tax_address = 'billing' === get_option( 'woocommerce_tax_based_on' ) ? $billing : $destination;
		if ( 'base' === get_option( 'woocommerce_tax_based_on' ) ) {
			$tax_address = [
				'country' => WC()->countries->get_base_country(), 'state' => WC()->countries->get_base_state(),
				'postcode' => WC()->countries->get_base_postcode(), 'city' => WC()->countries->get_base_city(),
			];
		}
		foreach ( $items as &$item ) {
			$product = wc_get_product( $item['variation_id'] ?: $item['product_id'] );
			if ( ! $product ) {
				throw new DomainException( __( 'A product is unavailable. Remove it before saving these changes.', 'woocommerce-subscriptions-lite' ) );
			}
			$rates = wc_tax_enabled() && $product->is_taxable() ? WC_Tax::find_rates( [ 'tax_class' => $product->get_tax_class() ] + $tax_address ) : [];
			$item['taxes'] = [
				'subtotal' => WC_Tax::calc_tax( $item['subtotal'], $rates ),
				'total'    => WC_Tax::calc_tax( $item['total'], $rates ),
			];
		}
		unset( $item );
		$old_shipping = self::get_shipping( $contract->get_id() );
		$preferred = $shipping['rate_id'] ?? $old_shipping[0]['rate_id'] ?? '';
		$options = [];
		$lines = self::quote_shipping( $items, $destination, $preferred, [], $options );
		return self::totals( $items, $lines ) + [ 'shipping_options' => $options ];
	}

	/** Woo shipping methods receive only this subscription's shippable products. */
	public static function quote_shipping( array $items, array $address, string $preferred = '', array $coupons = [], ?array &$options = null ): array {
		$contents = [];
		foreach ( $items as $key => $item ) {
			$product = wc_get_product( ! empty( $item['variation_id'] ) ? $item['variation_id'] : $item['product_id'] );
			if ( $product && $product->needs_shipping() ) {
				$contents[ $key ] = $item + [ 'data' => $product, 'line_total' => (float) $item['total'], 'line_subtotal' => (float) $item['subtotal'], 'line_tax' => array_sum( $item['taxes']['total'] ?? [] ) ];
			}
		}
		if ( ! $contents || ! wc_shipping_enabled() ) {
			return [];
		}
		$address += [ 'country' => '', 'state' => '', 'city' => '', 'postcode' => '', 'address_1' => '', 'address_2' => '' ];
		if ( ! isset( WC()->countries->get_shipping_countries()[ $address['country'] ] ) ) {
			throw new DomainException( __( 'Choose a shipping address served by this store.', 'woocommerce-subscriptions-lite' ) );
		}
		$package = [
			'contents' => $contents, 'contents_cost' => array_sum( array_column( $contents, 'line_total' ) ),
			'destination' => $address + [ 'address' => $address['address_1'] ], 'applied_coupons' => $coupons,
			'user' => [ 'ID' => get_current_user_id() ], 'cart_subtotal' => array_sum( array_column( $contents, 'line_subtotal' ) ),
		];
		$rates = [];
		foreach ( WC_Shipping_Zones::get_zone_matching_package( $package )->get_shipping_methods( true ) as $method ) {
			// Core free shipping checks the live shopper's entire cart. Evaluate the
			// zone's threshold and coupon for this recurring shipment independently.
			if ( 'free_shipping' === $method->id ) {
				$has_coupon = false;
				foreach ( $coupons as $code ) {
					$has_coupon = $has_coupon || ( new \WC_Coupon( $code ) )->get_free_shipping();
				}
				$minimum = (float) ( 'yes' === $method->get_option( 'ignore_discounts' ) ? $package['cart_subtotal'] : $package['contents_cost'] ) >= (float) $method->get_option( 'min_amount' );
				$allowed = [ 'coupon' => $has_coupon, 'min_amount' => $minimum, 'either' => $has_coupon || $minimum, 'both' => $has_coupon && $minimum ];
				if ( ! ( $allowed[ $method->get_option( 'requires' ) ] ?? true ) ) {
					continue;
				}
				$method->calculate_shipping( $package );
				$rates += $method->rates;
			} else {
				$rates += $method->get_rates_for_package( $package );
			}
		}
		$rates = apply_filters( 'woocommerce_package_rates', $rates, $package );
		if ( ! $rates ) {
			throw new DomainException( __( 'No shipping method is available for this subscription at this address.', 'woocommerce-subscriptions-lite' ) );
		}
		if ( is_array( $options ) ) {
			foreach ( $rates as $id => $rate ) {
				$options[ $id ] = $rate->get_label() . ' (' . wp_strip_all_tags( wc_price( $rate->get_cost() ) ) . ')';
			}
		}
		$rate = $rates[ $preferred ] ?? reset( $rates );
		$tax_class = get_option( 'woocommerce_shipping_tax_class', 'inherit' );
		if ( 'inherit' === $tax_class ) {
			$classes = array_map( static function ( $line ) { return $line['data']->get_tax_class(); }, $contents );
			$tax_class = (string) reset( $classes );
			if ( in_array( '', $classes, true ) ) {
				$tax_class = '';
			}
		}
		$rates_tax = wc_tax_enabled() ? WC_Tax::find_shipping_rates( [ 'tax_class' => $tax_class ] + $address ) : [];
		$taxes = $rate->get_taxes();
		if ( $taxes || ( isset( $method ) && 'taxable' === ( WC_Shipping_Zones::get_shipping_method( $rate->get_instance_id() )->tax_status ?? '' ) ) ) {
			$taxes = WC_Tax::calc_shipping_tax( $rate->get_cost(), $rates_tax );
		}
		return [[ 'rate_id' => $rate->get_id(), 'method_id' => $rate->get_method_id(), 'instance_id' => $rate->get_instance_id(), 'name' => $rate->get_label(), 'total' => $rate->get_cost(), 'taxes' => $taxes ]];
	}

	public static function totals( array $items, array $shipping_lines ): array {
		$subtotal = $total = $tax = $shipping = 0.0;
		foreach ( $items as $item ) {
			$subtotal += (float) $item['subtotal'];
			$total += (float) $item['total'];
			$tax += array_sum( $item['taxes']['total'] ?? [] );
		}
		foreach ( $shipping_lines as $line ) {
			$shipping += (float) $line['total'];
			$tax += array_sum( $line['taxes'] ?? [] );
		}
		$decimals = wc_get_price_decimals();
		return [ 'items' => $items, 'shipping_lines' => $shipping_lines,
			'billing_total' => wc_format_decimal( $total + $tax + $shipping, $decimals ), 'tax_total' => wc_format_decimal( $tax, $decimals ),
			'shipping_total' => wc_format_decimal( $shipping, $decimals ), 'discount_total' => wc_format_decimal( $subtotal - $total, $decimals ) ];
	}

	public static function save_shipping( ContractLock $lock, array $shipping_lines ): void {
		Contracts::update_meta( $lock->get_contract_id(), Package::EXTENSION_SLUG, self::SHIPPING_META, $shipping_lines, null, $lock );
	}

	public static function get_shipping( int $contract_id ): array {
		$lines = Contracts::get_meta( $contract_id, self::SHIPPING_META, true );
		return is_array( $lines ) ? $lines : [];
	}

	public static function add_shipping( WC_Order $order, array $lines ): void {
		foreach ( $lines as $saved ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_method_id( $saved['method_id'] );
			$item->set_method_title( $saved['name'] );
			$item->set_instance_id( $saved['instance_id'] );
			$item->set_total( $saved['total'] );
			$item->set_taxes( [ 'total' => $saved['taxes'] ] );
			$order->add_item( $item );
		}
	}

	public static function unpaid_quote( WC_Order $order, ContractView $contract, array $shipping, array $billing ): array {
		$items = [];
		foreach ( $order->get_items() as $line ) {
			$items[] = [ 'item_name' => $line->get_name(), 'item_type' => 'line_item', 'product_id' => $line->get_product_id(), 'variation_id' => $line->get_variation_id(), 'quantity' => $line->get_quantity(), 'subtotal' => $line->get_subtotal(), 'total' => $line->get_total(), 'taxes' => $line->get_taxes() ];
		}
		return self::calculate( $contract, $items, $shipping, $billing );
	}

	public static function refresh_order( WC_Order $order, ContractView $contract ): void {
		if ( $order->is_paid() ) {
			return;
		}
		$addresses = $contract->get_addresses() ?? [];
		$quote = self::unpaid_quote( $order, $contract, $addresses['shipping'] ?? [], $addresses['billing'] ?? [] );
		foreach ( [ 'tax', 'shipping' ] as $type ) {
			foreach ( $order->get_items( $type ) as $id => $line ) {
				$order->remove_item( $id );
			}
		}
		foreach ( $contract->get_addresses() ?? [] as $type => $address ) {
			$order->set_address( $address, $type );
		}
		$rows = array_values( $quote['items'] );
		foreach ( array_values( $order->get_items() ) as $index => $line ) {
			$line->set_taxes( $rows[ $index ]['taxes'] );
			$line->save();
		}
		self::add_shipping( $order, $quote['shipping_lines'] );
		$order->update_taxes();
		$order->calculate_totals( false );
	}
}
