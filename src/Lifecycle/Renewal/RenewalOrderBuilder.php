<?php
/**
 * RenewalOrderBuilder - builds the order that bills one renewal cycle of a Lite contract.
 *
 * The order carries the contract's recurring lines, addresses and payment method, the
 * gateway data of the origin order (its meta minus per-order keys, and its payment
 * tokens) so the gateway can charge it off-session, and BOGO bonus units for the cycle.
 * The total is the contract's billing total. The order is returned as a saved draft: the
 * caller links it to the cycle first and only then makes it a live pending order.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\AddressFields;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Throwable;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote;
use WC_Meta_Data;
use WC_Order;
use WC_Order_Item_Product;
use WC_Payment_Token;
use WC_Payment_Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * Renewal order builder.
 */
final class RenewalOrderBuilder {

	/**
	 * `created_via` of Lite renewal orders: how settlement recognises its own orders.
	 */
	public const CREATED_VIA = 'woocommerce_subscriptions_lite_renewal';

	/**
	 * Build the draft renewal order for `$cycle` of `$contract`.
	 *
	 * @param ContractView                     $contract     The contract being renewed (read with its items and addresses).
	 * @param CycleView                        $cycle        The cycle the order bills.
	 * @param array<int, array<string, mixed>> $billed_items The items the cycle bills ({@see self::get_billed_items()}).
	 * @return WC_Order|null The saved `checkout-draft` order; null when it could not be built (logged).
	 */
	public function build( ContractView $contract, CycleView $cycle, array $billed_items ): ?WC_Order {
		$contract_id = $contract->get_id();
		$order       = wc_create_order(
			[
				'customer_id' => (int) $contract->get_customer_id(),
				'status'      => OrderStatus::CHECKOUT_DRAFT,
				'created_via' => self::CREATED_VIA,
			]
		);

		if ( is_wp_error( $order ) ) {
			$this->log_error( sprintf( 'wc_create_order() failed for contract %d: %s', $contract_id, $order->get_error_message() ), $contract_id );
			return null;
		}

		try {
			$order->set_currency( $cycle->get_currency() );
			$order->set_payment_method( (string) $contract->get_payment_method() );
			$order->set_payment_method_title( (string) $contract->get_payment_method_title() );
			$this->set_addresses( $order, $contract );
			$this->add_lines( $order, $billed_items );
			ContractQuote::add_shipping( $order, ContractQuote::get_shipping( $contract_id ) );
			$order->update_taxes();
			$order->calculate_totals( false );
			$agreed = wc_format_decimal( $contract->get_billing_total(), wc_get_price_decimals() );
			$delta = wc_format_decimal( (float) $agreed - (float) $order->get_total(), wc_get_price_decimals() );
			if ( 0.0 !== (float) $delta ) {
				// Older contracts can carry a negotiated total separately from their lines.
				$adjustment = new \WC_Order_Item_Fee();
				$adjustment->set_name( __( 'Agreed subscription total adjustment', 'woocommerce-subscriptions-lite' ) );
				$adjustment->set_tax_status( 'none' );
				$adjustment->set_amount( $delta );
				$adjustment->set_total( $delta );
				$order->add_item( $adjustment );
				$order->calculate_totals( false );
				if ( $agreed !== wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) ) {
					throw new \RuntimeException( 'The renewal order could not be reconciled to the agreed subscription total.' );
				}
			}
			$this->copy_gateway_data( $order, $contract );
			$order->save();
		} catch ( Throwable $e ) {
			$this->log_error( sprintf( 'cannot build the renewal order for contract %d (a product may have been deleted): %s', $contract_id, $e->getMessage() ), $contract_id );
			$order->delete( true );
			return null;
		}

