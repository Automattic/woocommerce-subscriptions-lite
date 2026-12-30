<?php
/**
 * Express payment agreement - beside the express payment buttons of the classic cart and checkout.
 *
 * This template can be overridden by copying it to
 * yourtheme/woocommerce/checkout/express-agreement.php.
 *
 * Shown when the cart contains a subscription, under the position where payment gateways draw
 * their express payment buttons (Apple Pay, Google Pay and similar).
 *
 * @var string $agreement_html The express agreement, as safe HTML.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 * @version 0.1.0
 */

defined( 'ABSPATH' ) || exit;
?>

<p class="wc-subscriptions-lite-express-agreement"><?php echo wp_kses_post( $agreement_html ); ?></p>
