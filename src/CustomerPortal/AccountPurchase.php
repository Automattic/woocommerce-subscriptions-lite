<?php
/** Purchase again directly from an expired subscription. */
namespace Automattic\WooCommerce\SubscriptionsLite\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Payments;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;

defined( 'ABSPATH' ) || exit;

final class AccountPurchase {
	/** One offer per compatible cadence and length, with each product's own current price policy. */
	private static function offers( ContractView $contract ): array {
		if ( 'expired' !== $contract->get_status() || ! RenewalGateways::has_enabled_renewal_gateway() || \Automattic\WooCommerce\SubscriptionsLite\Launch::pro_active() ) { return []; }
		$resolver = new ProductPlanResolver();
		$shared = null;
		foreach ( $contract->get_items() ?? [] as $index => $item ) {
			$product = wc_get_product( $item['variation_id'] ?: $item['product_id'] );
			if ( ! $product || ! $product->is_purchasable() || 'publish' !== $product->get_status() || ! $product->is_in_stock() || ! $product->has_enough_stock( $item['quantity'] ) ) { return []; }
			$current = [];
			foreach ( $resolver->get_plans_for_product( $product->get_id() ) as $plan ) {
				$terms = PlanSnapshot::from_plan( $plan )->get_billing_terms();
				if ( ! $terms ) { continue; }
				$key = implode( '-', [ $terms->get_interval(), $terms->get_period(), $terms->get_max_cycles() ] );
				if ( ! isset( $current[ $key ] ) || $plan->get_id() === $contract->get_selling_plan_id() ) { $current[ $key ] = $plan; }
			}
			if ( null === $shared ) { $shared = array_fill_keys( array_keys( $current ), [] ); }
			$shared = array_intersect_key( $shared, $current );
			foreach ( $shared as $key => $lines ) { $shared[ $key ][ $index ] = $current[ $key ]; }
		}
		$offers = [];
		foreach ( $shared ?? [] as $lines ) { $offers[ reset( $lines )->get_id() ] = $lines; }
		return $offers;
	}

	public static function plans( ContractView $contract ): array {
		return array_map( static function( $lines ) { return reset( $lines ); }, self::offers( $contract ) );
	}

