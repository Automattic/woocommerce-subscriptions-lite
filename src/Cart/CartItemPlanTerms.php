<?php
/**
 * CartItemPlanTerms - saves the plan's current terms on a cart item.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use RuntimeException;
use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the terms a cart item is priced and sold on.
 */
final class CartItemPlanTerms {

	/**
	 * Reads the current plan.
	 *
	 * @var ProductPlanResolver
	 */
	private $resolver;

	/**
	 * Build over the plan resolver.
	 *
	 * @param ProductPlanResolver $resolver Plan resolver.
	 */
	public function __construct( ProductPlanResolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * Save the plan's current terms on a cart item when it has none or different ones. A plan
	 * that no longer exists leaves the cart item as it is. The caller recalculates the totals.
	 *
	 * @param WC_Cart $cart          Cart.
	 * @param string  $cart_item_key Cart item key.
	 * @return bool Whether saved terms were replaced by different ones; false when there were none.
	 * @throws RuntimeException When the plan cannot be read.
	 */
	public function replace_outdated_terms( WC_Cart $cart, string $cart_item_key ): bool {
		$cart_item = $cart->cart_contents[ $cart_item_key ] ?? [];
		$plan_id   = CartPlanHooks::get_cart_item_plan_id( $cart_item );
		$plan      = $plan_id > 0 ? $this->resolver->get_plan( $plan_id ) : null;
		if ( null === $plan ) {
			return false;
		}

		$saved   = PlanSnapshot::from_cart_item( $cart_item );
		$current = PlanSnapshot::from_plan( $plan );
		if ( null !== $saved && $saved->get_terms_hash() === $current->get_terms_hash() ) {
			return false;
		}

		$cart->cart_contents[ $cart_item_key ][ PlanSnapshot::CART_ITEM_KEY ] = $current->to_array();

		return null !== $saved;
	}
}
