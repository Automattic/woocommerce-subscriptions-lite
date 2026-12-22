<?php
/**
 * ProductPlanResolver - resolves which selling plans apply to a product.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Plans
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Plans;

use RuntimeException;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;

defined( 'ABSPATH' ) || exit;

/**
 * Product plan resolver.
 *
 * Applicability lives on parent products: a variation id resolves to its
 * parent before the meta is read. The mode drives the engine catalog read -
 * 'disable' yields no plans, 'inherit_all' every Lite plan, 'inherit_select'
 * the attached plans that exist. Plans without usable
 * billing terms are skipped, and the rest come back in the Lite plan order
 * ({@see PlanOrder}). A plan list read is kept for the request, so every caller
 * shares it.
 */
final class ProductPlanResolver {

	/**
	 * Per-request cache of plan lists keyed by {@see self::get_cache_key()}, so the products
	 * of a site that pick the same plans share one read. A failed read is not cached.
	 *
	 * @var array<string, array<int, PlanView>>
	 */
	private static $plans_cache = [];

	/**
	 * Applicability meta store.
	 *
	 * @var ApplicabilityStore
	 */
	private $store;

	/**
	 * Construct the resolver.
	 *
	 * @param ApplicabilityStore|null $store Applicability meta store.
	 */
	public function __construct( ?ApplicabilityStore $store = null ) {
		$this->store = $store ?? new ApplicabilityStore();
	}

	/**
	 * Resolve the plans applying to a product.
	 *
	 * An unknown product resolves to no plans. Otherwise the parent product's
	 * applicability mode drives the lookup; an empty selection under
	 * 'inherit_select' resolves to no plans. Read once per request for all products
	 * of the site that pick the same plans (the same mode and selection).
	 *
	 * @param int $product_id Product (or variation) id.
	 * @return array<int, PlanView> Plans in display order.
	 * @throws RuntimeException When the plans cannot be read; the failure is not cached.
	 */
	public function get_plans_for_product( int $product_id ): array {
		$key = $this->get_cache_key( $product_id );
		if ( array_key_exists( $key, self::$plans_cache ) ) {
			return self::$plans_cache[ $key ];
		}

		$plans = array_filter(
			$this->get_applicable_plans( $product_id ),
			static function ( PlanView $plan ): bool {
				return null !== BillingTerms::from_plan( $plan );
			}
		);

		self::$plans_cache[ $key ] = ( new PlanOrder() )->sort( array_values( $plans ) );

		return self::$plans_cache[ $key ];
	}

	/**
	 * Forget the cached plan lists, so each test starts a fresh request.
	 *
	 * @internal For tests only.
	 */
	public static function reset(): void {
		self::$plans_cache = [];
	}

	/**
	 * A key for the plan list of a product, from the site and the fields that pick its plans:
	 * the mode, and the sorted plan ids of a selection. Products with the same key get the
	 * same {@see self::get_plans_for_product()} list in a request; the site keeps a multisite
	 * request that switches blogs from reusing another site's plans.
	 *
	 * @param int $product_id Product (or variation) id.
	 */
	private function get_cache_key( int $product_id ): string {
		$applicability = $this->get_applicability( $product_id );
		$plans_key     = ProductApplicability::MODE_DISABLE;
		if ( null !== $applicability ) {
			$plans_key = $applicability->get_mode();
			if ( ProductApplicability::MODE_INHERIT_SELECT === $plans_key ) {
				$plan_ids = $applicability->get_plan_ids();
				sort( $plan_ids );
				$plans_key .= ':' . implode( ',', $plan_ids );
			}
		}

		return get_current_blog_id() . ':' . $plans_key;
	}