	public static function fields( ContractView $contract ): void {
		$old = ContractTerms::get_billing_terms_for( $contract );
		echo '<p><label>Renewal frequency <select name="plan">';
		foreach ( self::plans( $contract ) as $id => $plan ) {
			$terms = PlanSnapshot::from_plan( $plan )->get_billing_terms();
			$selected = $old && $old->get_interval() === $terms->get_interval() && $old->get_period() === $terms->get_period() && $old->get_max_cycles() === $terms->get_max_cycles();
			$label = sprintf( 'Every %d %s(s), %s', $terms->get_interval(), $terms->get_period(), $terms->get_max_cycles() ? $terms->get_max_cycles() . ' payments' : 'until cancelled' );
			echo '<option value="' . absint( $id ) . '" ' . selected( $selected, true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label></p>';
	}

	public static function quote( ContractView $c, array $data ): array {
		$lines = self::offers( $c )[ absint( $data['plan'] ?? 0 ) ] ?? [];
		$plan = reset( $lines );
		if ( ! $plan ) { throw new \DomainException( 'The products no longer share an available plan.' ); }
		$rows = [];
		foreach ( $c->get_items() as $index => $item ) {
			$calc = PriceCalculator::for_plan( $lines[ $index ] );
			$product = wc_get_product( $item['variation_id'] ?: $item['product_id'] );
			$base = wc_get_price_excluding_tax( $product );
			$rows[] = [ 'product_id' => $item['product_id'], 'variation_id' => $item['variation_id'], 'item_name' => $product->get_name(), 'quantity' => $item['quantity'], 'subtotal' => $base * $item['quantity'], 'total' => $calc->line_total( $base, $item['quantity'] ) ];
		}
		$addresses = SubscriptionEdits::addresses( $c, $data );
		$shipping = $addresses['shipping'] ?? [];
		if ( ! empty( $data['rates'][ $c->get_id() ] ) ) { $shipping['rate_id'] = $data['rates'][ $c->get_id() ]; }
		$q = ContractQuote::calculate( $c, $rows, $shipping, $addresses['billing'] ?? [] );
		$q['addresses'] = $addresses;
		return [ 'quote' => $q, 'plan' => $plan->get_id(), 'terms' => PlanSnapshot::from_plan( $plan )->to_array() ];
	}

	public static function describe( ContractView $c, array $args ): string {
		$t = PlanSnapshot::from_plan( self::plans( $c )[ $args['plan'] ] )->get_billing_terms();
		$amount = html_entity_decode( wp_strip_all_tags( wc_price( $args['quote']['billing_total'], [ 'currency' => $c->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' );
		return sprintf( 'Start a new subscription. Pay %s today and every %d %s(s), %s. First renewal: %s. Your expired subscription stays ended.', $amount, $t->get_interval(), $t->get_period(), $t->get_max_cycles() ? 'for ' . $t->get_max_cycles() . ' payments' : 'until cancelled', $t->get_first_renewal_from( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'M j, Y' ) );
	}

	public static function link_orders( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->is_paid() || ! $order->get_meta( '_wcsl_subscribed_again_from' ) ) { return; }
		$old = Contracts::get_for_customer( (int) $order->get_meta( '_wcsl_subscribed_again_from' ), $order->get_customer_id() );
		if ( ! $old ) { return; }
		foreach ( Contracts::find_by_origin_order( $order_id ) as $new ) {
			\Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History::add( $new, 'subscribed-again', [ 'creation_key'=>'source-' . $old->get_id(), 'payload'=>[ 'previous_subscription'=>$old->get_id() ] ] );
			\Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History::add( $old, 'subscribed-again', [ 'creation_key'=>'new-' . $new->get_id(), 'payload'=>[ 'new_subscription'=>$new->get_id() ] ] );
		}
	}

	public static function confirm( ContractView $c, array $args, string $shown, bool $checked, ?bool &$paid = null ): string {
		$recheck = self::quote( $c, [ 'plan' => $args['plan'], 'addresses' => $args['quote']['addresses'], 'rates' => [ $c->get_id() => $args['quote']['shipping_lines'][0]['rate_id'] ?? '' ] ] );
		if ( $recheck['quote'] !== $args['quote'] || $recheck['terms'] !== $args['terms'] ) { throw new \DomainException( 'Availability, prices or shipping changed. Please review the purchase again.' ); }
		$t = SubscriptionControls::tokens( $c->get_customer_id() )[ $args['token'] ] ?? null;
		if ( ! $t ) { throw new \DomainException( 'Select a current payment method.' ); }
		$q = $args['quote'];
		$order = wc_create_order( [ 'customer_id' => $c->get_customer_id(), 'created_via' => 'my-account' ] );
		if ( is_wp_error( $order ) ) { throw new \RuntimeException( $order->get_error_message() ); }
		foreach ( $q['addresses'] as $type => $row ) { $order->set_address( $row, $type ); }
		$order->set_currency( $c->get_currency() );
		$order->update_meta_data( '_wcsl_subscribed_again_from', $c->get_id() );
		foreach ( $q['items'] as $row ) {
			$line = new \WC_Order_Item_Product();
			$line->set_props( [ 'name' => $row['item_name'] ] + array_intersect_key( $row, array_flip( [ 'product_id','variation_id','subtotal','total','quantity','taxes' ] ) ) );
			$line->add_meta_data( CartPlanHooks::SELLING_PLAN_ID_KEY, $args['plan'] );
			$line->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, $args['terms'] );
			$order->add_item( $line );
		}
		ContractQuote::add_shipping( $order, $q['shipping_lines'] );
		$order->set_payment_method( $t->get_gateway_id() );
		$order->set_payment_method_title( $t->get_display_name() );
		$order->add_payment_token( $t );
		$order->update_taxes();
		$order->calculate_totals( false );
		Agreement::capture_account_order( $order, $shown, 'Subscribe again', $checked );
		$order->save();
		if ( $order->get_total() == 0 ) { $order->payment_complete(); }
		else { Payments::process_scheduled_payment( $order ); }
		$order = wc_get_order( $order->get_id() );
		$paid = $order->is_paid();
		if ( ! $paid ) { return $order->needs_payment() ? $order->get_checkout_payment_url() : $order->get_view_order_url(); }
		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		return $contracts ? SubscriptionControls::url( reset( $contracts )->get_id(), false ) : $order->get_view_order_url();
	}
}
