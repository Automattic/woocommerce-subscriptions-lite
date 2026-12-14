<?php
/**
 * Show express checkout only for a gateway that accepts the reviewed terms and can wait for consent.
 * @package Automattic\WooCommerce\SubscriptionsLite
 */
namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Launch;
use Automattic\WooCommerce\SubscriptionsLite\Package;

final class ExpressWallet {
	public static function gateway_id(): string {
		if ( ! get_current_user_id() || Launch::pro_active() ) {
			return '';
		}
		$id = (string) apply_filters( 'woocommerce_subscriptions_lite_express_gateway', '' );
		$gateway = $id ? ( WC()->payment_gateways()->payment_gateways()[ $id ] ?? null ) : null;
		return $gateway && 'yes' === $gateway->enabled ? $id : '';
	}
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', static function () {
			$id = self::gateway_id();
			if ( ! $id || ! ( is_product() || is_cart() || is_checkout() || has_shortcode( get_post()->post_content ?? '', 'woocommerce_checkout' ) || has_shortcode( get_post()->post_content ?? '', 'woocommerce_cart' ) ) || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
				return;
			}
			$customer = WC()->customer;
			$tokens = \WC_Payment_Tokens::get_customer_tokens( get_current_user_id(), $id );
			if ( ! $tokens || ! $customer || ! $customer->get_billing_email() || ! $customer->get_billing_address_1() ) {
				return;
			}
			$surface = is_product() ? 'product-express' : ( is_checkout() || has_shortcode( get_post()->post_content ?? '', 'woocommerce_checkout' ) ? 'checkout-express' : 'cart-express' );
			wp_enqueue_script( 'wcsl-express-wallet', Package::get_url() . '/client/frontend/checkout/wallet.js', [], Package::get_version(), true );
			$data = [
				'gateway' => $id, 'token' => reset( $tokens )->get_id(), 'surface' => $surface,
				'api' => rest_url( 'wc/store/v1/' ), 'nonce' => wp_create_nonce( 'wp_rest' ),
				'checkbox' => Agreement::checkbox_required(), 'checkboxLabel' => Agreement::wording( 'checkbox' ),
				'disclosure' => Agreement::wording( 'product-express' === $surface ? 'product_express' : 'express', __( 'the express payment button', 'woocommerce-subscriptions-lite' ) ),
				'button' => __( 'Pay with test wallet', 'woocommerce-subscriptions-lite' ), 'confirm' => __( 'Confirm wallet payment', 'woocommerce-subscriptions-lite' ),
				'cancel' => __( 'Back to store', 'woocommerce-subscriptions-lite' ), 'review' => __( 'Review your wallet payment', 'woocommerce-subscriptions-lite' ),
				'total' => __( 'Due today', 'woocommerce-subscriptions-lite' ), 'cartError' => __( 'Check out your existing cart first or continue using the cart or checkout wallet.', 'woocommerce-subscriptions-lite' ),
				'required' => __( 'Tick the agreement box before opening your wallet.', 'woocommerce-subscriptions-lite' ),
			];
			wp_add_inline_script( 'wcsl-express-wallet', 'window.wcslWallet=' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		} );
	}
}
