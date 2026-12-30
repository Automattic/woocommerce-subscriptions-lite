<?php
/**
 * ExpressPaymentTerms - the subscription terms for payment gateways that draw express payment
 * buttons (Apple Pay, Google Pay and similar), and whether a button may be drawn.
 *
 * Wherever an express button can complete a subscription purchase, the express agreement has to
 * sit beside it. On the classic cart, the classic checkout and the product page Lite prints the
 * agreement itself ({@see ExpressAgreementDisplay}), so a button may be drawn there; in the block
 * cart and checkout WooCommerce's express payment area has no spot for it, so Lite hides that area
 * for a subscription cart ({@see \Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\ExpressPaymentBlock})
 * and no button may be drawn. A gateway asks {@see self::can_offer_button()} before drawing, and
 * reads {@see self::for_cart()} or {@see self::for_product()} for the terms in one shape, to show
 * them with its buttons or pass them into the wallet's own sheet.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\TermsAgreement
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\TermsAgreement;

use RuntimeException;
use WC_Cart;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\ExpressPaymentBlock;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringSummary;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * The terms a gateway shows beside its express payment buttons.
 */
final class ExpressPaymentTerms {

	/**
	 * Location: the product page.
	 */
	public const LOCATION_PRODUCT = 'product';

	/**
	 * Location: the classic cart page.
	 */
	public const LOCATION_CART = 'cart';

	/**
	 * Location: the classic checkout page.
	 */
	public const LOCATION_CHECKOUT = 'checkout';

	/**
	 * Location: the Cart block.
	 */
	public const LOCATION_CART_BLOCK = 'cart-block';

	/**
	 * Location: the Checkout block.
	 */
	public const LOCATION_CHECKOUT_BLOCK = 'checkout-block';

	/**
	 * Whether a gateway may draw an express payment button at a location for the current cart or
	 * product. True where Lite prints the agreement beside the button itself: the classic cart,
	 * the classic checkout and the product page. In the block cart and checkout, true only when
	 * the express payment area is not hidden for the cart ({@see ExpressPaymentBlock}). An unknown
	 * location gets false: no agreement can sit there.
	 *
	 * A gateway that does not work with Lite, or cannot charge renewals, is a matter for checkout,
	 * not for this check.
	 *
	 * @param string $location   One of the `LOCATION_*` constants.
	 * @param string $gateway_id The gateway asking (unused today; for the record and later rules).
	 */
	public static function can_offer_button( string $location, string $gateway_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Part of the contract with gateways.
		switch ( $location ) {
			case self::LOCATION_PRODUCT:
			case self::LOCATION_CART:
			case self::LOCATION_CHECKOUT:
				return true;
			case self::LOCATION_CART_BLOCK:
			case self::LOCATION_CHECKOUT_BLOCK:
				$cart = WC()->cart;

				return $cart instanceof WC_Cart && ! ExpressPaymentBlock::is_hidden_for( $cart );
			default:
				return false;
		}
	}

	/**
	 * The terms of the subscription in a cart, for a button in the cart or at checkout. Null when
	 * the cart has no subscription, or cannot be checked out as one (a mixed cart, unusable terms).
	 *
	 * @param WC_Cart|null $cart The cart; the current one when null.
	 * @return array{agreement_html: string, agreement_text: string, recurring_total: string, currency: string, period: string, interval: int, first_renewal_gmt: string, max_cycles: int|null, final_payment_gmt: string|null, management_url: string}|null
	 */
	public static function for_cart( ?WC_Cart $cart = null ): ?array {
		$cart = $cart ?? WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! CartItemPlan::has_item_with_plan( $cart ) ) {
			return null;
		}
		$summary = RecurringSummary::from_cart( $cart );
		if ( null === $summary ) {
			return null;
		}

		$terms         = $summary->get_billing_terms();
		$final_payment = $summary->get_final_payment();

		return self::agreement( TermsAgreementTexts::EXPRESS_AGREEMENT ) + [
			'recurring_total'   => $summary->get_total(),
			'currency'          => get_woocommerce_currency(),
			'period'            => $terms->get_period(),
			'interval'          => $terms->get_interval(),
			'first_renewal_gmt' => $summary->get_first_renewal()->format( 'Y-m-d H:i:s' ),
			'max_cycles'        => $terms->get_max_cycles(),
			'final_payment_gmt' => null === $final_payment ? null : $final_payment->format( 'Y-m-d H:i:s' ),
			'management_url'    => self::get_management_url(),
		];
	}

	/**
	 * The terms for a button on a product's page, shown while the shopper has a subscription
	 * selected. Null when the product is not sold on a plan, or its plans cannot be read (logged).
	 * The figures depend on the plan the shopper selects, so the product form carries none; a
	 * gateway reads them from the cart once the product is in it.
	 *
	 * @param WC_Product $product The product.
	 * @return array{agreement_html: string, agreement_text: string, management_url: string}|null
	 */
	public static function for_product( WC_Product $product ): ?array {
		if ( ! self::is_sold_on_plans( $product ) ) {
			return null;
		}

		return self::agreement( TermsAgreementTexts::PRODUCT_PAGE_AGREEMENT ) + [
			'management_url' => self::get_management_url(),
		];
	}

	/**
	 * Whether a product is sold on at least one plan. A product whose plans cannot be read counts
	 * as not sold on plans, and the failure is logged.
	 *
	 * @param WC_Product $product The product.
	 */
	public static function is_sold_on_plans( WC_Product $product ): bool {
		if ( ! in_array( $product->get_type(), ApplicabilityStore::SUPPORTED_PRODUCT_TYPES, true ) ) {
			return false;
		}

		try {
			return [] !== ( new ProductPlanResolver() )->get_plans_for_product( (int) $product->get_id() );
		} catch ( RuntimeException $e ) {
			wc_get_logger()->error(
				sprintf( 'ExpressPaymentTerms: failed to read the plans of product %d: %s', $product->get_id(), $e->getMessage() ),
				[ 'source' => Package::EXTENSION_SLUG ]
			);

			return false;
		}
	}

	/**
	 * An agreement text as safe HTML and as plain text.
	 *
	 * @param string $text_id {@see TermsAgreementTexts::EXPRESS_AGREEMENT} or {@see TermsAgreementTexts::PRODUCT_PAGE_AGREEMENT}.
	 * @return array{agreement_html: string, agreement_text: string}
	 */
	private static function agreement( string $text_id ): array {
		$html = TermsAgreementTextRenderer::get_html( $text_id );

		return [
			'agreement_html' => $html,
			'agreement_text' => trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ),
		];
	}

	/**
	 * Where the shopper manages their subscriptions: their subscriptions in My account. Wallets
	 * such as Apple Pay show it with a recurring payment.
	 */
	private static function get_management_url(): string {
		return wc_get_page_id( 'myaccount' ) > 0 ? (string) wc_get_account_endpoint_url( Endpoints::LIST_ENDPOINT ) : '';
	}
}
