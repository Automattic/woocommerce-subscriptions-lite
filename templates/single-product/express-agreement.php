<?php
/**
 * Product page express payment agreement - under the express payment buttons of the product page.
 *
 * This template can be overridden by copying it to
 * yourtheme/woocommerce/single-product/express-agreement.php.
 *
 * Rendered after the add-to-cart form of a product sold on a plan, under the position where
 * payment gateways draw their express payment buttons. The plan picker's Interactivity API store
 * shows it while a subscription is selected and hides it on the one-time option; the server
 * paints the state the page starts in.
 *
 * @var string $agreement_html   The product page agreement, as safe HTML.
 * @var int    $product_id       The product.
 * @var bool   $initially_hidden Whether the page starts with the one-time option, or with no variation shown.
 * @var string $store_namespace  The plan picker's Interactivity API store.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 * @version 0.1.0
 */

defined( 'ABSPATH' ) || exit;

$wcsl_context = (string) wp_json_encode(
	[
		'productId'       => (string) $product_id,
		'initiallyHidden' => $initially_hidden,
	]
);
?>

<p
	class="wc-subscriptions-lite-express-agreement wc-subscriptions-lite-express-agreement--product"
	data-wp-interactive="<?php echo esc_attr( $store_namespace ); ?>"
	data-wp-context="<?php echo esc_attr( $wcsl_context ); ?>"
	data-wp-bind--hidden="state.isAgreementHidden"
	<?php if ( $initially_hidden ) : ?>
		hidden
	<?php endif; ?>
><?php echo wp_kses_post( $agreement_html ); ?></p>
