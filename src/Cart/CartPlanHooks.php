<?php
/**
 * Cart-side round-trip for the PDP picker's `_wcsl_selling_plan_id` selection.
 *
 * WooCommerce cart hooks carry the chosen plan from PDP form-submit through the
 * cart and into the order's line-item meta:
 *
 *  1. `woocommerce_add_to_cart_validation` - reject the add when the posted plan
 *     id does not apply to the product (URL-tamper defense), or when a
 *     subscription-only product comes without a plan and has no default plan
 *     ({@see ProductPlanResolver::get_default_plan()}). Applicability is
 *     Lite-owned, so the engine is not a backstop; the resolver is the gate.
 *  2. `woocommerce_add_cart_item_data` - attach the validated plan id to the
 *     cart item, or for a plan-less add the product's default plan, on every add
 *     path, a direct `WC_Cart::add_to_cart()` included; a container's child gets
 *     none. A plain int; part of the cart_id hash, so the same product on two
 *     plans is two rows, and it survives session restore with no hydration
 *     filter.
 *  3. `woocommerce_add_to_cart` (19), `woocommerce_cart_loaded_from_session` (5) and
 *     `woocommerce_before_calculate_totals` - update the plan of each cart item's product
 *     object in {@see CartItemPlanPrice}, once other plugins' per-item filters have run, so
 *     every read of its price gives the plan's cycle-1 recurring amount and cart, checkout,
 *     and the order total reflect what the picker promised. The plan's terms are saved on the
 *     cart item ({@see PlanSnapshot::CART_ITEM_KEY}) after its key is made, so they are not in
 *     the cart_id hash; {@see OutdatedPlanTerms} replaces them when the plan changed.
 *  4. `woocommerce_get_item_data` - a plan-label row under the line (relayed to
 *     the Blocks cart automatically). Frequency lives on the price, not here.
 *  5. `woocommerce_cart_item_price` / `_subtotal` - append the cadence to the
 *     classic price/subtotal ("$21.60 / month").
 *  6. `woocommerce_checkout_create_order_line_item` - copy the cart item's terms to the
 *     order line item ({@see PlanSnapshot}); `Checkout\ContractCreationHandler`
 *     reads them. Fires for both classic and Blocks checkout.
 *  7. `woocommerce_check_cart_items` / `woocommerce_store_api_validate_cart_item` -
 *     refuse checkout while a line's plan could not be read, is no longer
 *     available, or is missing on a subscription-only product.
 *
 * A failed plan read fails closed where money is decided: the add is refused,
 * checkout is refused or stopped, and the shopper never sees the database error.
 * A cart item with saved terms keeps its price and wording. A failure is logged once
 * per cart item per request ({@see PlanReadFailureLog}).
 *
 * Mixed-cart guards are out of scope: this module keeps mixed
 * carts working, it does not police them.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use Exception;
use RuntimeException;
use WC_Cart;
use WC_Product;
use WP_Error;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;

defined( 'ABSPATH' ) || exit;

/**
 * Cart-side selling-plan plumbing. Instance state is the plan resolver, the writer of the
 * cart item terms, and the terms the cart item products are priced on.
 */
final class CartPlanHooks {

	/**
	 * The plan id's key in the add-to-cart request and on cart item data. The order
	 * line item carries the plan's terms instead ({@see PlanSnapshot::ORDER_ITEM_META_KEY}).
	 */
	public const SELLING_PLAN_ID_KEY = '_wcsl_selling_plan_id';

	/**
	 * Applicability-aware resolver: the plans that apply to a product. The
	 * add-to-cart validation gate.
	 *
	 * @var ProductPlanResolver
	 */
	private $resolver;

	/**
	 * The terms the cart item products are priced on.
	 *
	 * @var CartItemPlanPrice
	 */
	private $cart_item_prices;

	/**
	 * Saves the plan's current terms on a cart item.
	 *
	 * @var CartItemPlanTerms
	 */
	private $cart_item_terms;

	/**
	 * Construct the module with the applicability resolver it gates adds through.
	 *
	 * @param ProductPlanResolver|null $resolver Applicability resolver; defaults to a real one.
	 */
	public function __construct( ?ProductPlanResolver $resolver = null ) {
		$this->resolver         = $resolver ?? new ProductPlanResolver();
		$this->cart_item_prices = new CartItemPlanPrice();
		$this->cart_item_terms  = new CartItemPlanTerms( $this->resolver );
	}

