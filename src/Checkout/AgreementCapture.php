<?php
/**
 * AgreementCapture - records what the shopper agreed to when they place an order with a subscription.
 *
 * When the order is placed, in the classic checkout or through the Store API, the texts the
 * checkout showed, the order summary's figures and the label of the order button are captured
 * into an {@see AgreementRecord} kept on the order. {@see ContractCreationHandler} copies it to the
 * subscription's history once the order is paid, so an order paid later (an offline payment, a
 * redirect) still gets the record of the moment the shopper agreed.
 *
 * The texts and figures come from the server, which rendered them. The button's label is the one
 * thing the page decides (a payment method can change it), so the page sends it back; without
 * it, the store's own label stands in and the record says so.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WC_Cart;
use WC_Order;
use WP_REST_Request;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringSummary;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementRecord;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

defined( 'ABSPATH' ) || exit;

/**
 * Captures the agreement record at checkout.
 */
final class AgreementCapture {

	/**
	 * Classic checkout field with the label the order button showed. The checkout script keeps it
	 * up to date; its printed value is the store's own label.
	 */
	public const LABEL_FIELD = '_wcsl_order_button_label';

	/**
	 * Store API checkout request key, under Lite's `extensions` namespace, with the label the order
	 * button showed.
	 */
	public const LABEL_PARAM = 'order_button_label';

	/**
	 * Class of the classic checkout field, for the script.
	 */
	public const LABEL_FIELD_CLASS = 'wc-subscriptions-lite-order-button-label-field';

