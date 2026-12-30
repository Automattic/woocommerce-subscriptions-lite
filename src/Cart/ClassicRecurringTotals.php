<?php
/**
 * ClassicRecurringTotals - the recurring totals below the order total of the classic cart.
 *
 * The same rows as WooCommerce Subscriptions, in the same place. The amounts are the cart's own:
 * the cart holds one subscription and nothing else ({@see RecurringSummary}).
 * {@see \Automattic\WooCommerce\SubscriptionsLite\Checkout\ClassicRecurringTotals} puts them on the
 * classic checkout.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Package;
use WC_Cart;
use WC_Shipping_Rate;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the recurring totals rows, and names the order total "Total due today".
 */
final class ClassicRecurringTotals {

	public const TEMPLATE = 'checkout/subscriptions-lite-recurring-totals.php';

	private const STYLE_HANDLE = 'wc-subscriptions-lite-classic-cart';

	/**
	 * Wire the hooks of the cart page. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_cart_totals_before_order_total', [ $instance, 'start_total_label' ], PHP_INT_MAX );
		add_action( 'woocommerce_cart_totals_after_order_total', [ $instance, 'end_total_label' ], PHP_INT_MIN );
		add_action( 'woocommerce_cart_totals_after_order_total', [ $instance, 'print_rows' ] );
		add_action( 'woocommerce_before_cart', [ $instance, 'enqueue_style' ] );
	}

	/**
	 * Load the stylesheet of the classic cart. The checkout needs none: WooCommerce hides table
	 * headings on small screens in the cart only.
	 */
	public function enqueue_style(): void {
		$asset = Package::get_build_asset( 'scripts/classic-cart' );

		wp_enqueue_style(
			self::STYLE_HANDLE,
			Package::get_url() . '/build/scripts/style-classic-cart.css',
			[],
			$asset['version']
		);
	}

	/**
	 * Name the order total "Total due today" when the cart has a subscription. The templates have
	 * no filter for the label, so its translation is replaced, only while that row is printed.
	 */
	public function start_total_label(): void {
		if ( WC()->cart instanceof WC_Cart && CartItemPlan::has_item_with_plan( WC()->cart ) ) {
			add_filter( 'gettext_woocommerce', [ $this, 'get_total_label' ], 10, 2 );
		}
	}

	/**
	 * Stop replacing the label, before anything else prints below the order total.
	 */
	public function end_total_label(): void {
		remove_filter( 'gettext_woocommerce', [ $this, 'get_total_label' ] );
	}

	/**
	 * The label for WooCommerce's "Total"; any other text is unchanged.
	 *
	 * @param mixed $translation Translated text.
	 * @param mixed $text        Text to translate.
	 * @return mixed
	 */
	public function get_total_label( $translation, $text = '' ) {
		return 'Total' === $text ? __( 'Total due today', 'woocommerce-subscriptions-lite' ) : $translation;
	}

	/**
	 * Print the rows when the cart has recurring totals.
	 */
	public function print_rows(): void {
		$cart    = WC()->cart;
		$summary = $cart instanceof WC_Cart ? RecurringSummary::from_cart( $cart ) : null;
		if ( null === $summary ) {
			return;
		}

		wc_get_template(
			self::TEMPLATE,
			[
				'rows'               => $this->get_rows( $cart, $summary->get_cadence() ),
				'total'              => $this->get_total( $cart, $summary ),
				'first_renewal_date' => $summary->get_first_renewal_date(),
				'length_text'        => $summary->get_length_text(),
			],
			'',
			Package::get_path() . '/templates/'
		);
	}

