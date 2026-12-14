<?php
/** Remove only Lite-owned records, and only under WooCommerce's explicit data-removal switch. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
if ( ! defined( 'WC_REMOVE_ALL_DATA' ) || true !== WC_REMOVE_ALL_DATA ) {
	return;
}
require_once __DIR__ . '/vendor/autoload.php';

global $wpdb;
// These order IDs come exclusively from contracts belonging to Lite. The
// agreement key is the one written by Lite at the original checkout.
$owned = \Automattic\WooCommerce\SubscriptionsEngine\Api\OwnerData::is_installed() ? \Automattic\WooCommerce\SubscriptionsLite\Launch::contracts() : [];
foreach ( $owned as $contract ) {
	$id = $contract->get_origin_order_id();
	if ( ! $id ) {
		continue;
	}
	$key = \Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement::ORDER_META;
	if ( function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $id );
		if ( $order && $order->meta_exists( $key ) ) {
			$order->delete_meta_data( $key );
			$order->save_meta_data();
		}
	} else {
		delete_post_meta( $id, $key );
		$table = $wpdb->prefix . 'wc_orders_meta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			$wpdb->delete( $table, [ 'order_id' => $id, 'meta_key' => $key ], [ '%d', '%s' ] );
		}
	}
}
\Automattic\WooCommerce\SubscriptionsEngine\Api\OwnerData::delete( 'woocommerce-subscriptions-lite' );
foreach ( [ 'wcsl_', 'woocommerce_wcsl_', 'woocommerce_subscriptions_lite_' ] as $prefix ) {
	$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
	foreach ( $options as $name ) { delete_option( $name ); }
}
foreach ( [ '_wcsl_plans_apply_mode','_wcsl_plans_plan_ids','_wcsl_plans_allow_one_time' ] as $key ) {
	delete_post_meta_by_key( $key );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', [], 'woocommerce-subscriptions-lite' );
}
