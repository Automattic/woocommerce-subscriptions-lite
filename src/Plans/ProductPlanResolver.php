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
 * ({@see PlanOrder}).
 */
final class ProductPlanResolver {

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
	 * 'inherit_select' resolves to no plans.
	 *
	 * @param int $product_id Product (or variation) id.
	 * @return array<int, PlanView> Plans in display order.
	 */
	public function get_plans_for_product( int $product_id ): array {
		$plans = array_filter(
			$this->get_applicable_plans( $product_id ),
			static function ( PlanView $plan ): bool {
				return null !== BillingTerms::from_plan( $plan );
			}
		);

		return ( new PlanOrder() )->sort( array_values( $plans ) );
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
	 * The plan a cart line carries: the Lite plan the line names, while it exists,
	 * with billable terms ({@see BillingTerms::from_plan()}). Null for a non-positive
	 * id, an unknown (deleted) or foreign plan, or unusable billing. The one rule cart pricing, the Store API and
	 * checkout share; an order line keeps the plan's terms ({@see PlanSnapshot}).
	 *
	 * @param int $plan_id Plan id on the cart line.
	 */
	public function get_line_plan( int $plan_id ): ?PlanView {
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
