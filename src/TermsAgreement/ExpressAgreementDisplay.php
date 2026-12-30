<?php
/**
 * ExpressAgreementDisplay - prints the express agreement where express payment buttons are drawn
 * on the classic cart, the classic checkout and the product page.
 *
 * Gateways draw their express buttons at the same positions: after the add-to-cart form, with
 * the proceed-to-checkout button, and before the checkout's customer details. Lite prints its
 * agreement there whenever a subscription is involved, whether or not a gateway drew a button,
 * so no button is left without it. On the product page the agreement shows while a
 * subscription is selected, through the plan picker's Interactivity API store.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\TermsAgreement
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\TermsAgreement;

use WC_Cart;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanPicker;

defined( 'ABSPATH' ) || exit;

/**
 * The express agreement beside express payment buttons.
 */
final class ExpressAgreementDisplay {

	public const CART_TEMPLATE = 'checkout/express-agreement.php';

	public const PRODUCT_TEMPLATE = 'single-product/express-agreement.php';

	/**
	 * Wire the hooks. Called once from the Lite bootstrap. The priorities come after the ones
	 * gateways draw their buttons with (1 on the product page and at checkout, 21 in the cart).
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'woocommerce_after_add_to_cart_form', [ $instance, 'print_product_agreement' ], 20 );
		add_action( 'woocommerce_proceed_to_checkout', [ $instance, 'print_cart_agreement' ], 30 );
		add_action( 'woocommerce_checkout_before_customer_details', [ $instance, 'print_cart_agreement' ], 20 );
	}

	/**
	 * Print the express agreement for the cart, when it contains a subscription.
	 */
	public function print_cart_agreement(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! CartItemPlan::has_item_with_plan( $cart ) ) {
			return;
		}

		wc_get_template(
			self::CART_TEMPLATE,
			[ 'agreement_html' => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::EXPRESS_AGREEMENT ) ],
			'',
			Package::get_path() . '/templates/'
		);
	}

	/**
	 * Print the product page agreement for the product being rendered, when it is sold on a plan.
	 * It starts hidden when the product also sells one-time, or is variable with no variation
	 * shown; the plan picker's store shows it while a subscription is selected.
	 */
	public function print_product_agreement(): void {
		global $product;

		if ( ! $product instanceof WC_Product || ! ExpressPaymentTerms::is_sold_on_plans( $product ) ) {
			return;
		}

		$applicability = ( new ApplicabilityStore() )->get( (int) $product->get_id() );

		wc_get_template(
			self::PRODUCT_TEMPLATE,
			[
				'agreement_html'   => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::PRODUCT_PAGE_AGREEMENT ),
				'product_id'       => (int) $product->get_id(),
				'initially_hidden' => $applicability->allows_one_time() || 'variable' === $product->get_type(),
				'store_namespace'  => PlanPicker::STORE_NAMESPACE,
			],
			'',
			Package::get_path() . '/templates/'
		);
	}
}
