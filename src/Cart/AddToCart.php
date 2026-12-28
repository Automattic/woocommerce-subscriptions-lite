<?php
/**
 * AddToCart - puts a product in the cart on the chosen plan.
 *
 * An add is checked first, then the plan id goes on the cart item, then the plan's terms. The plan
 * id is part of the cart item key, so one product on two plans is two lines. An add whose plans
 * cannot be read is refused, and the shopper never sees the database error.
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
	 * Refuse an add on a plan that does not apply to the product, and an add without a plan of a
	 * subscription-only product that has no default plan.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types: WooCommerce
	 * passes an empty string as the variation id when the shopper has not chosen a variation.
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
	 * Put the plan id on the cart item: the selected plan when it applies to the product, or the
	 * product's default plan when none was selected. A plan id or terms already in the data are not
	 * trusted: a direct `WC_Cart::add_to_cart()` never ran {@see self::validate_plan()}.
	 *
	 * The arguments are untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $cart_item_data Cart item data.
	 * @param mixed $product_id     Parent product id (plans attach to the parent).
	 * @return array<string, mixed>
	 * @throws Exception When the plans cannot be read, so the product is not added as a one-time purchase.
	 */
	public function add_cart_item_data( $cart_item_data, $product_id = 0 ): array {
		$cart_item_data = is_array( $cart_item_data ) ? $cart_item_data : [];
		$product_id     = absint( $product_id );
		$plan_id        = $this->get_candidate_plan_id_for_cart_item( $cart_item_data );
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
	 * The plan id selected for this add, from the posted form or else the cart item data. Null when
	 * neither has a positive id. The caller checks that the plan applies to the product.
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
	 * The plan id in the add-to-cart form, or null when it is absent or not positive. An array is
	 * ignored, because `absint()` would turn it into 1. WooCommerce's form carries no nonce.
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