	/**
	 * Characters kept of a label the page sends.
	 */
	private const MAX_LABEL_LENGTH = 200;

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_review_order_before_submit', [ $instance, 'render_label_field' ] );
		add_action( 'woocommerce_checkout_create_order', [ $instance, 'record_classic_checkout' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $instance, 'record_store_api_checkout' ], 10, 2 );
	}

	/**
	 * The Store API checkout request can carry the label of the order button the page showed.
	 *
	 * @return array<string, mixed> Schema properties, under Lite's `extensions` namespace.
	 */
	public static function get_checkout_schema(): array {
		return [
			self::LABEL_PARAM => [
				'description' => __( 'Label of the order button the page showed, kept in the record of what the shopper agreed to.', 'woocommerce-subscriptions-lite' ),
				'type'        => [ 'string', 'null' ],
				'context'     => [],
			],
		];
	}

	/**
	 * Print the field with the order button's label, when the cart contains a subscription. The
	 * field is in the part of the classic checkout that is refreshed with the order review, and the
	 * checkout script sets it to the label the button shows.
	 */
	public function render_label_field(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! CartItemPlan::has_item_with_plan( $cart ) ) {
			return;
		}

		printf(
			'<input type="hidden" name="%1$s" class="%2$s" value="%3$s" />',
			esc_attr( self::LABEL_FIELD ),
			esc_attr( self::LABEL_FIELD_CLASS ),
			esc_attr( ClassicTermsAgreement::get_order_button_label() )
		);
	}

	/**
	 * Keep the record on the order the classic checkout is creating. WooCommerce saves the order
	 * right after.
	 *
	 * The argument is untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $order The order being created.
	 */
	public function record_classic_checkout( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce.
		$label = isset( $_POST[ self::LABEL_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::LABEL_FIELD ] ) ) : null;
		$this->record( $order, $label );
	}

	/**
	 * Keep the record on the order a Store API checkout is placing. Paying an existing order runs
	 * the same hook and is not a checkout. The route saves the order right after.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $order   The order being placed.
	 * @param mixed $request The request.
	 */
	public function record_store_api_checkout( $order, $request = null ): void {
		if ( ! $order instanceof WC_Order || ! $request instanceof WP_REST_Request || PaymentRequirement::is_store_api_order_route( $request->get_route() ) ) {
			return;
		}

		$label = $request['extensions'][ Package::EXTENSION_SLUG ][ self::LABEL_PARAM ] ?? null;
		$this->record( $order, is_string( $label ) ? sanitize_text_field( $label ) : null );
	}

	/**
	 * Capture the record for a cart with a subscription and put it on the order. A capture that
	 * fails is logged and leaves the order without a record; checkout is never blocked.
	 *
	 * @param WC_Order    $order The order being created.
	 * @param string|null $label The label the page sent, sanitized; null when it sent none.
	 */
	private function record( WC_Order $order, ?string $label ): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! CartItemPlan::has_item_with_plan( $cart ) ) {
			return;
		}

		try {
			$record = self::capture( $cart, $label );
		} catch ( Throwable $e ) {
			wc_get_logger()->error(
				sprintf( 'AgreementCapture: the agreement could not be recorded at checkout: %s', $e->getMessage() ),
				[ 'source' => Package::EXTENSION_SLUG ]
			);
			return;
		}

		if ( null === $record ) {
			wc_get_logger()->warning(
				'AgreementCapture: the cart has a subscription but no recurring summary, so no agreement was recorded.',
				[ 'source' => Package::EXTENSION_SLUG ]
			);
			return;
		}

		$order->update_meta_data( AgreementRecord::ORDER_META_KEY, $record->to_payload() );
	}

	/**
	 * The record of what the checkout shows for `$cart` right now, agreed by the order button. Null
	 * when the cart has no recurring summary, in which case no subscription is created from it.
	 *
	 * @param WC_Cart     $cart       The cart being checked out.
	 * @param string|null $page_label The label the page reported for the order button, or null.
	 */
	public static function capture( WC_Cart $cart, ?string $page_label ): ?AgreementRecord {
		$summary = RecurringSummary::from_cart( $cart );
		if ( null === $summary ) {
			return null;
		}

		$page_label      = null === $page_label ? '' : trim( mb_substr( $page_label, 0, self::MAX_LABEL_LENGTH ) );
		$label_from_page = '' !== $page_label;
		$label           = $label_from_page ? $page_label : ClassicTermsAgreement::get_order_button_label();
		$terms           = $summary->get_billing_terms();
		$final_payment   = $summary->get_final_payment();
		$now             = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		return AgreementRecord::create(
			[
				'schema_version' => AgreementRecord::SCHEMA_VERSION,
				'agreed_at_gmt'  => $now->format( 'Y-m-d H:i:s' ),
				'page'           => AgreementRecord::PAGE_CHECKOUT,
				'order_id'       => null,
				'texts'          => str_replace(
					'[order_button]',
					esc_html( $label ),
					[
						'disclosure'         => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::DISCLOSURE ),
						'agreement_sentence' => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::AGREEMENT_SENTENCE ),
					]
				),
				'summary'        => [
					'recurring_total'   => $summary->get_total(),
					'currency'          => get_woocommerce_currency(),
					'period'            => $terms->get_period(),
					'interval'          => $terms->get_interval(),
					'first_renewal_gmt' => $summary->get_first_renewal()->format( 'Y-m-d H:i:s' ),
					'max_cycles'        => $terms->get_max_cycles(),
					'final_payment_gmt' => null === $final_payment ? null : $final_payment->format( 'Y-m-d H:i:s' ),
					'shown'             => [
						'recurring_total'    => self::as_text( wc_price( $summary->get_total() ) ) . ' ' . $summary->get_cadence(),
						'first_renewal_date' => $summary->get_first_renewal_date(),
						'length'             => $summary->get_length_text(),
					],
				],
				'agreed_by'      => [
					'means'           => AgreementRecord::MEANS_ORDER_BUTTON,
					'label'           => $label,
					'label_from_page' => $label_from_page,
				],
				'tick_box'       => [
					'enabled' => false,
					'shown'   => false,
				],
			]
		);
	}

	/**
	 * A price as plain text, as the shopper reads it.
	 *
	 * @param string $html Price HTML.
	 */
	private static function as_text( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}
}
