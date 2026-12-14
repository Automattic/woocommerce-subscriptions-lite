<?php
/** Subscription plans on a merchant-created order and optional lifecycle prompts. */
namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PriceCalculator;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionControls;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

final class OrderTools {
	public static function register(): void {
		add_action( 'woocommerce_admin_order_data_after_order_details', [ self::class, 'fields' ] );
		add_action( 'woocommerce_before_order_object_save', [ self::class, 'save' ], 5 );
		add_action( 'woocommerce_order_status_changed', [ self::class, 'status_change' ], 20, 4 );
	}

	public static function fields( $order ): void {
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) { return; }
		$prompt = $order->get_meta( '_wcsl_status_prompt' );
		if ( is_array( $prompt ) ) {
			foreach ( $prompt as $id => $action ) {
				echo '<p>Also ' . esc_html( $action ) . ' subscription <a href="' . esc_url( add_query_arg( 'manage', $action, SubscriptionControls::url( $id, true ) ) ) . '">#' . absint( $id ) . '</a>?</p>';
			}
		}
		if ( ! $order->is_editable() || \Automattic\WooCommerce\SubscriptionsLite\Launch::pro_active() ) { return; }
		$resolver = new ProductPlanResolver();
		foreach ( $order->get_items() as $line ) {
			$product = $line->get_product();
			if ( ! $product ) { continue; }
			$plans = $resolver->get_plans_for_product( $product->get_id() );
			$current = (int) $line->get_meta( CartPlanHooks::SELLING_PLAN_ID_KEY );
			if ( ! $plans && ! $current ) { continue; }
			echo '<p><label>' . esc_html( $line->get_name() ) . ': <select name="wcsl_order_plan[' . absint( $line->get_id() ) . ']">';
			if ( ! $resolver->needs_plan( $product->get_id() ) ) { echo '<option value="0">One-time purchase</option>'; }
			$found = false;
			foreach ( $plans as $plan ) {
				$found = $found || $current === $plan->get_id();
				echo '<option value="' . absint( $plan->get_id() ) . '" ' . selected( $current, $plan->get_id(), false ) . '>' . esc_html( $plan->get_name() ) . '</option>';
			}
			if ( $current && ! $found ) { echo '<option selected value="' . absint( $current ) . '">Saved terms (existing line)</option>'; }
			echo '</select></label></p>';
		}
		wp_nonce_field( 'wcsl_order_plans_' . $order->get_id(), 'wcsl_order_nonce' );
		echo '<p class="description">Assign a customer and save the order before sending the payment link. Marking a subscription order paid by hand creates subscriptions without a saved payment method. The subscriber will be asked to add one before renewal.</p>';
	}

	public static function save( $order ): void {
		if ( ! $order instanceof \WC_Order || empty( $_POST['wcsl_order_plan'] ) || empty( $_POST['wcsl_order_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcsl_order_nonce'] ) ), 'wcsl_order_plans_' . $order->get_id() ) || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) { return; }
		// Once a payment has been recorded its lines and snapshots are immutable.
		if ( $order->get_date_paid( 'edit' ) && ! array_key_exists( 'status', $order->get_changes() ) ) { return; }
		$selection = wc_clean( wp_unslash( $_POST['wcsl_order_plan'] ) );
		unset( $_POST['wcsl_order_plan'] );
		$resolver = new ProductPlanResolver();
		$updates = [];
		$count = 0;
		foreach ( $order->get_items() as $line ) {
			$old = (int) $line->get_meta( CartPlanHooks::SELLING_PLAN_ID_KEY );
			$id = isset( $selection[ $line->get_id() ] ) ? absint( $selection[ $line->get_id() ] ) : $old;
			$product = $line->get_product();
			if ( $id ) { ++$count; }
			if ( $id === $old && ( $id || ! $product || ! $resolver->needs_plan( $product->get_id() ) ) ) { continue; }
			if ( ! $product || ( ! $id && $resolver->needs_plan( $product->get_id() ) ) || ( $id && ! $resolver->is_plan_applicable_to_product( $id, $product->get_id() ) ) ) { throw new \WC_Data_Exception( 'invalid_subscription_plan', 'Choose an available plan for each subscription product.' ); }
			$updates[] = [ $line, $id, $product ];
		}
		if ( $count && ( ! $order->get_customer_id() || ( 'yes' !== get_option( 'wcsl_mixed_cart', 'yes' ) && count( $order->get_items() ) > 1 ) ) ) { throw new \WC_Data_Exception( 'invalid_subscription_order', 'Assign an existing customer. When mixed carts are disabled a subscription order may contain only one line.' ); }
		foreach ( $updates as [ $line, $id, $product ] ) {
			$line->delete_meta_data( CartPlanHooks::SELLING_PLAN_ID_KEY );
			$line->delete_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY );
			$base = wc_get_price_excluding_tax( $product );
			$total = $base * $line->get_quantity();
			if ( $id ) {
				$plan = $resolver->get_line_plan( $id );
				$line->add_meta_data( CartPlanHooks::SELLING_PLAN_ID_KEY, $id );
				$line->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $plan )->to_array() );
				$total = PriceCalculator::for_plan( $plan )->line_total( $base, $line->get_quantity() );
			}
			$line->set_subtotal( $base * $line->get_quantity() );
			$line->set_total( $total );
			$line->save();
		}
		if ( $updates ) { $order->calculate_totals(); }
	}

	public static function status_change( $order_id, $old, $new, $order ): void {
		if ( ! is_admin() || ! current_user_can( 'edit_shop_order', $order_id ) ) { return; }
		$action = '';
		if ( in_array( $old, wc_get_is_paid_statuses(), true ) && 'on-hold' === $new ) { $action = 'suspend'; }
		if ( 'on-hold' === $old && in_array( $new, wc_get_is_paid_statuses(), true ) ) { $action = 'resume'; }
		$prompts = [];
		if ( $action ) {
			$ids = [];
			foreach ( Contracts::find_by_origin_order( $order_id ) as $view ) { $ids[] = $view->get_id(); }
			foreach ( Contracts::find_cycles_by_order( $order_id ) as $cycle ) { $ids[] = $cycle->get_contract_id(); }
			foreach ( array_unique( $ids ) as $id ) {
				$c = Contracts::get( $id );
				if ( ! $c || Package::EXTENSION_SLUG !== $c->get_extension_slug() || ! in_array( $action, SubscriptionLifecycle::available( $c, true ), true ) ) { continue; }
				$latest = $c->get_origin_order_id();
				foreach ( Contracts::get_cycles( $id, 100, 0 ) as $cycle ) {
					if ( $cycle->get_order_id() && 'billed' === $cycle->get_status() ) { $latest = $cycle->get_order_id(); break; }
				}
				if ( $latest === $order_id ) { $prompts[ $id ] = $action; }
			}
		}
		$order->update_meta_data( '_wcsl_status_prompt', $prompts );
		$order->save_meta_data();
	}
}
