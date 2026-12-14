<?php
/** Shared projection for the subscriptions table, export and analytics. */
namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionControls;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;

defined( 'ABSPATH' ) || exit;

final class SubscriptionList {
	const EXPORT = 'woocommerce_subscriptions_lite_export';
	const BULK = 'woocommerce_subscriptions_lite_bulk';
	private static $rows;
	public static function register(): void {
		add_action( 'woocommerce_subscriptions_lite_event', [ self::class, 'clear_cache' ] );
		add_action( 'admin_post_' . self::EXPORT, [ self::class, 'export' ] );
		add_action( 'admin_post_' . self::BULK, [ BulkChanges::class, 'post' ] );
		add_action( 'load-post.php', [ self::class, 'confirm_product_trash' ] );
		add_action( 'load-edit.php', [ self::class, 'confirm_product_trash' ] );
		add_action( 'post_submitbox_misc_actions', [ self::class, 'product_warning' ] );
	}

	public static function clear_cache(): void { self::$rows = null; }

	public static function all(): array {
		if ( null !== self::$rows ) { return self::$rows; }
		$rows = [];
		for ( $offset = 0; ; $offset += 100 ) {
			$page = Contracts::list( [ 'limit' => 100, 'offset' => $offset ] );
			foreach ( $page as $c ) {
				if ( Package::EXTENSION_SLUG !== $c->get_extension_slug() || 'draft' === $c->get_status() ) { continue; }
				$c = Contracts::get( $c->get_id() );
				if ( ! $c ) { continue; }
				$rows[ $c->get_id() ] = $c;
			}
			if ( count( $page ) < 100 ) { break; }
		}
		self::$rows = $rows;
		return $rows;
	}

	public static function status( ContractView $c, ?array $state = null ): string {
		$s = $c->get_status();
		if ( 'active' === $s && ! empty( ( $state ?? SubscriptionLifecycle::state( $c->get_id() ) )['pause_at'] ) ) { return 'pauses-soon'; }
		return $s;
	}

	public static function next( ContractView $c ): ?string {
		$state = SubscriptionLifecycle::state( $c->get_id() );
		switch ( self::status( $c ) ) {
			case 'pauses-soon': return $state['pause_at'] ?? $c->get_next_payment_gmt();
			case 'pending-cancellation': case 'expired': case 'cancelled': return $c->get_end_gmt();
			case 'suspended': case 'paused': return $state['resume_at'] ?? null;
			case 'payment-pending': case 'past-due': return $c->get_last_attempt_gmt();
			default: return $c->get_next_payment_gmt() ?: $c->get_end_gmt();
		}
	}

	public static function filters( array $data ): array {
		return array_map( static function( $v ) { return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : ''; }, array_intersect_key( $data, array_flip( [ 'status','gateway','product','s','stock','missed','orderby','order','metric','period' ] ) ) );
	}