	/**
	 * The applicability of a product, read from its parent for a variation; null
	 * for an unknown product or a product type that cannot carry plans, whose meta
	 * can remain from an earlier type.
	 *
	 * @param int $product_id Product (or variation) id.
	 */
	private function get_applicability( int $product_id ): ?ProductApplicability {
		$product = wc_get_product( $product_id );
		if ( $product instanceof WC_Product && $product->get_parent_id() > 0 ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		if ( ! $product instanceof WC_Product || ! in_array( $product->get_type(), ApplicabilityStore::SUPPORTED_PRODUCT_TYPES, true ) ) {
			return null;
		}

		return $this->store->get( $product->get_id() );
	}

	/**
	 * Plans selected by the product's applicability, oldest id first.
	 *
	 * @param int $product_id Product (or variation) id.
	 * @return array<int, PlanView>
	 */
	private function get_applicable_plans( int $product_id ): array {
		$applicability = $this->get_applicability( $product_id );
		if ( null === $applicability ) {
			return [];
		}

		if ( ProductApplicability::MODE_INHERIT_ALL === $applicability->get_mode() ) {
			return Plans::list( [ 'extension_slug' => Package::EXTENSION_SLUG ] );
		}

		if ( ProductApplicability::MODE_INHERIT_SELECT === $applicability->get_mode() ) {
			$plan_ids = $applicability->get_plan_ids();

			return [] === $plan_ids ? [] : Plans::list(
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'ids'            => $plan_ids,
					'limit'          => count( $plan_ids ),
				]
			);
		}

		return [];
	}

	/**
	 * Whether a product is sold only on a plan: it sells on plans and does not allow
	 * one-time purchase. True also when none of its plans is available, so the product
	 * cannot be bought until the merchant offers a plan or allows one-time purchase.
	 *
	 * @param int $product_id Product (or variation) id.
	 */
	public function needs_plan( int $product_id ): bool {
		$applicability = $this->get_applicability( $product_id );

		return null !== $applicability
			&& ProductApplicability::MODE_DISABLE !== $applicability->get_mode()
			&& ! $applicability->allows_one_time();
	}

	/**
	 * The default plan: the plan a plan-less add of the product gets. Only a simple product
	 * sold only on plans has one, and only when it lists exactly one plan; with several, none,
	 * so Lite never picks a plan the shopper did not see. The one rule the list button and
	 * the cart share.
	 *
	 * @param int $product_id Product id.
	 * @throws RuntimeException When the plans cannot be read.
	 */
	public function get_default_plan( int $product_id ): ?PlanView {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'simple' ) || ! $this->needs_plan( $product_id ) ) {
			return null;
		}

		$plans = $this->get_plans_for_product( $product_id );

		return 1 === count( $plans ) ? $plans[0] : null;
	}

	/**
	 * Parent products that deleting this plan takes off sale: those sold only on plans
	 * whose plans ({@see get_plans_for_product()}) are this plan alone. Products on all
	 * plans count only when this is the only Lite plan. Empty for an unknown or foreign
	 * plan id, which no product resolves to.
	 *
	 * @param int $plan_id Plan id.
	 * @return array<int, int> Parent product ids.
	 * @throws RuntimeException When the plans cannot be read.
	 */
	public function get_off_sale_product_ids( int $plan_id ): array {
		$lite_plans = Plans::list(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'limit'          => 2,
			]
		);
		$lite_ids   = array_map(
			static function ( PlanView $plan ): int {
				return $plan->get_id();
			},
			$lite_plans
		);
		$candidates = $this->store->get_subscription_only_product_ids_on_plan( $plan_id, [ $plan_id ] === $lite_ids );

		return array_values(
			array_filter(
				$candidates,
				function ( int $product_id ) use ( $plan_id ): bool {
					$plans = $this->get_plans_for_product( $product_id );

					return 1 === count( $plans ) && $plan_id === $plans[0]->get_id();
				}
			)
		);
	}

	/**
	 * A Lite plan by id, while it exists, with billable terms ({@see BillingTerms::from_plan()}).
	 * Null for a non-positive id, an unknown (deleted) or foreign plan, or unusable billing.
	 * The one rule cart pricing, the Store API and checkout share; an order line item keeps
	 * the plan's terms ({@see PlanSnapshot}).
	 *
	 * @param int $plan_id Plan id.
	 */
	public function get_plan( int $plan_id ): ?PlanView {
		$plan = Plans::get( $plan_id );
		if ( null === $plan || Package::EXTENSION_SLUG !== $plan->get_extension_slug() ) {
			return null;
		}

		return null !== BillingTerms::from_plan( $plan ) ? $plan : null;
	}

	/**
	 * Whether a plan applies to a product - it is among the plans the PDP picker
	 * renders for it. The add-to-cart applicability gate.
	 *
	 * @param int $plan_id    Plan id to check.
	 * @param int $product_id Product (or variation) id.
	 */
	public function is_plan_applicable_to_product( int $plan_id, int $product_id ): bool {
		foreach ( $this->get_plans_for_product( $product_id ) as $plan ) {
			if ( $plan->get_id() === $plan_id ) {
				return true;
			}
		}
		return false;
	}
}