	/**
	 * Wire the cart-side hooks. Called once from the Lite bootstrap.
	 */
	public static function register(): void {
		$instance = new self();
		add_filter( 'woocommerce_add_to_cart_validation', [ $instance, 'validate_plan' ], 10, 6 );
		add_filter( 'woocommerce_add_cart_item_data', [ $instance, 'add_cart_item_data' ], 10, 2 );
		add_action( 'woocommerce_add_to_cart', [ $instance, 'update_added_cart_item_plan' ], 19, 1 );
		add_action( 'woocommerce_cart_loaded_from_session', [ $instance, 'update_cart_plans' ], 5, 1 );
		add_action( 'woocommerce_before_calculate_totals', [ $instance, 'update_cart_plans' ], 10, 1 );
		$instance->cart_item_prices->register();
		add_filter( 'woocommerce_get_item_data', [ $instance, 'get_item_data' ], 10, 2 );
		add_filter( 'woocommerce_cart_item_price', [ $instance, 'cart_item_price' ], 10, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', [ $instance, 'cart_item_subtotal' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', [ $instance, 'copy_to_line_item_meta' ], 10, 3 );
		add_action( 'woocommerce_check_cart_items', [ $instance, 'check_cart_items' ] );
		add_action( 'woocommerce_store_api_validate_cart_item', [ $instance, 'validate_cart_item' ], 10, 2 );
	}

	/**
	 * Block the add when the selected plan does not apply to this product, or when a
	 * subscription-only product comes without a plan and has no default plan, which
	 * {@see self::add_cart_item_data()} then gives it. Runs for the product form, AJAX,
	 * the Store API and "order again"; a direct `WC_Cart::add_to_cart()` skips it, and
	 * {@see self::get_cart_item_error()} checks its line at checkout.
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
				wc_add_notice( sprintf( $message, self::get_message_product_name( wc_get_product( $product_id ) ) ), 'error' );
				return false;
			}
			$applicable = $this->resolver->is_plan_applicable_to_product( $plan_id, $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( '', sprintf( 'CartPlanHooks: failed to read the plans of product %d on add to cart', $product_id ), $e );
			wc_add_notice( self::get_add_failed_message(), 'error' );
			return false;
		}
		if ( ! $applicable ) {
			/* translators: %s: product name */
			$message = __( 'The selected subscription plan is not available for "%s".', 'woocommerce-subscriptions-lite' );
			wc_add_notice( sprintf( $message, self::get_message_product_name( wc_get_product( $product_id ) ) ), 'error' );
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
		unset( $cart_item_data[ self::SELLING_PLAN_ID_KEY ], $cart_item_data[ PlanSnapshot::CART_ITEM_KEY ] );
		try {
			if ( null === $plan_id ) {
				$default_plan_id = $this->get_default_plan_id( $product_id, $cart_item_data );
				if ( null !== $default_plan_id ) {
					$cart_item_data[ self::SELLING_PLAN_ID_KEY ] = $default_plan_id;
				}
				return $cart_item_data;
			}
			$applicable = $this->resolver->is_plan_applicable_to_product( $plan_id, $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( '', sprintf( 'CartPlanHooks: failed to read the plans of product %d on add to cart', $product_id ), $e );
			throw new Exception( esc_html( self::get_add_failed_message() ) );
		}
		if ( $applicable ) {
			$cart_item_data[ self::SELLING_PLAN_ID_KEY ] = $plan_id;
		}
		return $cart_item_data;
	}