	public static function filtered( array $filter ): array {
		$rows = [];
		$search = strtolower( trim( $filter['s'] ?? '', "# \t" ) );
		$order_ids = [];
		if ( ctype_digit( $search ) ) {
			foreach ( Contracts::find_cycles_by_order( (int) $search ) as $cycle ) { $order_ids[] = $cycle->get_contract_id(); }
		}
		foreach ( self::all() as $id => $c ) {
			$s = self::status( $c );
			$view = $filter['status'] ?? '';
			if ( ( 'trash' === $s && 'trash' !== $view ) || ( $view && $view !== $s && !( 'active' === $view && in_array( $s, [ 'pauses-soon','pending-cancellation','payment-pending' ], true ) ) ) ) { continue; }
			$gateway = $c->get_payment_token_id() ? $c->get_payment_method() : 'none';
			if ( ! empty( $filter['gateway'] ) && $gateway !== $filter['gateway'] ) { continue; }
			$state = SubscriptionLifecycle::state( $id );
			if ( ! empty( $filter['stock'] ) && empty( $state['stock_due'] ) ) { continue; }
			if ( ! empty( $filter['missed'] ) && ( 'suspended' !== $s || ! Contracts::get_meta( $id, '_wcsl_missed_renewal', true ) ) ) { continue; }
			$items = $c->get_items() ?? [];
			if ( ! empty( $filter['product'] ) && ! in_array( (int) $filter['product'], array_map( 'intval', array_merge( array_column( $items, 'product_id' ), array_column( $items, 'variation_id' ) ) ), true ) ) { continue; }
			if ( $search ) {
				$user = get_userdata( $c->get_customer_id() );
				$haystack = strtolower( implode( ' ', array_merge( array_column( $items, 'item_name' ), [ $user->display_name ?? '', $user->user_email ?? '', $c->get_addresses()['billing']['email'] ?? '' ] ) ) );
				if ( false === strpos( $haystack, $search ) && $search !== (string) $id && $search !== (string) $c->get_origin_order_id() && ! in_array( $id, $order_ids, true ) ) { continue; }
			}
			if ( ! empty( $filter['metric'] ) && ! Analytics::matches( $c, $filter ) ) { continue; }
			$rows[] = $c;
		}
		$key = $filter['orderby'] ?? 'id';
		$direction = 'ASC' === strtoupper( $filter['order'] ?? '' ) ? 1 : -1;
		usort( $rows, static function( $a, $b ) use( $key, $direction ) {
			$read = static function( $c ) use( $key ) {
				switch( $key ) {
					case 'start': return $c->get_start_gmt();
					case 'last': return $c->get_last_payment_gmt();
					case 'next_payment': return self::next( $c );
					case 'total': return (float) $c->get_billing_total();
					default: return $c->get_id();
				}
			};
			return $direction * ( ( $read( $a ) <=> $read( $b ) ) ?: ( $a->get_id() <=> $b->get_id() ) );
		} );
		return $rows;
	}

	public static function cadence( ContractView $c ): string {
		$t = ContractTerms::get_billing_terms_for( $c );
		if ( ! $t ) { return ''; }
		$text = sprintf( 'every %d %s%s', $t->get_interval(), $t->get_period(), $t->get_interval() > 1 ? 's' : '' );
		return $t->get_max_cycles() ? $text . ' for ' . $t->get_max_cycles() . ' payments' : $text;
	}

