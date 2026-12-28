<?php
/**
 * OrderItemPlan - saves a cart item's plan terms on its order line.
 *
 * Runs for classic and block checkout. {@see ContractCreationHandler} creates the subscription
 * from the saved terms.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use Exception;
use WC_Order_Item_Product;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartMessages;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the plan terms of order lines.
 */
final class OrderItemPlan {

	/**
	 * Wire the hook. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', [ new self(), 'copy_to_line_item_meta' ], 10, 3 );
	}

	/**
	 * Copy the cart item's terms to the order line item, so a later plan change does not reach
	 * the order. The plan is not read here.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $order_item    Order line item being created.
	 * @param mixed $cart_item_key Cart item key (unused).
	 * @param mixed $values        Cart item row.
	 * @throws Exception When a cart item with a plan has no terms: classic and Store API checkout
	 *                   stop and show the message, so nothing is charged for an order without its plan.
	 */
	public function copy_to_line_item_meta( $order_item, $cart_item_key = '', $values = [] ): void {
		if ( ! $order_item instanceof WC_Order_Item_Product || ! is_array( $values ) || CartItemPlan::get_plan_id( $values ) <= 0 ) {
			return;
		}
		$terms = PlanSnapshot::from_cart_item( $values );
		if ( null === $terms ) {
			throw new Exception( esc_html( CartMessages::get_checkout_failed_message() ) );
		}
		$order_item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, $terms->to_array(), true );
	}
}
