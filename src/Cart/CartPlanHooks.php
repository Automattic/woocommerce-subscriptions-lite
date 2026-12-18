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
 *     and the order total reflect what the picker promised. The plan id sits beside the
 *     product on the cart item, not on it, and the price filter sees only the product.
 *  4. `woocommerce_get_item_data` - a plan-label row under the line (relayed to
 *     the Blocks cart automatically). Frequency lives on the price, not here.
 *  5. `woocommerce_cart_item_price` / `_subtotal` - append the cadence to the
 *     classic price/subtotal ("$21.60 / month").
 *  6. `woocommerce_checkout_create_order_line_item` - save the plan's terms on the
 *     order line item ({@see PlanSnapshot}); `Checkout\ContractCreationHandler`
 *     reads them. Fires for both classic and Blocks checkout.
 *  7. `woocommerce_check_cart_items` / `woocommerce_store_api_validate_cart_item` -
 *     refuse checkout while a line's plan could not be read, is no longer
 *     available, or is missing on a subscription-only product.
 *
 * A failed plan read fails closed where money is decided: the add is refused,
 * checkout is refused or stopped, and the shopper never sees the database error.
 * The display filters leave the line without its plan label and cadence. The
 * pricing and the display filters log a cart item's failure once per request
 * ({@see PlanReadFailureLog}).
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
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;

defined( 'ABSPATH' ) || exit;

