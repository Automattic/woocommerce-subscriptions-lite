<?php
/**
 * AddToCart - puts a product in the cart on the chosen plan.
 *
 * 1. `woocommerce_add_to_cart_validation` refuses an add with a plan that does not apply to the
 *    product, and a subscription-only product without a plan and without a default one
 *    ({@see ProductPlanResolver::get_default_plan()}). Lite decides which plans apply to a
 *    product, so the engine is not a second check.
 * 2. `woocommerce_add_cart_item_data` puts the plan id on the cart item, on every add path. It is
 *    part of the cart item key, so one product on two plans is two lines.
 * 3. `woocommerce_add_cart_item` saves the plan's terms on the cart item.
 *
 * An add whose plans cannot be read is refused, and the shopper never sees the database error.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use Exception;
use RuntimeException;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Validates the plan of an add to cart and saves it on the cart item.
 */
final class AddToCart {

	/**
	 * Tells which plans apply to a product.
	 *
	 * @var ProductPlanResolver
	 */
	private $resolver;

	/**
	 * Build over the plan resolver.
	 */
	public function __construct() {
		$this->resolver = new ProductPlanResolver();
	}

	/**
	 * Wire the hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_filter( 'woocommerce_add_to_cart_validation', [ $instance, 'validate_plan' ], 10, 6 );
		add_filter( 'woocommerce_add_cart_item_data', [ $instance, 'add_cart_item_data' ], 10, 2 );
		add_filter( 'woocommerce_add_cart_item', [ $instance, 'save_terms' ] );
	}

	/**
	 * Block the add when the selected plan does not apply to this product, or when a
	 * subscription-only product comes without a plan and has no default plan, which
	 * {@see self::add_cart_item_data()} then gives it. Runs for the product form, AJAX,
	 * the Store API and "order again"; a direct `WC_Cart::add_to_cart()` skips it, and
	 * {@see CartItemValidation} checks its line at checkout.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no
	 * types: WooCommerce itself passes an empty string as the variation id when the
	 * shopper has not chosen a variation.
	 *
	 * @param mixed $passed         Whether prior validators passed.
	 * @param mixed $product_id     Parent product id, or a variation id (AJAX).
	 * @param mixed $quantity       Add-to-cart quantity (unused).
	 * @param mixed $variation_id   Variation id (unused).
	 * @param mixed $variations     Variation attributes (unused).
	 * @param mixed $cart_item_data Cart item data.
	 */
	public function validate_plan( $passed, $product_id, $quantity = 0, $variation_id = 0, $variations = [], $cart_item_data = [] ): bool {
		$passed     = (bool) $passed;
		$product_id = absint( $product_id );
		if ( 0 === $product_id ) {
			return $passed;
		}
		$cart_item_data = is_array( $cart_item_data ) ? $cart_item_data : [];
		$plan_id        = $this->get_candidate_plan_id_for_cart_item( $cart_item_data );
		try {
			if ( null === $plan_id ) {
				if ( ! $this->resolver->needs_plan( $product_id ) ) {
					return $passed;
				}
				$default_plan_id = $this->get_default_plan_id( $product_id, $cart_item_data );
				if ( null !== $default_plan_id ) {
					return $passed;
				}
				/* translators: %s: product name */
				$message = __( '"%s" can only be purchased on a subscription plan.', 'woocommerce-subscriptions-lite' );
				wc_add_notice( sprintf( $message, CartMessages::get_product_name( wc_get_product( $product_id ) ) ), 'error' );
				return false;
			}
			$applicable = $this->resolver->is_plan_applicable_to_product( $plan_id, $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( '', sprintf( 'AddToCart: failed to read the plans of product %d on add to cart', $product_id ), $e );
			wc_add_notice( self::get_add_failed_message(), 'error' );
			return false;
		}
		if ( ! $applicable ) {
			/* translators: %s: product name */
			$message = __( 'The selected subscription plan is not available for "%s".', 'woocommerce-subscriptions-lite' );
			wc_add_notice( sprintf( $message, CartMessages::get_product_name( wc_get_product( $product_id ) ) ), 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * Validate the selected plan and attach it to the cart item. This method -
	 * not `validate_plan()` - is what makes the stored key trustworthy, so it
	 * cannot assume the input is already clean.
	 *
	 * `validate_plan()` only rejects (with a notice) on the customer-facing add
	 * paths and never modifies this accumulator, and it does not fire at all on a
	 * direct `WC()->cart->add_to_cart()`. So any `_wcsl_selling_plan_id` already in
	 * this accumulator is dropped first and re-added only when it applies to the
	 * product. A plan-less add gets the product's default plan, if it has one. Saved terms
	 * are dropped too: they come only from the plan, and must not reach the cart item key.
	 *
	 * @param array<string, mixed> $cart_item_data Cart item data accumulator.
	 * @param int                  $product_id     Parent product id (plans attach to the parent).
	 * @return array<string, mixed>
	 * @throws Exception When the plans cannot be read: `WC_Cart::add_to_cart()` shows the message
	 *                   and adds nothing, rather than adding the product as a one-time purchase.
	 */
	public function add_cart_item_data( array $cart_item_data, int $product_id ): array {
		$plan_id = $this->get_candidate_plan_id_for_cart_item( $cart_item_data );
		unset( $cart_item_data[ CartItemPlan::SELLING_PLAN_ID_KEY ], $cart_item_data[ PlanSnapshot::CART_ITEM_DATA_KEY ] );
		try {
			if ( null === $plan_id ) {
				$default_plan_id = $this->get_default_plan_id( $product_id, $cart_item_data );
				if ( null !== $default_plan_id ) {
					$cart_item_data[ CartItemPlan::SELLING_PLAN_ID_KEY ] = $default_plan_id;
				}
				return $cart_item_data;
			}
			$applicable = $this->resolver->is_plan_applicable_to_product( $plan_id, $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( '', sprintf( 'AddToCart: failed to read the plans of product %d on add to cart', $product_id ), $e );
			throw new Exception( esc_html( self::get_add_failed_message() ) );
		}
		if ( $applicable ) {
			$cart_item_data[ CartItemPlan::SELLING_PLAN_ID_KEY ] = $plan_id;
		}
		return $cart_item_data;
	}

	/**
	 * Save the plan's current terms on a cart item being added. They are saved after WooCommerce
	 * made the cart item key, so a plan change never splits one product and plan over two lines.
	 *
	 * The argument is untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $cart_item Cart item row.
	 * @return mixed
	 * @throws Exception When the plan cannot be read, so the product is not added.
	 */
	public function save_terms( $cart_item ) {
		if ( ! is_array( $cart_item ) ) {
			return $cart_item;
		}
		try {
			$terms = CartItemPlan::get_current_terms( $cart_item );
		} catch ( RuntimeException $e ) {
			throw new Exception( esc_html( self::get_add_failed_message() ) );
		}
		if ( null !== $terms ) {
			$cart_item[ PlanSnapshot::CART_ITEM_DATA_KEY ] = $terms->to_array();
		}

		return $cart_item;
	}

	/**
	 * The id of the plan a plan-less add of the product gets ({@see ProductPlanResolver::get_default_plan()}),
	 * or null. A container's child gets none: Lite does not sell plans inside containers.
	 *
	 * @param int                  $product_id     Product id.
	 * @param array<string, mixed> $cart_item_data Cart item data of the add.
	 * @throws RuntimeException When the plans cannot be read.
	 */
	private function get_default_plan_id( int $product_id, array $cart_item_data ): ?int {
		if ( ContainerProducts::is_child_cart_item( $cart_item_data ) ) {
			return null;
		}

		$plan = $this->resolver->get_default_plan( $product_id );

		return null !== $plan ? $plan->get_id() : null;
	}

	/**
	 * The notice for an add to cart refused because the plans could not be read.
	 */
	private static function get_add_failed_message(): string {
		return __( 'The subscription could not be added right now. Please try again.', 'woocommerce-subscriptions-lite' );
	}

	/**
	 * The selected plan id for this add-to-cart, from `$_POST` (classic + AJAX)
	 * or, failing that, the cart item data an extension filled. Null when neither
	 * carries a positive id. Whichever source it comes from, the value is only
	 * ever trusted after `ProductPlanResolver::is_plan_applicable_to_product()` - this
	 * method just reads and sanitizes the candidate.
	 *
	 * @param array<string, mixed> $cart_item_data Cart item data.
	 */
	private function get_candidate_plan_id_for_cart_item( array $cart_item_data ): ?int {
		$posted = self::get_posted_plan_id();
		if ( null !== $posted ) {
			return $posted;
		}
		if ( isset( $cart_item_data[ CartItemPlan::SELLING_PLAN_ID_KEY ] ) && is_scalar( $cart_item_data[ CartItemPlan::SELLING_PLAN_ID_KEY ] ) ) {
			$plan_id = absint( $cart_item_data[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
			return $plan_id > 0 ? $plan_id : null;
		}
		return null;
	}

	/**
	 * Read `_wcsl_selling_plan_id` from the add-to-cart POST. Null when absent (the
	 * one-time radio leaves the `<select>` disabled, so the field is not sent)
	 * or non-positive. The `is_string` guard rejects array-shaped tampers
	 * (`_wcsl_selling_plan_id[]=99`), which `absint()` would otherwise coerce to 1.
	 *
	 * No nonce: WooCommerce's add-to-cart form carries none by design; the
	 * validation hook defends tampered values.
	 */
	private static function get_posted_plan_id(): ?int {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Woo add-to-cart carries no nonce by design; absint() sanitizes.
		$raw = isset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] ) && is_string( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] )
			? wp_unslash( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] )
			: '';
		// phpcs:enable
		if ( '' === $raw ) {
			return null;
		}
		$plan_id = absint( $raw );
		return $plan_id > 0 ? $plan_id : null;
	}
}