		return $order;
	}

	/**
	 * Copy the contract's billing and shipping addresses onto the order.
	 *
	 * @param WC_Order     $order    The renewal order.
	 * @param ContractView $contract The contract.
	 */
	private function set_addresses( WC_Order $order, ContractView $contract ): void {
		$addresses = $contract->get_addresses() ?? [];
		$fields    = array_flip( AddressFields::FIELDS );

		if ( isset( $addresses['billing'] ) ) {
			$order->set_billing_address( array_filter( array_intersect_key( $addresses['billing'], $fields ), 'is_string' ) );
		}
		if ( isset( $addresses['shipping'] ) ) {
			$order->set_shipping_address( array_filter( array_intersect_key( $addresses['shipping'], $fields ), 'is_string' ) );
		}
	}

	/**
	 * The contract's item rows with the quantity the cycle's order bills: BOGO bonus units of the
	 * contract's saved terms are added to it (money-neutral: the amounts stay the contract's).
	 *
	 * @param ContractView $contract The contract (read with its items).
	 * @param CycleView    $cycle    The cycle being billed.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_billed_items( ContractView $contract, CycleView $cycle ): array {
		$items = $contract->get_items() ?? [];
		$terms = ContractTerms::get_pricing_terms_for( $contract );
		if ( null === $terms || ! $terms->has_type( PricingTerms::TYPE_BOGO ) ) {
			return $items;
		}

		$calculator = new PriceCalculator( $terms );
		foreach ( $items as $index => $item ) {
			$quantity = (float) self::item_string( $item, 'quantity' );
			$bonus    = $calculator->bonus_quantity( $quantity, (int) $cycle->get_count() );
			if ( $bonus > 0 ) {
				$items[ $index ]['quantity'] = $quantity + $bonus;
			}
		}

		return $items;
	}

	/**
	 * Add one product line per billed item.
	 *
	 * @param WC_Order                         $order        The renewal order.
	 * @param array<int, array<string, mixed>> $billed_items The items the cycle bills.
	 */
	private function add_lines( WC_Order $order, array $billed_items ): void {
		foreach ( $billed_items as $item ) {
			$line = new WC_Order_Item_Product();
			$line->set_name( self::item_string( $item, 'item_name' ) );
			$product = wc_get_product( self::item_int( $item, 'product_id' ) );
			if ( $product ) {
				$line->set_product_id( $product->get_id() );
				$variation = self::item_int( $item, 'variation_id' );
				if ( $variation && wc_get_product( $variation ) ) {
					$line->set_variation_id( $variation );
				}
			}
			// The quantity passes through as is (zero and fractional are valid); the
			// woocommerce_stock_amount filter decides precision.
			$line->set_quantity( self::item_string( $item, 'quantity' ) ); // @phpstan-ignore argument.type (docblock-only int; fractional quantities are valid)
			$line->set_subtotal( self::item_string( $item, 'subtotal' ) );
			$line->set_total( self::item_string( $item, 'total' ) );
			$line->set_taxes( $item['taxes'] ?? [] );
			$line->set_backorder_meta();
			$order->add_item( $line );
		}
	}

	/**
	 * Use the contract's current, customer-owned instrument. Gateway adapters may
	 * add provider-specific data that their off-session requests require.
	 *
	 * @param WC_Order     $order    The renewal order.
	 * @param ContractView $contract The contract.
	 */
	private function copy_gateway_data( WC_Order $order, ContractView $contract ): void {
		$token_id = (int) $contract->get_payment_token_id();
		$token = $token_id ? WC_Payment_Tokens::get( $token_id ) : null;
		if ( $token && $token->get_user_id() === $contract->get_customer_id() && $token->get_gateway_id() === $contract->get_payment_method() ) {
			$order->add_payment_token( $token );
		}
		// Gateway-specific data belongs to its adapter. Never replay an origin
		// order's transaction ID, payment intent or a replaced payment method.
		do_action( 'woocommerce_subscriptions_lite_prepare_renewal_payment', $order, $contract, $token );
	}

	/**
	 * Read a contract-item field as a string, defaulting to empty when absent or non-scalar.
	 *
	 * @param array<string, mixed> $item The contract item row.
	 * @param string               $key  Field key.
	 */
	private static function item_string( array $item, string $key ): string {
		$value = $item[ $key ] ?? null;
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Read a contract-item field as an int, defaulting to 0 when absent or non-numeric.
	 *
	 * @param array<string, mixed> $item The contract item row.
	 * @param string               $key  Field key.
	 */
	private static function item_int( array $item, string $key ): int {
		$value = $item[ $key ] ?? null;
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Log an error under the Lite source.
	 *
	 * @param string $message     Message, without the class prefix.
	 * @param int    $contract_id Contract id.
	 */
	private function log_error( string $message, int $contract_id ): void {
		wc_get_logger()->error(
			'RenewalOrderBuilder: ' . $message,
			[
				'source'      => Package::EXTENSION_SLUG,
				'contract_id' => $contract_id,
			]
		);
	}
}