/**
 * Cart-side selling-plan plumbing. Instance state is the plan resolver, the plans the
 * cart item products are priced on, and the cart items whose plan could not be read for
 * their pricing in this request.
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
	 * The plans the cart item products are priced on.
	 *
	 * @var CartItemPlanPrice
	 */
	private $cart_item_prices;

	/**
	 * Keys of the cart items whose plan could not be read while pricing them in this request:
	 * their price may not be the plan's, so checkout is refused.
	 *
	 * @var array<string, true>
	 */
	private $unpriced_cart_items = [];

	/**
	 * Construct the module with the applicability resolver it gates adds through.
	 *
	 * @param ProductPlanResolver|null $resolver Applicability resolver; defaults to a real one.
	 */
	public function __construct( ?ProductPlanResolver $resolver = null ) {
		$this->resolver         = $resolver ?? new ProductPlanResolver();
		$this->cart_item_prices = new CartItemPlanPrice();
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
		if ( null === $plan_id ) {
			if ( ! $this->resolver->needs_plan( $product_id ) ) {
				return $passed;
			}
			try {
				$default_plan_id = $this->get_default_plan_id( $product_id, $cart_item_data );
			} catch ( RuntimeException $e ) {
				PlanReadFailureLog::log( '', sprintf( 'CartPlanHooks: failed to read the plans of product %d on add to cart', $product_id ), $e );
				wc_add_notice( self::get_add_failed_message(), 'error' );
				return false;
			}
			if ( null !== $default_plan_id ) {
				return $passed;
			}
			/* translators: %s: product name */
			$message = __( '"%s" can only be purchased on a subscription plan.', 'woocommerce-subscriptions-lite' );
			wc_add_notice( esc_html( sprintf( $message, self::get_product_name( $product_id ) ) ), 'error' );
			return false;
		}
		try {
			$applicable = $this->resolver->is_plan_applicable_to_product( $plan_id, $product_id );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( '', sprintf( 'CartPlanHooks: failed to read the plans of product %d on add to cart', $product_id ), $e );
			wc_add_notice( self::get_add_failed_message(), 'error' );
			return false;
		}
		if ( ! $applicable ) {
			/* translators: %s: product name */
			$message = __( 'The selected subscription plan is not available for "%s".', 'woocommerce-subscriptions-lite' );
			wc_add_notice( esc_html( sprintf( $message, self::get_product_name( $product_id ) ) ), 'error' );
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
	 * product. A plan-less add gets the product's default plan, if it has one.
	 *
	 * @param array<string, mixed> $cart_item_data Cart item data accumulator.
	 * @param int                  $product_id     Parent product id (plans attach to the parent).
	 * @return array<string, mixed>
	 * @throws Exception When the plans cannot be read: `WC_Cart::add_to_cart()` shows the message
	 *                   and adds nothing, rather than adding the product as a one-time purchase.
	 */
	public function add_cart_item_data( array $cart_item_data, int $product_id ): array {
		$plan_id = $this->get_candidate_plan_id_for_cart_item( $cart_item_data );
		unset( $cart_item_data[ self::SELLING_PLAN_ID_KEY ] );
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
		$cart_contents = $cart->get_cart_contents();
		if ( isset( $cart_contents[ $cart_item_key ] ) ) {
			$this->update_plan_on_cart_item( $cart_item_key, $cart_contents[ $cart_item_key ] );
		}
	}

	/**
	 * Update the plan of every cart item: when the cart is loaded from the session, which does
	 * not recalculate the totals, and again before the totals, so a plan that is no longer
	 * available stops pricing its cart item, and one whose plan could not be read earlier in the
	 * request is priced once it can be. The session load also covers a cart item restored after
	 * its removal, which gets a new product object.
	 *
	 * @param WC_Cart $cart Current cart.
	 */
	public function update_cart_plans( WC_Cart $cart ): void {
		foreach ( $cart->get_cart_contents() as $cart_item_key => $cart_item ) {
			$this->update_plan_on_cart_item( (string) $cart_item_key, $cart_item );
		}
	}

	/**
	 * Set the plan of a cart item's product object ({@see CartItemPlanPrice}), or remove it when
	 * the cart item has no plan or its plan is no longer available. A plan that cannot be read
	 * leaves the cart item as it is, without throwing, and records it so checkout is refused; a
	 * later read that succeeds clears the record.
	 *
	 * @param string               $cart_item_key Cart item key.
	 * @param array<string, mixed> $cart_item     Cart item row.
	 */
	private function update_plan_on_cart_item( string $cart_item_key, array $cart_item ): void {
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		try {
			$plan = $this->resolve_cart_item_plan( $cart_item );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( $cart_item_key, sprintf( 'CartPlanHooks: failed to read the plan of cart item %s for its price', $cart_item_key ), $e );
			$this->unpriced_cart_items[ $cart_item_key ] = true;
			return;
		}
		unset( $this->unpriced_cart_items[ $cart_item_key ] );
		if ( $plan instanceof PlanView ) {
			$this->cart_item_prices->set_plan( $product, $plan );
		} else {
			$this->cart_item_prices->remove_plan( $product );
		}
	}

	/**
	 * Add a plan-name row under the cart line. Frequency is not repeated here -
	 * it rides the price (see {@see self::cart_item_price()}). Relayed into the
	 * Blocks cart by core's Store API. A plan that cannot be read adds no row.
	 *
	 * @param array<int, array{key:string,value:string,display?:string}> $item_data Existing rows.
	 * @param array<string, mixed>                                       $cart_item Cart item row.
	 * @return array<int, array{key:string,value:string,display?:string}>
	 */
	public function get_item_data( array $item_data, array $cart_item ): array {
		try {
			$plan = $this->resolve_cart_item_plan( $cart_item );
		} catch ( RuntimeException $e ) {
			self::log_display_read_failure( $cart_item, $e );
			return $item_data;
		}
		if ( ! $plan instanceof PlanView ) {
			return $item_data;
		}
		$item_data[] = [
			'key'     => __( 'Subscription', 'woocommerce-subscriptions-lite' ),
			'value'   => PlanOptionFormatter::plan_label( $plan ),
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
	 * Save the plan's terms on the order line item, so a later plan change does not reach
	 * the order; consumed by `ContractCreationHandler`.
	 *
	 * Gated on the same {@see self::resolve_cart_item_plan()} resolution the pricing and
	 * display use: a line whose plan no longer resolves is priced as one-time,
	 * so it must not carry plan meta either (else the order would look like a
	 * subscription the shopper was not charged for). The three consumers of a
	 * line - price, order meta, and the Blocks subscription flag - stay in
	 * agreement.
	 *
	 * @param \WC_Order_Item_Product $order_item    Order line item being created.
	 * @param string                 $cart_item_key Cart item key, for the log.
	 * @param array<string, mixed>   $values        Cart item row.
	 * @throws Exception When the plan cannot be read: classic and Store API checkout stop and show
	 *                   the message, so nothing is charged for an order without its plan.
	 */
	public function copy_to_line_item_meta( $order_item, string $cart_item_key, array $values ): void {
		try {
			$plan = $this->resolve_cart_item_plan( $values );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( '', sprintf( 'CartPlanHooks: failed to read the plan of cart item %s at checkout', $cart_item_key ), $e );
			throw new Exception( esc_html( self::get_checkout_failed_message() ) );
		}
		if ( ! $plan instanceof PlanView ) {
			return;
		}
		$order_item->add_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $plan )->to_array(), true );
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
			if ( null !== $error && ! wc_has_notice( esc_html( $error->get_error_message() ), 'error' ) ) {
				wc_add_notice( esc_html( $error->get_error_message() ), 'error' );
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
			throw new RouteException( esc_html( (string) $error->get_error_code() ), esc_html( $error->get_error_message() ), 409 );
		}
	}

	/**
	 * Why a line cannot be checked out: its plan could not be read in this request or is no longer
	 * available, or its product is subscription-only and it has no plan. Null when it can.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 */
	private function get_cart_item_error( array $cart_item ): ?WP_Error {
		$cart_item_key = (string) ( $cart_item['key'] ?? '' );
		if ( isset( $this->unpriced_cart_items[ $cart_item_key ] ) ) {
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_read_failed', self::get_checkout_failed_message() );
		}
		try {
			$plan = $this->resolve_cart_item_plan( $cart_item );
		} catch ( RuntimeException $e ) {
			PlanReadFailureLog::log( $cart_item_key, sprintf( 'CartPlanHooks: failed to read the plan of cart item %s for the cart check', $cart_item_key ), $e );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_read_failed', self::get_checkout_failed_message() );
		}
		if ( $plan instanceof PlanView ) {
			return null;
		}
		$product = $cart_item['data'];
		if ( (int) ( $cart_item[ self::SELLING_PLAN_ID_KEY ] ?? 0 ) > 0 ) {
			/* translators: %s: product name */
			$message = __( 'The subscription plan you selected for "%s" is no longer available. Please update your cart to continue.', 'woocommerce-subscriptions-lite' );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_unavailable', sprintf( $message, $product->get_name() ) );
		}
		// A container decides how its children are sold, so they need no plan.
		if ( $this->resolver->needs_plan( $product->get_id() ) && ! ContainerProducts::is_child_cart_item( $cart_item ) ) {
			/* translators: %s: product name */
			$message = __( '"%s" can only be purchased on a subscription plan. Please update your cart to continue.', 'woocommerce-subscriptions-lite' );
			return new WP_Error( 'woocommerce_subscriptions_lite_plan_required', sprintf( $message, $product->get_name() ) );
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
	 * The product name for a customer message.
	 *
	 * @param int $product_id Product (or variation) id.
	 */
	private static function get_product_name( int $product_id ): string {
		$product = wc_get_product( $product_id );

		return $product instanceof WC_Product ? $product->get_name() : '';
	}

	/**
	 * Append " {cadence}" to a formatted price string for a plan line. A plan that cannot be
	 * read appends nothing.
	 *
	 * @param string               $html      Formatted price/subtotal HTML.
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @return string
	 */
	private function append_cadence( string $html, array $cart_item ): string {
		try {
			$plan = $this->resolve_cart_item_plan( $cart_item );
		} catch ( RuntimeException $e ) {
			self::log_display_read_failure( $cart_item, $e );
			return $html;
		}
		if ( ! $plan instanceof PlanView ) {
			return $html;
		}
		// Wrap the suffix so it is styleable and does not inherit stray styling
		// from a preceding closed price element.
		return $html . ' <span class="wc-subscriptions-lite-cadence">' . esc_html( PlanOptionFormatter::cadence_suffix( $plan ) ) . '</span>';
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
	private static function get_checkout_failed_message(): string {
		return __( 'Your subscription could not be processed right now. Please try again.', 'woocommerce-subscriptions-lite' );
	}

	/**
	 * Log a plan read that failed while displaying a cart line, once per cart item per request.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @param RuntimeException     $error     The read failure.
	 */
	private static function log_display_read_failure( array $cart_item, RuntimeException $error ): void {
		$cart_item_key = isset( $cart_item['key'] ) && is_string( $cart_item['key'] ) ? $cart_item['key'] : '';
		PlanReadFailureLog::log( $cart_item_key, sprintf( 'CartPlanHooks: failed to read the plan of cart item %s for its display', $cart_item_key ), $error );
	}

	/**
	 * Resolve the plan for a cart item ({@see ProductPlanResolver::get_plan()}),
	 * or null for a one-time cart item.
	 *
	 * @param array<string, mixed> $cart_item Cart item row.
	 * @throws RuntimeException When the plan cannot be read.
	 */
	private function resolve_cart_item_plan( array $cart_item ): ?PlanView {
		$plan_id = isset( $cart_item[ self::SELLING_PLAN_ID_KEY ] ) ? (int) $cart_item[ self::SELLING_PLAN_ID_KEY ] : 0;

		return $plan_id > 0 ? $this->resolver->get_plan( $plan_id ) : null;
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
