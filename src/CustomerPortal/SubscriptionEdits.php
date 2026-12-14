<?php
/** Recurring order edits, previewed at the store's shipping and tax rates. */
namespace Automattic\WooCommerce\SubscriptionsLite\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\AddressFields;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\CouponTerms;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingDay;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote;

defined( 'ABSPATH' ) || exit;

final class SubscriptionEdits {
	public static function fields( ContractView $c, string $action ): void {
		$addresses = $c->get_addresses() ?? [];
		foreach ( [ 'billing', 'shipping' ] as $type ) {
			if ( 'shipping' === $type && ! self::needs_shipping( $c ) ) { continue; }
			echo '<details><summary>' . esc_html( ucfirst( $type ) . ' address' ) . '</summary>';
			foreach ( AddressFields::FIELDS as $field ) {
				if ( 'shipping' === $type && in_array( $field, [ 'email', 'phone' ], true ) ) { continue; }
				$name = 'addresses[' . $type . '][' . $field . ']';
				echo '<p><label>' . esc_html( ucfirst( str_replace( '_', ' ', $field ) ) );
				if ( 'country' === $field ) {
					echo '<select name="' . esc_attr( $name ) . '"><option value=""></option>';
					foreach ( WC()->countries->get_countries() as $code => $label ) {
						echo '<option value="' . esc_attr( $code ) . '" ' . selected( $code, $addresses[ $type ][ $field ] ?? '', false ) . '>' . esc_html( $label ) . '</option>';
					}
					echo '</select>';
				} else {
					echo ' <input name="' . esc_attr( $name ) . '" value="' . esc_attr( $addresses[ $type ][ $field ] ?? '' ) . '">';
				}
				echo '</label></p>';
			}
			echo '</details>';
		}
		if ( 'edit' !== $action ) { return; }
		$schedule = Contracts::get_meta( $c->get_id(), CouponTerms::META, true );
		if ( ! empty( $schedule['coupons'] ) ) {
			echo '<p><label>Remove coupon <select name="remove_coupon"><option value="">Keep coupons</option>';
			foreach ( array_keys( $schedule['coupons'] ) as $code ) { echo '<option value="' . esc_attr( $code ) . '">' . esc_html( $code ) . '</option>'; }
			echo '</select></label></p>';
		}
		echo '<h4>Recurring items</h4><p>Set quantity to zero to remove a product. Leave the new product price blank to use its current price.</p>';
		foreach ( array_values( $c->get_items() ?? [] ) as $i => $row ) {
			$qty = (float) $row['quantity'];
			echo '<p>' . esc_html( $row['item_name'] ) . ' <label>Quantity <input type="number" min="0" name="qty[' . $i . ']" value="' . esc_attr( $qty ) . '"></label> <label>Unit price <input type="number" step="any" min="0" name="price[' . $i . ']" value="' . esc_attr( wc_format_decimal( (float) $row['total'] / max( 1, $qty ) ) ) . '"></label></p>';
		}
		echo '<p><label>Add product or variation ID <input type="number" min="1" name="add_product"></label> <label>Quantity <input type="number" min="1" name="add_qty" value="1"></label> <label>Unit price <input type="number" step="any" min="0" name="add_price"></label></p>';
		$terms = ContractTerms::get_billing_terms_for( $c );
		if ( $terms ) {
			echo '<label>Bill every <input type="number" name="interval" min="1" value="' . esc_attr( $terms->get_interval() ) . '"></label> <label>Unit <select name="period">';
			foreach ( [ 'day','week','month','year' ] as $p ) {
				echo '<option ' . selected( $terms->get_period(), $p, false ) . '>' . esc_html( $p ) . '</option>';
			}
			echo '</select></label>';
		}
		if ( 'active' === $c->get_status() && $c->get_next_payment_gmt() ) {
			echo '<p><label>New renewal date (store time, optional) <input type="date" name="next_date"></label></p>';
		}
		if ( 'payment-pending' === $c->get_status() ) { echo '<p>The current payment is processing. Changes apply from the next renewal.</p>'; }
	}

	public static function needs_shipping( ContractView $c ): bool {
		foreach ( $c->get_items() ?? [] as $row ) {
			$p = wc_get_product( $row['variation_id'] ?: $row['product_id'] );
			if ( $p && $p->needs_shipping() ) { return true; }
		}
		return false;
	}