	public static function filter_fields(): void {
		$f = self::filters( wp_unslash( $_GET ) );
		$methods = [ 'none' => 'No saved payment method' ];
		foreach ( self::all() as $c ) {
			if ( $c->get_payment_method() ) { $methods[ $c->get_payment_method() ] = ucfirst( $c->get_payment_method() ); }
		}
		echo '<label>Payment method <select name="gateway"><option value="">All</option>';
		foreach ( $methods as $value => $label ) { echo '<option value="' . esc_attr( $value ) . '" ' . selected( $value, $f['gateway'] ?? '', false ) . '>' . esc_html( $label ) . '</option>'; }
		echo '</select></label> <label>Product ID <input type="number" name="product" min="1" value="' . esc_attr( $f['product'] ?? '' ) . '"></label> ';
		foreach ( [ 'stock' => 'Waiting for stock', 'missed' => 'Missed while inactive' ] as $key => $label ) { echo '<label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1" ' . checked( ! empty( $f[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label> '; }
		echo '<button class="button">Filter</button>';
	}

	public static function export(): void {
		if ( ! current_user_can( PageController::CAPABILITY ) ) { wp_die( 'Permission denied.', '', [ 'response'=>403 ] ); }
		check_admin_referer( self::EXPORT );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=subscriptions.csv' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, [ 'Subscription','Customer','Email','Products','Status','Recurring total','Currency','Frequency','Next date','Payment method','Start','Last payment','Billing address','Shipping address' ], ',', '"', '' );
		foreach ( self::filtered( self::filters( wp_unslash( $_GET ) ) ) as $c ) {
			$u = get_userdata( $c->get_customer_id() );
			$a = $c->get_addresses();
			$fields = [ $c->get_id(), $u->display_name ?? '', $u->user_email ?? '', implode( ', ', array_column( $c->get_items(), 'item_name' ) ), StatusLabels::contract_label( self::status( $c ) ), $c->get_billing_total(), $c->get_currency(), self::cadence( $c ), self::next( $c ), $c->get_payment_method_title(), $c->get_start_gmt(), $c->get_last_payment_gmt() ];
			foreach ( [ 'billing','shipping' ] as $type ) { $fields[] = WC()->countries->get_formatted_address( $a[ $type ] ?? [], ', ' ); }
			fputcsv( $out, array_map( static function( $s ) { $s = wp_strip_all_tags( (string) $s ); return preg_match( '/^\s*[=+@-]/', $s ) ? "'" . $s : $s; }, $fields ), ',', '"', '' );
		}
		fclose( $out ); exit;
	}

	public static function confirm_product_trash(): void {
		if ( ! current_user_can( 'edit_products' ) ) { return; }
		$action = sanitize_key( $_REQUEST['action'] ?? '' );
		if ( '' === $action || '-1' === $action ) { $action = sanitize_key( $_REQUEST['action2'] ?? '' ); }
		if ( 'trash' !== $action ) { return; }
		$ids = array_filter( array_map( 'absint', (array) ( $_REQUEST['post'] ?? [] ) ) );
		if ( ! $ids ) { return; }
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		$key = 'wcsl_product_trash_' . implode( '_', $ids );
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['wcsl_ack'] ?? '' ) ), $key ) ) { return; }
		$html = '';
		$bulk = isset( $_REQUEST['post_type'] );
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ?? '' ) ), $bulk ? 'bulk-posts' : 'trash-post_' . $ids[0] ) ) { return; }
		foreach ( $ids as $id ) {
			if ( 'product' !== get_post_type( $id ) || ! current_user_can( 'delete_post', $id ) ) { continue; }
			$html .= self::warning_html( $id );
		}
		if ( '' === $html ) { return; }
		$target = $bulk ? 'edit.php' : 'post.php';
		$html .= '<form method="post" action="' . esc_url( admin_url( $target ) ) . '">';
		$html .= wp_nonce_field( $bulk ? 'bulk-posts' : 'trash-post_' . $ids[0], '_wpnonce', false, false );
		$html .= wp_nonce_field( $key, 'wcsl_ack', false, false );
		$html .= '<input type="hidden" name="action" value="trash">';
		if ( $bulk ) { $html .= '<input type="hidden" name="post_type" value="product">'; }
		foreach ( $ids as $id ) { $html .= '<input type="hidden" name="' . ( $bulk ? 'post[]' : 'post' ) . '" value="' . absint( $id ) . '">'; }
		$html .= '<button class="button button-primary">Move to Trash</button> <a href="' . esc_url( admin_url( 'edit.php?post_type=product' ) ) . '">Keep products</a></form>';
		wp_die( $html, 'Products on subscriptions', [ 'response'=>200 ] );
	}

	public static function warning_html( int $id ): string {
		$affected = array_filter( self::filtered( [ 'product' => $id ] ), static function( $c ) { return ! in_array( $c->get_status(), [ 'expired','cancelled' ], true ); } );
		if ( ! $affected ) { return ''; }
		$product = wc_get_product( $id );
		$downloadable = $product && $product->is_downloadable();
		if ( $product && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child ) { $variation = wc_get_product( $child ); if ( $variation && $variation->is_downloadable() ) { $downloadable = true; break; } }
		}
		return '<p><strong>' . esc_html( get_the_title( $id ) ) . ' is on ' . count( $affected ) . ' ongoing subscription(s).</strong> These subscriptions keep renewing at their saved prices until you change or cancel them. ' . ( $downloadable ? 'Subscribers will lose access to this product’s files. ' : '' ) . '<a href="' . esc_url( PageController::page_url( [ 'product' => $id ] ) ) . '">View these subscriptions</a></p>';
	}

	public static function product_warning( $post ): void {
		if ( 'product' === $post->post_type ) { echo self::warning_html( $post->ID ); }
	}
}