	/**
	 * Update the plan of a cart item just added, after the per-item filters of the add, so a
	 * price they set is the base the plan applies to.
	 *
	 * The argument is untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 */
	public function update_added_cart_item_plan( $cart_item_key ): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! is_string( $cart_item_key ) ) {
			return;
		}
		$this->update_plan_on_cart_item( $cart, $cart_item_key );
	}

	/**
	 * Update the plan of every cart item: when the cart is loaded from the session, which does
	 * not recalculate the totals, and again before the totals, so replaced terms change the price,
	 * and a cart item whose plan could not be read earlier in the request is priced once it can
	 * be. The session load also covers a cart item restored after
	 * its removal, which gets a new product object.
	 *
	 * @param WC_Cart $cart Current cart.
	 */
	public function update_cart_plans( WC_Cart $cart ): void {
		foreach ( array_keys( $cart->get_cart_contents() ) as $cart_item_key ) {
			$this->update_plan_on_cart_item( $cart, (string) $cart_item_key );
		}
	}

	/**
	 * Price a cart item's product object ({@see CartItemPlanPrice}) on the terms saved on the cart
	 * item. A cart item with a plan and no terms gets the plan's current ones first. When that
	 * read fails, the product keeps its own price, and the cart check refuses the cart item.
	 *
	 * @param WC_Cart $cart          Cart.
	 * @param string  $cart_item_key Cart item key.
	 */
	private function update_plan_on_cart_item( WC_Cart $cart, string $cart_item_key ): void {
		$cart_item = $cart->cart_contents[ $cart_item_key ] ?? [];
		$product   = $cart_item['data'] ?? null;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		if ( self::get_cart_item_plan_id( $cart_item ) > 0 && null === PlanSnapshot::from_cart_item( $cart_item ) ) {
			try {
				$this->cart_item_terms->replace_outdated_terms( $cart, $cart_item_key );
			} catch ( RuntimeException $e ) {
				PlanReadFailureLog::log( $cart_item_key, sprintf( 'CartPlanHooks: failed to read the plan of cart item %s for its price', $cart_item_key ), $e );
			}
		}
		$terms = PlanSnapshot::from_cart_item( $cart->cart_contents[ $cart_item_key ] );
		if ( null !== $terms ) {
			$this->cart_item_prices->set_terms( $product, $terms->get_pricing_terms() );
		} else {
			$this->cart_item_prices->remove_terms( $product );
		}
	}

	/**
	 * Add a plan-name row under the cart line. Frequency is not repeated here -
	 * it rides the price (see {@see self::cart_item_price()}). Relayed into the
	 * Blocks cart by core's Store API. A cart item without saved terms adds no row.
	 *
	 * @param array<int, array{key:string,value:string,display?:string}> $item_data Existing rows.
	 * @param array<string, mixed>                                       $cart_item Cart item row.
	 * @return array<int, array{key:string,value:string,display?:string}>
	 */
	public function get_item_data( array $item_data, array $cart_item ): array {
		$terms = PlanSnapshot::from_cart_item( $cart_item );
		if ( null === $terms ) {
			return $item_data;
		}
		$item_data[] = [
			'key'     => __( 'Subscription', 'woocommerce-subscriptions-lite' ),
			'value'   => PlanOptionFormatter::plan_label( $terms->get_billing_terms() ),
			'display' => '',
		];
		return $item_data;
	}

	/**
	 * Append the cadence to the classic cart/checkout unit price
	 * ("$21.60 every 1 month"). The price value is already the line's plan price
	 * ({@see CartItemPlanPrice}).
	 *
	 * @param string               $price_html Formatted price HTML.
	 * @param array<string, mixed> $cart_item  Cart item row.
	 * @return string
	 */
	public function cart_item_price( string $price_html, array $cart_item ): string {
		return $this->append_cadence( $price_html, $cart_item );
	}

	/**
	 * Append the cadence to the classic cart/checkout line subtotal.
	 *
	 * @param string               $subtotal_html Formatted subtotal HTML.
	 * @param array<string, mixed> $cart_item     Cart item row.
	 * @return string
	 */
	public function cart_item_subtotal( string $subtotal_html, array $cart_item ): string {
		return $this->append_cadence( $subtotal_html, $cart_item );
	}

	/**
	 * Copy the cart item's terms to the order line item, so the order carries exactly what the
	 * shopper was shown and a later plan change does not reach it; consumed by
	 * `ContractCreationHandler`. The plan is not read here.
	 *
	 * @param \WC_Order_Item_Product $order_item    Order line item being created.
	 * @param string                 $cart_item_key Cart item key (unused).
	 * @param array<string, mixed>   $values        Cart item row.
	 * @throws Exception When a cart item with a plan has no terms: classic and Store API checkout
	 *                   stop and show the message, so nothing is charged for an order without its plan.
	 */
	public function copy_to_line_item_meta( $order_item, string $cart_item_key, array $values ): void {
		if ( self::get_cart_item_plan_id( $values ) <= 0 ) {
			return;
		}
		$terms = PlanSnapshot::from_cart_item( $values );
		if ( null === $terms ) {
			throw new Exception( esc_html( self::get_checkout_failed_message() ) );
		}
		$order_item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, $terms->to_array(), true );
	}

	/**
	 * Refuse classic checkout for a line with an error. Checkout calculates the totals before this
	 * check; the cart and checkout pages run it before their totals, so their render may not show
	 * a failed pricing read.
	 */
	public function check_cart_items(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $cart_item ) {
			$error = $this->get_cart_item_error( $cart_item );
			if ( null !== $error && ! wc_has_notice( $error->get_error_message(), 'error' ) ) {
				wc_add_notice( $error->get_error_message(), 'error' );
			}
		}
	}

	/**
	 * Refuse Store API (block) checkout for a line with an error.
	 *
	 * The arguments are untyped and checked here, because an action guarantees no types.
	 *
	 * @param mixed $product   Product of the cart item (unused).
	 * @param mixed $cart_item Cart item row.
	 * @throws RouteException When the line cannot be checked out.
	 */
	public function validate_cart_item( $product, $cart_item ): void {
		if ( ! is_array( $cart_item ) ) {
			return;
		}
		$error = $this->get_cart_item_error( $cart_item );
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Block checkout shows the message as text.
			throw new RouteException( esc_html( (string) $error->get_error_code() ), $error->get_error_message(), 409 );
		}
	}

	/**
	 * Why a line cannot be checked out: its plan cannot be read or is no longer available, it has
	 * no saved terms, or its product is subscription-only and it has no plan. Null when it can.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	private function get_cart_item_error( array $cart_item ): ?WP_Error {
		$cart_item_key = (string) ( $cart_item['key'] ?? '' );
		$plan_id       = self::get_cart_item_plan_id( $cart_item );
		try {
			$plan = $plan_id > 0 ? $this->resolver->get_plan( $plan_id ) : null;
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( $cart_item_key, sprintf( 'CartPlanHooks: failed to read the plan of cart item %s for the cart check', $cart_item_key ), $e );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_read_failed', self::get_checkout_failed_message() );
		}
		if ( null !== $plan ) {
			return null !== PlanSnapshot::from_cart_item( $cart_item )
				? null
				: new WP_Error( 'woocommerce_subscriptions_lite_plan_read_failed', self::get_checkout_failed_message() );
		}
		$product = $cart_item['data'];
		if ( $plan_id > 0 ) {
			/* translators: %s: product name */
			$message = __( 'The subscription plan you selected for "%s" is no longer available. Please update your cart to continue.', 'woocommerce-subscriptions-lite' );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_unavailable', sprintf( $message, self::get_message_product_name( $product ) ) );
		}
		// A container decides how its children are sold, so they need no plan.
		if ( $this->resolver->needs_plan( $product->get_id() ) && ! ContainerProducts::is_child_cart_item( $cart_item ) ) {
			/* translators: %s: product name */
			$message = __( '"%s" can only be purchased on a subscription plan. Please update your cart to continue.', 'woocommerce-subscriptions-lite' );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_required', sprintf( $message, self::get_message_product_name( $product ) ) );
		}

		return null;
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
	 * The product name for a customer message: no tags, so it is safe in a notice, and no
	 * entities, because block checkout shows the message as text.
	 *
	 * @param WC_Product|null|false $product Product or variation.
	 */
	public static function get_message_product_name( $product ): string {
		return $product instanceof WC_Product ? wp_strip_all_tags( $product->get_name() ) : '';
	}

	/**
	 * Id of the plan a cart item was added on; 0 for a one-time cart item.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	public static function get_cart_item_plan_id( array $cart_item ): int {
		return absint( $cart_item[ self::SELLING_PLAN_ID_KEY ] ?? 0 );
	}

	/**
	 * Append " {cadence}" to a formatted price string for a plan line. A line without saved
	 * terms appends nothing.
	 *
	 * @param string               $html      Formatted price/subtotal HTML.
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @return string
	 */
	private function append_cadence( string $html, array $cart_item ): string {
		$terms = PlanSnapshot::from_cart_item( $cart_item );
		if ( null === $terms ) {
			return $html;
		}
		// Wrap the suffix so it is styleable and does not inherit stray styling
		// from a preceding closed price element.
		return $html . ' <span class="wc-subscriptions-lite-cadence">' . esc_html( PlanOptionFormatter::cadence_suffix( $terms->get_billing_terms() ) ) . '</span>';
	}

	/**
	 * The notice for an add to cart refused because the plans could not be read.
	 */
	private static function get_add_failed_message(): string {
		return __( 'The subscription could not be added right now. Please try again.', 'woocommerce-subscriptions-lite' );
	}

	/**
	 * The error for a checkout refused because a line's plan could not be read.
	 */
	public static function get_checkout_failed_message(): string {
		return __( 'Your subscription could not be processed right now. Please try again.', 'woocommerce-subscriptions-lite' );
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
		if ( isset( $cart_item_data[ self::SELLING_PLAN_ID_KEY ] ) && is_scalar( $cart_item_data[ self::SELLING_PLAN_ID_KEY ] ) ) {
			$plan_id = absint( $cart_item_data[ self::SELLING_PLAN_ID_KEY ] );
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
		$raw = isset( $_POST[ self::SELLING_PLAN_ID_KEY ] ) && is_string( $_POST[ self::SELLING_PLAN_ID_KEY ] )
			? wp_unslash( $_POST[ self::SELLING_PLAN_ID_KEY ] )
			: '';
		// phpcs:enable
		if ( '' === $raw ) {
			return null;
		}
		$plan_id = absint( $raw );
		return $plan_id > 0 ? $plan_id : null;
	}
}