	public static function date_gmt( string $date ): string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $date || $d->getTimestamp() <= time() ) {
			throw new \DomainException( 'Choose a future date in the store time zone.' );
		}
		return gmdate( 'Y-m-d H:i:s', $d->getTimestamp() );
	}

	public static function addresses( ContractView $c, array $data, ?array $shared = null ): array {
		$addresses = [];
		foreach ( $c->get_addresses() ?? [] as $type => $row ) {
			$addresses[ $type ] = array_intersect_key( $row, array_flip( AddressFields::FIELDS ) );
		}
		foreach ( $shared ?? ( $data['addresses'] ?? [] ) as $type => $row ) {
			if ( ! in_array( $type, [ 'billing', 'shipping' ], true ) || ! is_array( $row ) || ( 'shipping' === $type && ! self::needs_shipping( $c ) ) ) { continue; }
			$row = array_intersect_key( $row, array_flip( AddressFields::FIELDS ) );
			$row = array_merge( $addresses[ $type ] ?? [], $row );
			if ( ! array_filter( $row ) ) { continue; }
			if ( array_map( 'strval', $row ) == array_map( 'strval', $addresses[ $type ] ?? [] ) ) { continue; }
			$country = strtoupper( $row['country'] ?? '' );
			if ( ! isset( WC()->countries->get_countries()[ $country ] ) ) { throw new \DomainException( 'Select a valid address country.' ); }
			$fields = WC()->countries->get_address_fields( $country, $type . '_' );
			foreach ( $fields as $key => $field ) {
				$k = substr( $key, strlen( $type ) + 1 );
				if ( ! empty( $field['required'] ) && empty( $row[ $k ] ) ) {
					throw new \DomainException( sprintf( '%s address requires %s.', ucfirst( $type ), $field['label'] ?? $k ) );
				}
			}
			if ( ! empty( $row['email'] ) && ! is_email( $row['email'] ) ) { throw new \DomainException( 'Enter a valid billing email address.' ); }
			$addresses[ $type ] = $row;
		}
		return $addresses;
	}

	public static function quote( ContractView $c, string $action, array $data ): array {
		$addresses = self::addresses( $c, $data );
		$rows = [];
		foreach ( array_values( $c->get_items() ?? [] ) as $i => $row ) {
			$row = array_intersect_key( $row, array_flip( [ 'product_id','variation_id','item_name','item_type','quantity','subtotal','total','tax_total','meta' ] ) );
			if ( 'edit' === $action && isset( $data['qty'][ $i ] ) ) {
				$q = $data['qty'][ $i ];
				$p = $data['price'][ $i ] ?? '';
				if ( ! is_numeric( $q ) || (int) $q != $q || $q < 0 || ! is_numeric( $p ) || $p < 0 ) { throw new \DomainException( 'Enter a valid quantity and price.' ); }
				if ( 0 === (int) $q ) { continue; }
				if ( (float) $q !== (float) $row['quantity'] || abs( (float) $row['total'] / $row['quantity'] - (float) $p ) > 0.000001 ) {
					$row['quantity'] = (int) $q;
					$row['subtotal'] = $row['total'] = wc_format_decimal( (float) $p * $q );
				}
			}
			$rows[] = $row;
		}
		if ( 'edit' === $action && ! empty( $data['add_product'] ) ) {
			$p = wc_get_product( absint( $data['add_product'] ) );
			if ( ! $p || ! $p->is_purchasable() || $p->is_type( [ 'variable', 'grouped','external' ] ) ) { throw new \DomainException( 'Choose a purchasable product or a specific variation.' ); }
			$qty = (int) ( $data['add_qty'] ?? 1 );
			$unit = '' !== ( $data['add_price'] ?? '' ) ? $data['add_price'] : wc_get_price_excluding_tax( $p );
			if ( $qty < 1 || ! is_numeric( $unit ) || $unit < 0 ) { throw new \DomainException( 'Enter a valid quantity and price for the new product.' ); }
			$rows[] = [ 'product_id' => $p->get_parent_id() ?: $p->get_id(), 'variation_id' => $p->get_parent_id() ? $p->get_id() : null, 'item_name' => $p->get_name(), 'quantity' => $qty, 'total' => wc_format_decimal( $unit * $qty ), 'subtotal' => wc_format_decimal( $unit * $qty ) ];
		}
		if ( ! $rows ) { throw new \DomainException( 'Keep at least one product on the subscription.' ); }
		$remove = 'edit' === $action ? (string) ( $data['remove_coupon'] ?? '' ) : '';
		if ( '' !== $remove ) { $rows = CouponTerms::remove_from_quote( $c, $remove, $rows ); }
		$shipping = $addresses['shipping'] ?? [];
		if ( ! empty( $data['rates'][ $c->get_id() ] ) ) { $shipping['rate_id'] = $data['rates'][ $c->get_id() ]; }
		$quote = ContractQuote::calculate( $c, $rows, $shipping, $addresses['billing'] ?? [] );
		$quote['removed_coupon'] = $remove;
		$quote['addresses'] = $addresses;
		if ( 'past-due' === $c->get_status() ) {
			$cycle = Cycles::get_latest( $c->get_id() );
			$order = $cycle && $cycle->get_order_id() ? wc_get_order( $cycle->get_order_id() ) : null;
			if ( $order && $order->needs_payment() ) {
				$unpaid = ContractQuote::unpaid_quote( $order, $c, $addresses['shipping'] ?? [], $addresses['billing'] ?? [] );
				$quote['unpaid_before'] = $order->get_total();
				$quote['unpaid_after'] = $unpaid['billing_total'];
			}
		}
		if ( 'edit' === $action && ! empty( $data['next_date'] ) ) {
			if ( 'active' !== $c->get_status() ) { throw new \DomainException( 'A renewal date can only be moved on a running subscription.' ); }
			$quote['next_payment_gmt'] = self::date_gmt( $data['next_date'] );
		}
		if ( 'edit' === $action && isset( $data['period'], $data['interval'] ) ) {
			$snap = ContractTerms::get_snapshot_for( $c );
			$terms = $snap ? $snap->get_billing_terms() : null;
			if ( $terms && ( $terms->get_period() !== $data['period'] || $terms->get_interval() !== (int) $data['interval'] ) ) {
				$saved = $snap->to_payload();
				$saved['billing_policy']['period'] = $data['period'];
				$saved['billing_policy']['interval'] = (int) $data['interval'];
				if ( ! BillingTerms::is_billable( $saved['billing_policy'] ) ) { throw new \DomainException( 'Choose a valid billing frequency.' ); }
				$quote['plan_payload'] = $saved;
			}
		}
		return $quote;
	}

	public static function save( ContractView $c, array $quote, $lock, string $action ): ContractView {
		$fields = array_intersect_key( $quote, array_flip( [ 'billing_total','shipping_total','tax_total','discount_total','addresses','items','next_payment_gmt' ] ) );
		if ( isset( $quote['plan_payload'] ) ) {
			$s = Contracts::add_snapshot( $c->get_id(), [ 'extension_slug' => Package::EXTENSION_SLUG, 'type' => 'plan', 'parent_id' => $c->get_selling_plan_id(), 'schema_version' => 1, 'payload' => $quote['plan_payload'] ], $lock );
			$fields['plan_snapshot_id'] = $s->get_id();
		}
		$result = Contracts::update( $c->get_id(), $fields + [ 'extension_slug' => Package::EXTENSION_SLUG ], $lock );
		if ( ! $result ) { throw new \RuntimeException( 'The subscription could not be saved.' ); }
		if ( isset( $fields['next_payment_gmt'] ) ) {
			$s = \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle::state( $c->get_id() );
			unset( $s['skip_until'], $s['paid_until'], $s['bank_due'] );
			\Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle::save( $lock, $s );
			BillingDay::store( $lock, (int) substr( $fields['next_payment_gmt'], 8, 2 ) );
		}
		ContractQuote::save_shipping( $lock, $quote['shipping_lines'] ?? [] );
		CouponTerms::save_edit( $result, $lock, $quote, $quote['removed_coupon'] ?? '' );
		if ( 'past-due' === $c->get_status() && self::clean_addresses( $c ) !== self::clean_addresses( $result ) ) {
			$cycle = Cycles::get_latest( $c->get_id() );
			$order = $cycle && $cycle->get_order_id() ? wc_get_order( $cycle->get_order_id() ) : null;
			if ( $order && $order->needs_payment() ) { ContractQuote::refresh_order( $order, $result ); }
		}
		$payload = [ 'before' => $c->get_billing_total(), 'after' => $result->get_billing_total(), 'old_addresses' => self::clean_addresses( $c ), 'new_addresses' => self::clean_addresses( $result ), 'before_items' => $c->get_items(), 'after_items' => $result->get_items(), 'date' => $result->get_next_payment_gmt() ];
		$event = 'edit' === $action ? 'terms-changed' : 'address-changed';
		History::add( $result, $event, [ 'payload' => $payload ] );
		return $result;
	}

	public static function clean_addresses( ContractView $c ): array {
		$rows = [];
		foreach ( $c->get_addresses() ?? [] as $type => $values ) {
			$rows[ $type ] = array_filter( array_intersect_key( $values, array_flip( AddressFields::FIELDS ) ), static function( $v ) { return null !== $v && '' !== $v; } );
		}
		return $rows;
	}
}
