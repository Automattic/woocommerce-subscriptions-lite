<?php
namespace Automattic\WooCommerce\SubscriptionsLite\Email;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

final class Notifications {
	public static function register(): void {
		OrderEmailEditor::register();
		foreach ( [ 'first', 'second' ] as $slot ) {
			add_action( 'update_option_woocommerce_wcsl_promo_' . $slot . '_settings', static function( $old, $new ) use ( $slot ) {
				update_option( 'wcsl_promo_' . $slot, $new['enabled'] ?? 'no' );
			}, 10, 2 );
			add_action( 'add_option_woocommerce_wcsl_promo_' . $slot . '_settings', static function( $name, $new ) use ( $slot ) {
				update_option( 'wcsl_promo_' . $slot, $new['enabled'] ?? 'no' );
			}, 10, 2 );
		}
		add_filter( 'woocommerce_email_classes', [ __CLASS__, 'emails' ] );
		add_action( 'woocommerce_subscriptions_lite_event', [ __CLASS__, 'event' ], 20, 3 );
		add_action( 'woocommerce_email_after_order_table', [ __CLASS__, 'order_section' ], 10, 3 );
		// The first refusal and the final retry each have their own subscriber and
		// merchant notices. Woo's generic failure messages would duplicate them.
		foreach ( [ 'failed_order', 'customer_failed_order' ] as $failed_email ) {
			add_filter( 'woocommerce_email_enabled_' . $failed_email, static function ( $enabled, $order ) {
				if ( ! $enabled || ! $order instanceof \WC_Order ) { return $enabled; }
				foreach ( self::order_contracts( $order ) as $c ) {
					if ( $c->get_origin_order_id() !== $order->get_id() ) { return false; }
				}
				return $enabled;
			}, 10, 2 );
		}

		foreach ( OrderEmailEditor::IDS as $id ) {
			foreach ( [ 'subject', 'heading' ] as $field ) {
				$key = 'renewal_' . $field;
				$default = 'subject' === $field ? OrderEmailEditor::SUBJECT : OrderEmailEditor::HEADING;
				add_filter( 'woocommerce_settings_api_form_fields_' . $id, static function ( $fields ) use ( $key, $field, $default ) {
					$fields[ $key ] = [ 'title' => 'Renewal ' . $field, 'type' => 'text', 'default' => $default ];
					return $fields;
				} );
				add_filter( 'woocommerce_email_' . $field . '_' . $id, static function ( $value, $order, $email ) use ( $key, $default ) {
					if ( ! $order instanceof \WC_Order ) { return $value; }
					foreach ( self::order_contracts( $order ) as $c ) {
						if ( $c->get_origin_order_id() !== $order->get_id() ) {
							return $email->format_string( $email->get_option( $key ) ?: $default );
						}
					}
					return $value;
				}, 10, 3 );
			}
		}
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( 'wcsl_scan_reminders' ) ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'wcsl_scan_reminders' );
			}
		} );
		add_action( 'wcsl_scan_reminders', [ Reminders::class, 'scan' ] );
	}

	public static function emails( array $emails ): array {
		foreach ( Messages::SUBJECTS as $kind => $title ) {
			if ( ! in_array( $kind, Messages::STORE_ONLY, true ) ) {
				$email = new SubscriptionEmail( $kind, $title, false );
				$emails[ $email->id ] = $email;
			}
			if ( in_array( $kind, Messages::MERCHANT, true ) ) {
				$email = new SubscriptionEmail( $kind, $title, true );
				$emails[ $email->id ] = $email;
			}
		}
		return $emails;
	}

	public static function send( string $kind, $c, array $payload = [], bool $merchant = false ): bool {
		$key = 'wcsl_' . ( $merchant ? 'merchant_' : '' ) . str_replace( '-', '_', $kind );
		$email = WC()->mailer()->get_emails()[ $key ] ?? null;
		return $email && $email->deliver( $c, $payload );
	}

	public static function event( $kind, $contract, $payload ): void {
		if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug() ) { return; }
		if ( 'payment-after-stop' === $kind ) { $kind = 'late-payment'; }
		if ( 'created' === $kind && ! $contract->get_payment_token_id() ) { $kind = 'method-needed'; }
		if ( 'paused' === $kind && empty( $payload['scheduled'] ) ) { $kind = 'pause-scheduled'; }
		if ( 'terms-changed' === $kind || 'stock-restored' === $kind || 'renewal-paid' === $kind ) {
			Reminders::check( $contract, 'terms-changed' === $kind, 'stock-restored' === $kind );
			return;
		}
		if ( ! isset( Messages::SUBJECTS[ $kind ] ) || ( 'cancelled' === $kind && ( ! empty( $payload['scheduled'] ) || 'retry-exhausted' === ( $payload['reason'] ?? '' ) ) )
			|| ( 'suspended' === $kind && 'missed-renewal' === ( $payload['reason'] ?? '' ) )
			|| ( 'address-changed' === $kind && (float) ( $payload['before'] ?? 0 ) === (float) ( $payload['after'] ?? 0 ) ) ) { return; }
		if ( ! in_array( $kind, Messages::STORE_ONLY, true ) ) {
			self::send( $kind, $contract, $payload );
		}
		if ( 'stock-delayed' === $kind ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'wcsl_scan_reminders' );
		}
		$is_customer_action = in_array( $kind, [ 'reactivated','cancellation-scheduled','cancelled','cancellation-undone' ], true );
		if ( in_array( $kind, Messages::MERCHANT, true ) && ( ! $is_customer_action || 'customer' === ( $payload['actor'] ?? '' ) ) ) {
			self::send( $kind, $contract, $payload, true );
		}
	}

	private static function order_contracts( $order ): array {
		$id = $order->get_id();
		$rows = Contracts::find_by_origin_order( $id );
		$ids = array_map( static function ( $row ) { return $row->get_id(); }, $rows );
		foreach ( Contracts::find_cycles_by_order( $id ) as $cycle ) {
			$ids[] = $cycle->get_contract_id();
		}
		$linked = $order->get_meta( '_subscription_contract_id' );
		if ( $linked ) { $ids[] = absint( $linked ); }
		$contracts = [];
		foreach ( array_unique( $ids ) as $contract_id ) {
			$c = Contracts::get( $contract_id );
			if ( $c && Package::EXTENSION_SLUG === $c->get_extension_slug() ) { $contracts[] = $c; }
		}
		return $contracts;
	}

	public static function order_section( $order, $merchant, $plain ): void {
		if ( ! $order instanceof \WC_Order ) { return; }
		foreach ( self::order_contracts( $order ) as $c ) {
			[ $lines, $url, $label ] = Messages::body( 'order', $c, [], (bool) $merchant );
			foreach ( $lines as $line ) {
				echo $plain ? wp_strip_all_tags( $line ) . "\n" : '<p>' . wp_kses_post( $line ) . '</p>';
			}
			echo $plain ? esc_url_raw( $url ) . "\n" : '<p><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
		}
	}
}
