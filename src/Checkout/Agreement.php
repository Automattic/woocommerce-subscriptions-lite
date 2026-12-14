<?php
/**
 * Subscription disclosures and the immutable checkout evidence copied to each contract.
 * @package Automattic\WooCommerce\SubscriptionsLite
 */
namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartPlanHooks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use DomainException;
use WC_Order;

final class Agreement {
	const ORDER_META = '_wcsl_checkout_agreement';

	public static function defaults(): array {
		return [
			'cancellation_instructions' => __( 'You can cancel any time from [my_account].', 'woocommerce-subscriptions-lite' ),
			'disclosure' => __( 'Your cart contains an automatically renewing subscription. You will be charged the recurring amount shown until the subscription ends or you cancel. [cancellation_instructions]', 'woocommerce-subscriptions-lite' ),
			'agreement' => __( 'By selecting [order_button], you expressly agree to these charges.', 'woocommerce-subscriptions-lite' ),
			'checkbox' => __( 'I agree to be charged the recurring amount shown automatically until I cancel.', 'woocommerce-subscriptions-lite' ),
			'express' => __( 'By continuing with your payment, you agree to the future charges shown on this page. [cancellation_instructions]', 'woocommerce-subscriptions-lite' ),
			'product_express' => __( 'This is a subscription. By continuing with your payment, you agree to be charged the price shown at the frequency shown until you cancel. [cancellation_instructions]', 'woocommerce-subscriptions-lite' ),
			'renewal' => __( 'Renews automatically. Cancel anytime.', 'woocommerce-subscriptions-lite' ),
		];
	}
	public static function checkbox_required(): bool {
		return 'yes' === get_option( 'wcsl_agreement_checkbox', 'no' );
	}
	public static function wording( string $key, string $button = '', string $lead = '' ): string {
		$default = self::defaults();
		$text = trim( (string) get_option( 'wcsl_text_' . $key ) );
		if ( '' === $text ) {
			$text = $default[ $key ] ?? '';
		}
		$tokens = [
			'[order_button]' => '<span data-wcsl-order-label="true">' . esc_html( $button ) . '</span>', '[my_account]' => '<a href="' . esc_url( wc_get_account_endpoint_url( \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints::LIST_ENDPOINT ) ) . '">' . esc_html__( 'your account', 'woocommerce-subscriptions-lite' ) . '</a>',
			'[store_email]' => esc_html( get_option( 'admin_email' ) ), '[reminder_lead_time]' => esc_html( $lead ),
			'[cancellation_instructions]' => 'cancellation_instructions' === $key ? '' : self::wording( 'cancellation_instructions', $button, $lead ),
		];
		return wp_kses_post( wc_replace_policy_page_link_placeholders( strtr( $text, $tokens ) ) );
	}
	private static function has_plan( ?WC_Order $order = null ): bool {
		if ( $order ) {
			return \Automattic\WooCommerce\SubscriptionsLite\Orders\OrderUtil::has_item_with_plan( $order );
		}
		foreach ( WC()->cart ? WC()->cart->get_cart() : [] as $row ) {
			if ( ! empty( $row[ CartPlanHooks::SELLING_PLAN_ID_KEY ] ) ) {
				return true;
			}
		}
		return false;
	}
	public static function button( string $default ): string {
		$order = is_wc_endpoint_url( 'order-pay' ) ? wc_get_order( get_query_var( 'order-pay' ) ) : null;
		$custom = trim( get_option( 'wcsl_order_button', '' ) );
		return $custom && self::has_plan( $order ?: null ) ? $custom : $default;
	}
	private static function lead( array $rows, ?WC_Order $order = null ): string {
		$days = [];
		foreach ( $rows as $row ) {
			$length = $row['interval'] * ( [ 'day' => 1, 'week' => 7, 'month' => 30, 'year' => 365 ][ $row['period'] ] ?? 1 );
			[$option, $default] = ( $length >= 365 || ( 'month' === $row['period'] && $row['interval'] >= 12 ) || ( 'week' === $row['period'] && $row['interval'] >= 52 ) ) ? [ 'annual', 30 ] : ( $length > 31 ? [ 'intermediate', 30 ] : [ 'short', 3 ] );
			$days[] = (int) get_option( 'wcsl_reminder_' . $option . '_days', $default );
		}
		$registry = WC()->payment_gateways()->payment_gateways();
		$gateway_id = $order ? $order->get_payment_method() : '';
		$gateway_id = $gateway_id ?: ( WC()->session ? WC()->session->get( 'chosen_payment_method' ) : '' );
		$selected = $registry[ $gateway_id ] ?? null;
		if ( ! $selected ) {
			foreach ( $registry as $gateway ) {
				if ( 'yes' === $gateway->enabled && $gateway->supports( 'subscriptions_engine' ) ) {
					$selected = $gateway;
					break;
				}
			}
		}
		if ( 'yes' === get_option( 'wcsl_bank_notice', 'no' ) && $selected && apply_filters( 'wcsl_gateway_offers_bank_debit', false, $selected ) ) {
			$days = [ (int) get_option( 'wcsl_bank_days', 14 ) ];
		}
		return sprintf( __( '%s days', 'woocommerce-subscriptions-lite' ), implode( ' / ', array_unique( $days ) ) );
	}
	public static function data( ?WC_Order $order = null, string $surface = 'checkout', ?array $quote = null ): array {
		if ( ! self::has_plan( $order ) ) {
			return [];
		}
		try {
			$quote = $quote ?? CartQuote::get( $order );
		} catch ( \RuntimeException $error ) {
			wc_get_logger()->error( $error->getMessage(), [ 'source' => Package::EXTENSION_SLUG ] );
			$message = __( 'Subscription terms could not be loaded. Refresh the page to try again.', 'woocommerce-subscriptions-lite' );
			return [ 'error' => $message, 'html' => '<p role="alert">' . esc_html( $message ) . '</p>' ];
		} catch ( DomainException $error ) {
			return [ 'error' => $error->getMessage(), 'html' => '<p role="alert">' . esc_html( $error->getMessage() ) . '</p>' ];
		}
		$button = trim( get_option( 'wcsl_order_button', '' ) ) ?: ( 'order-pay' === $surface ? __( 'Pay for order', 'woocommerce' ) : __( 'Place order', 'woocommerce' ) );
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			$button = apply_filters( 'order-pay' === $surface ? 'woocommerce_pay_order_button_text' : 'woocommerce_order_button_text', $button );
		}
		$checkbox = self::checkbox_required();
		$lead = self::lead( $quote['summary'], $order );
		$express = in_array( $surface, [ 'product-express', 'cart-express', 'checkout-express' ], true );
		if ( $express ) {
			$button = __( 'Confirm wallet payment', 'woocommerce-subscriptions-lite' );
		}
		$record = [ 'surface' => $surface, 'button' => $button, 'checkbox_shown' => $checkbox,
			'disclosure' => self::wording( $express ? ( 'product-express' === $surface ? 'product_express' : 'express' ) : 'disclosure', $button, $lead ),
			'agreement' => self::wording( $checkbox ? 'checkbox' : 'agreement', $button, $lead ), 'summary' => $quote['summary'] ];
		$proof = hash_hmac( 'sha256', wp_json_encode( $record ), wp_salt( 'auth' ) );
		$summary = self::summary_html( $record['summary'] );
		$html = '<section class="wcsl-agreement">' . $summary . '<p>' . $record['disclosure'] . '</p>';
		$html .= $checkbox ? '<label><input type="checkbox" required name="wcsl_accept" value="1"> ' . $record['agreement'] . '</label>' : '<p>' . $record['agreement'] . '</p>';
		$html .= '<input type="hidden" name="wcsl_proof" value="' . esc_attr( $proof ) . '"></section>';
		return compact( 'record', 'html', 'proof', 'summary', 'quote' );
	}
	public static function summary_html( array $summary ): string {
		$out = '';
		foreach ( $summary as $row ) {
			$price = static function ( $amount ) use ( $row ) { return wc_price( $amount, [ 'currency' => $row['currency'] ] ); };
			$out .= '<div class="wcsl-renewal-summary"><strong>' . esc_html( $row['plan'] ) . '</strong><br>';
			$out .= sprintf( esc_html__( 'Recurring total %1$s every %2$s. First renewal %3$s.', 'woocommerce-subscriptions-lite' ), $price( $row['amount'] ), esc_html( self::frequency( $row['interval'], $row['period'] ) ), esc_html( $row['first_renewal'] ?? __( 'None', 'woocommerce-subscriptions-lite' ) ) );
			if ( $row['payments'] ) {
				$out .= ' ' . sprintf( esc_html__( '%1$d payments. Last payment %2$s.', 'woocommerce-subscriptions-lite' ), $row['payments'], esc_html( $row['last_payment'] ) );
			}
			foreach ( $row['coupons'] as $code => $limit ) {
				$out .= '<br>' . esc_html( $code ) . ': ' . ( $limit ? sprintf( esc_html__( 'first %d payment(s)', 'woocommerce-subscriptions-lite' ), $limit ) : esc_html__( 'every payment', 'woocommerce-subscriptions-lite' ) );
			}
			foreach ( $row['price_changes'] as $change ) {
				$out .= '<br>' . sprintf( esc_html__( 'From %1$s (payment %2$d): %3$s.', 'woocommerce-subscriptions-lite' ), esc_html( $change['date'] ), $change['payment'], $price( $change['amount'] ) );
			}
			$out .= '</div>';
		}
		return $out;
	}
	private static function frequency( int $interval, string $period ): string {
		$units = [ 'day' => [_n( 'day','days',$interval,'woocommerce-subscriptions-lite' )], 'week' => [_n( 'week','weeks',$interval,'woocommerce-subscriptions-lite' )], 'month' => [_n( 'month','months',$interval,'woocommerce-subscriptions-lite' )], 'year' => [_n( 'year','years',$interval,'woocommerce-subscriptions-lite' )] ];
		return trim( ( 1 === $interval ? '' : $interval ) . ' ' . ( $units[ $period ][0] ?? $period ) );
	}
	public static function register(): void {
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			woocommerce_store_api_register_endpoint_data( [
				'endpoint' => \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER,
				'namespace' => Package::EXTENSION_SLUG,
				'schema_callback' => static function () { return [
					'proof' => [ 'type' => 'string', 'context' => [ 'view', 'edit' ] ],
					'button' => [ 'type' => [ 'string', 'null' ], 'context' => [ 'view', 'edit' ] ],
					'surface' => [ 'type' => [ 'string', 'null' ], 'default' => 'checkout', 'context' => [ 'view', 'edit' ] ],
					'checked' => [ 'type' => 'boolean', 'context' => [ 'view', 'edit' ] ],
				]; },
				'schema_type' => ARRAY_A,
			] );
		}
		add_filter( 'woocommerce_order_button_text', [ self::class, 'button' ] );
		add_filter( 'woocommerce_pay_order_button_text', [ self::class, 'button' ] );
		add_action( 'woocommerce_review_order_before_submit', static function () { echo self::data()['html'] ?? ''; } );
		add_action( 'woocommerce_cart_totals_after_order_total', static function () {
			$data = self::data();
			if ( $data ) {
				echo '<tr><td colspan="2">' . ( $data['summary'] ?? $data['html'] ) . '</td></tr>';
			}
		} );
		add_action( 'woocommerce_pay_order_before_submit', static function () {
			$order = wc_get_order( get_query_var( 'order-pay' ) );
			if ( $order ) {
				if ( self::is_recovery_payment( $order ) ) {
					printf( '<p>%s</p>', sprintf( esc_html__( 'Your payment of %s will be charged now. The method used will be saved for future renewals.', 'woocommerce-subscriptions-lite' ), wp_kses_post( $order->get_formatted_order_total() ) ) );
					if ( count( \Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionControls::for_customer( $order->get_customer_id() ) ) > 1 ) {
						echo '<p><label><input type="checkbox" name="wcsl_other_methods" value="yes" checked> ' . esc_html__( 'Use this payment method for my other subscriptions too.', 'woocommerce-subscriptions-lite' ) . '</label></p>';
					}
				} else {
					echo self::data( $order, 'order-pay' )['html'] ?? '';
				}
			}
		} );
		add_action( 'woocommerce_after_checkout_validation', static function ( $fields, $errors ) {
			try {
				self::validated( self::data(), self::posted() );
			} catch ( DomainException $e ) {
				$errors->add( 'wcsl_agreement', $e->getMessage() );
			}
		}, 10, 2 );
		add_action( 'woocommerce_checkout_create_order', static function ( $order ) { self::capture( $order, self::data(), self::posted() ); } );
		add_action( 'woocommerce_before_pay_action', static function ( $order ) {
			try {
				if ( self::is_recovery_payment( $order ) ) {
					$order->update_meta_data( '_wcsl_apply_other_methods', isset( $_POST['wcsl_other_methods'] ) ? 'yes' : 'no' );
				} else {
					self::capture( $order, self::data( $order, 'order-pay' ), self::posted() );
				}
				$order->save_meta_data();
			} catch ( DomainException $e ) {
				wc_add_notice( $e->getMessage(), 'error' );
				wp_safe_redirect( $order->get_checkout_payment_url() );
				exit;
			}
		} );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', static function ( $order, $request ) {
			if ( 'POST' !== $request->get_method() ) {
				return;
			}
			$pay = str_contains( $request->get_route(), '/checkout/' );
			$params = (array) ( $request['extensions'][ Package::EXTENSION_SLUG ] ?? [] );
			$surface = $pay ? 'order-pay' : 'checkout';
			if ( ! $pay && in_array( $params['surface'] ?? '', [ 'product-express', 'cart-express', 'checkout-express' ], true ) && $request['payment_method'] === ExpressWallet::gateway_id() ) {
				$surface = $params['surface'];
			}
			try {
				$data = self::data( $pay ? $order : null, $surface );
				if ( $data && ! empty( $request['payment_method'] ) && ! \Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways::can_charge_renewals( $request['payment_method'] ) ) {
					throw new DomainException( __( 'Choose a payment method that supports automatic renewals.', 'woocommerce-subscriptions-lite' ) );
				}
				self::capture( $order, $data, $params );
			} catch ( DomainException $e ) {
				throw new RouteException( 'wcsl_agreement', $e->getMessage(), 409 );
			}
		}, 10, 2 );
	}
	private static function is_recovery_payment( WC_Order $order ): bool {
		return \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder::CREATED_VIA === $order->get_created_via()
			&& $order->get_customer_id() === get_current_user_id();
	}
	private static function posted(): array {
		return [ 'proof' => sanitize_text_field( wp_unslash( $_POST['wcsl_proof'] ?? '' ) ), 'checked' => isset( $_POST['wcsl_accept'] ) ];
	}
	private static function validated( array $data, array $submitted ): void {
		if ( ! $data ) {
			return;
		}
		if ( ! empty( $data['error'] ) ) {
			throw new DomainException( $data['error'] );
		}
		if ( ! hash_equals( $data['proof'], (string) ( $submitted['proof'] ?? '' ) ) ) {
			throw new DomainException( __( 'Review the current subscription terms before placing your order.', 'woocommerce-subscriptions-lite' ) );
		}
		if ( self::checkbox_required() && true !== ( $submitted['checked'] ?? false ) ) {
			throw new DomainException( __( 'Please tick the box to agree to the subscription charges.', 'woocommerce-subscriptions-lite' ) );
		}
	}
	private static function capture( WC_Order $order, array $data, array $submitted ): void {
		if ( ! $data ) {
			return;
		}
		if ( \Automattic\WooCommerce\SubscriptionsLite\Launch::pro_active() ) {
			throw new DomainException( __( 'New Lite subscriptions are unavailable while Subscriptions Pro is active.', 'woocommerce-subscriptions-lite' ) );
		}
		self::validated( $data, $submitted );
		$record = $data['record'];
		if ( 'checkout' === $record['surface'] && isset( $submitted['button'] ) && '' === trim( get_option( 'wcsl_order_button', '' ) ) ) {
			$label = sanitize_text_field( $submitted['button'] );
			if ( '' !== $label && strlen( $label ) <= 250 ) {
				$old = '<span data-wcsl-order-label="true">' . esc_html( $record['button'] ) . '</span>';
				$new = '<span data-wcsl-order-label="true">' . esc_html( $label ) . '</span>';
				$record['button'] = $label;
				$record['disclosure'] = str_replace( $old, $new, $record['disclosure'] );
				$record['agreement'] = str_replace( $old, $new, $record['agreement'] );
			}
		}
		$record['agreed_at_gmt'] = gmdate( 'Y-m-d H:i:s' );
		$record['checked'] = $record['checkbox_shown'] && true === $submitted['checked'];
		$order->update_meta_data( self::ORDER_META, $record );
		$order->update_meta_data( CouponTerms::ORDER_META, $data['quote']['schedules'] );
	}
	public static function capture_account_order( WC_Order $order, string $shown, string $button, bool $checked ): void {
		if ( self::checkbox_required() && ! $checked ) {
			throw new DomainException( __( 'Please agree to the subscription charges.', 'woocommerce-subscriptions-lite' ) );
		}
		$order->update_meta_data( self::ORDER_META, [ 'surface' => 'my-account', 'button' => $button, 'disclosure' => $shown, 'agreement' => self::checkbox_required() ? self::wording( 'checkbox' ) : $shown, 'checkbox_shown' => self::checkbox_required(), 'checked' => $checked, 'agreed_at_gmt' => gmdate( 'Y-m-d H:i:s' ), 'summary' => CartQuote::get( $order )['summary'] ] );
		$order->save_meta_data();
	}
	public static function record_change( ContractView $contract, string $action, string $shown, string $button, bool $checked, string $before, string $after ): void {
		$record = self::change_record( $action, $shown, $button, $checked, $before, $after );
		History::add( $contract, 'agreement', [ 'payload' => [ 'agreement' => $record ] ] );
	}

	/** Capture the terms accepted now, including when payment settles later. */
	public static function change_record( string $action, string $shown, string $button, bool $checked, string $before, string $after ): array {
		if ( self::checkbox_required() && ! $checked ) {
			throw new DomainException( __( 'Please agree to the subscription charges.', 'woocommerce-subscriptions-lite' ) );
		}
		return [ 'surface' => 'my-account', 'action' => $action, 'disclosure' => $shown, 'button' => $button, 'checkbox_shown' => self::checkbox_required(), 'checked' => $checked, 'agreement' => self::checkbox_required() ? self::wording( 'checkbox' ) : $shown, 'agreed_at_gmt' => gmdate( 'Y-m-d H:i:s' ), 'before' => $before, 'after' => $after ];
	}
}