	/**
	 * The rows above the recurring total: subtotal, coupons, shipping, and tax when the cart shows
	 * prices without it.
	 *
	 * @param WC_Cart $cart    Cart.
	 * @param string  $cadence How often it bills.
	 * @return array<int, array{class: string, label: string, value: string}>
	 */
	private function get_rows( WC_Cart $cart, string $cadence ): array {
		$rows = [
			[
				'class' => 'cart-subtotal',
				'label' => __( 'Subtotal', 'woocommerce-subscriptions-lite' ),
				'value' => $cart->get_cart_subtotal() . ' ' . $cadence,
			],
		];

		foreach ( $cart->get_coupons() as $code => $coupon ) {
			$discount = (float) $cart->get_coupon_discount_amount( (string) $code, ! $cart->display_prices_including_tax() );
			if ( $discount > 0.0 ) {
				$rows[] = [
					'class' => 'cart-discount coupon-' . sanitize_title( (string) $code ),
					'label' => (string) wc_cart_totals_coupon_label( $coupon, false ),
					'value' => wc_price( -$discount ) . ' ' . $cadence,
				];
			}
		}

		$shipping_label = $this->get_shipping_label( $cart );
		if ( '' !== $shipping_label ) {
			$rows[] = [
				'class' => 'shipping',
				'label' => $shipping_label,
				'value' => $cart->get_cart_shipping_total() . ( (float) $cart->get_shipping_total() > 0.0 ? ' ' . $cadence : '' ),
			];
		}

		if ( ! wc_tax_enabled() || $cart->display_prices_including_tax() ) {
			return $rows;
		}
		if ( 'itemized' === get_option( 'woocommerce_tax_total_display' ) ) {
			foreach ( $cart->get_tax_totals() as $code => $tax ) {
				$rows[] = [
					'class' => 'tax-rate tax-rate-' . sanitize_title( (string) $code ),
					'label' => $tax->label,
					'value' => $tax->formatted_amount . ' ' . $cadence,
				];
			}

			return $rows;
		}
		$rows[] = [
			'class' => 'tax-total',
			'label' => WC()->countries->tax_or_vat(),
			'value' => wc_price( (float) $cart->get_taxes_total() ) . ' ' . $cadence,
		];

		return $rows;
	}

	/**
	 * `Shipping via Flat rate`, or '' when nothing is shipped or no method is chosen yet.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	private function get_shipping_label( WC_Cart $cart ): string {
		if ( ! $cart->needs_shipping() || ! $cart->show_shipping() ) {
			return '';
		}
		$names = [];
		foreach ( $cart->get_shipping_methods() as $rate ) {
			if ( $rate instanceof WC_Shipping_Rate ) {
				$names[] = $rate->get_label();
			}
		}
		if ( [] === $names ) {
			return '';
		}

		/* translators: %s: shipping method (e.g. "Flat rate"). */
		return sprintf( __( 'Shipping via %s', 'woocommerce-subscriptions-lite' ), implode( ', ', $names ) );
	}

	/**
	 * The recurring total with how often it bills, and the tax it includes when the cart shows
	 * prices with tax.
	 *
	 * @param WC_Cart          $cart    Cart.
	 * @param RecurringSummary $summary What the cart renews for.
	 */
	private function get_total( WC_Cart $cart, RecurringSummary $summary ): string {
		$total = '<strong>' . wc_price( (float) $summary->get_total() ) . '</strong> ' . $summary->get_cadence();
		if ( ! wc_tax_enabled() || ! $cart->display_prices_including_tax() || (float) $cart->get_taxes_total() <= 0.0 ) {
			return $total;
		}

		$taxes = [];
		if ( 'itemized' === get_option( 'woocommerce_tax_total_display' ) ) {
			foreach ( $cart->get_tax_totals() as $tax ) {
				$taxes[] = $tax->formatted_amount . ' ' . $tax->label;
			}
		} else {
			$taxes[] = wc_price( (float) $cart->get_taxes_total() ) . ' ' . WC()->countries->tax_or_vat();
		}

		/* translators: %s: tax included in the total (e.g. "$2.00 Tax"). */
		return $total . ' <small class="includes_tax">' . sprintf( __( '(includes %s)', 'woocommerce-subscriptions-lite' ), implode( ', ', $taxes ) ) . '</small>';
	}
}
