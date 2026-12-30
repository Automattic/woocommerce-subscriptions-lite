<?php
/**
 * ApplicabilityStore - Lite-owned product meta I/O for selling-plan
 * applicability.
 *
 * The three meta keys are Lite's data model for "does this product sell on
 * plans": mode and allow-one-time as single-value meta, attached plan ids as
 * one multi-value row per id (only written for 'inherit_select'). The engine
 * stores only the plans catalog; which products a plan applies to is Lite's.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Plans
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Plans;

use InvalidArgumentException;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Product applicability meta store.
 *
 * Applicability lives on parent products only: the write path rejects
 * variations and product types that cannot carry plans, and reads operate on
 * the id they are given - variation-to-parent resolution lives in
 * {@see ProductPlanResolver}.
 */
final class ApplicabilityStore {

	public const META_APPLY_MODE = '_wcsl_plans_apply_mode';

	public const META_PLAN_IDS = '_wcsl_plans_plan_ids';

	public const META_ALLOW_ONE_TIME = '_wcsl_plans_allow_one_time';

	/**
	 * Product types that may carry applicability - the canonical list; the
	 * PDP picker's render gate and the admin panel's save gate reference it
	 * so the surfaces cannot drift.
	 *
	 * @var array<int, string>
	 */
	public const SUPPORTED_PRODUCT_TYPES = [ 'simple', 'variable' ];

	/**
	 * Read a product's applicability. Absent meta yields the defaults
	 * (disable, one-time allowed).
	 *
	 * @param int $product_id Parent product id.
	 */
	public function get( int $product_id ): ProductApplicability {
		$plan_ids = get_post_meta( $product_id, self::META_PLAN_IDS, false );

		return ProductApplicability::from_storage(
			[
				'mode'           => get_post_meta( $product_id, self::META_APPLY_MODE, true ),
				'plan_ids'       => is_array( $plan_ids ) ? $plan_ids : [],
				'allow_one_time' => get_post_meta( $product_id, self::META_ALLOW_ONE_TIME, true ),
			]
		);
	}

	/**
	 * Whether a published product sells on Lite plans: one bounded query (`LIMIT 1`, ids
	 * only, no ordering or cache priming). Reads the mode, since 'inherit_all' stores no
	 * plan ids; it does not check that a plan exists, so it can answer yes early.
	 */
	public function has_product_on_plans(): bool {
		$product_ids = get_posts(
			[
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'numberposts'            => 1,
				'fields'                 => 'ids',
				'orderby'                => 'none',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed on meta_key; a miss scans every apply-mode row (the product editor writes one per saved product). Runs only when no enabled gateway can renew.
				'meta_query'             => [
					[
						'key'     => self::META_APPLY_MODE,
						'value'   => [ ProductApplicability::MODE_INHERIT_ALL, ProductApplicability::MODE_INHERIT_SELECT ],
						'compare' => 'IN',
					],
				],
			]
		);

		return [] !== $product_ids;
	}

	/**
	 * Published supported parent products sold only on plans (one-time purchase off)
	 * that name this plan in 'inherit_select' mode, plus, with `$include_all_plans`,
	 * those in 'inherit_all' mode. One ids-only query, without cache priming. Whether
	 * the plan exists, and which other plans a product keeps, is the caller's.
	 *
	 * @param int  $plan_id           Plan id.
	 * @param bool $include_all_plans Whether products on all plans are included.
	 * @return array<int, int> Parent product ids.
	 */
	public function get_subscription_only_product_ids_on_plan( int $plan_id, bool $include_all_plans ): array {
		$on_plan = [
			'relation' => 'OR',
			[
				'relation' => 'AND',
				[
					'key'   => self::META_APPLY_MODE,
					'value' => ProductApplicability::MODE_INHERIT_SELECT,
				],
				[
					'key'   => self::META_PLAN_IDS,
					'value' => (string) $plan_id,
				],
			],
		];
		if ( $include_all_plans ) {
			$on_plan[] = [
				'key'   => self::META_APPLY_MODE,
				'value' => ProductApplicability::MODE_INHERIT_ALL,
			];
		}

		$product_ids = get_posts(
			[
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'numberposts'            => -1,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Limits the result to the product types that carry plans.
				'tax_query'              => [
					[
						'taxonomy' => 'product_type',
						'field'    => 'slug',
						'terms'    => self::SUPPORTED_PRODUCT_TYPES,
					],
				],
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs only when a merchant opens a plan delete confirmation.
				'meta_query'             => [
					'relation' => 'AND',
					[
						'key'   => self::META_ALLOW_ONE_TIME,
						'value' => 'no',
					],
					$on_plan,
				],
			]
		);

		return array_map( 'intval', $product_ids );
	}

	/**
	 * Write a product's applicability.
	 *
	 * Validates before writing, all-or-nothing: the product must exist and be
	 * a simple or variable parent (variations and other product types are
	 * rejected), and under 'inherit_select' every plan id must be a
	 * Lite-owned plan in the engine catalog. Nothing is written when
	 * validation fails.
	 *
	 * Mode and the allow-one-time flag are single-value writes; the plan rows
	 * are reconciled to exactly the value object's plan ids - stale rows are
	 * deleted, missing ones added, one row per id. 'disable' and 'inherit_all'
	 * therefore end with zero attachment rows (all-mode is virtual).
	 *
	 * @param int                  $product_id    Parent product id.
	 * @param ProductApplicability $applicability Applicability to persist.
	 * @throws InvalidArgumentException If the product is missing or not a simple/variable parent, or a plan id is not a Lite-owned plan.
	 */
	public function set( int $product_id, ProductApplicability $applicability ): void {
		$this->validate( $product_id, $applicability );

		$data = $applicability->to_storage();

		update_post_meta( $product_id, self::META_APPLY_MODE, $data['mode'] );
		update_post_meta( $product_id, self::META_ALLOW_ONE_TIME, $data['allow_one_time'] );

		$wanted = $data['plan_ids'];

		$existing_rows = get_post_meta( $product_id, self::META_PLAN_IDS, false );
		$existing      = [];
		foreach ( is_array( $existing_rows ) ? $existing_rows : [] as $row ) {
			if ( is_scalar( $row ) ) {
				$existing[] = (int) $row;
			}
		}

		$row_counts = array_count_values( $existing );
		foreach ( $row_counts as $plan_id => $row_count ) {
			if ( ! in_array( $plan_id, $wanted, true ) ) {
				delete_post_meta( $product_id, self::META_PLAN_IDS, $plan_id );
			} elseif ( $row_count > 1 ) {
				// Collapse externally duplicated rows back to one row per id.
				delete_post_meta( $product_id, self::META_PLAN_IDS, $plan_id );
				add_post_meta( $product_id, self::META_PLAN_IDS, $plan_id );
			}
		}

		foreach ( $wanted as $plan_id ) {
			if ( ! isset( $row_counts[ $plan_id ] ) ) {
				add_post_meta( $product_id, self::META_PLAN_IDS, $plan_id );
			}
		}
	}

	/**
	 * Validate a write. Plan-id existence and ownership go through the
	 * engine's plan read ({@see Plans::list()} filtered to
	 * Lite's slug): an id that is unknown (deleted) or owned by another extension is
	 * absent from the result and rejects the whole write.
	 *
	 * @param int                  $product_id    Parent product id.
	 * @param ProductApplicability $applicability Applicability being persisted.
	 * @throws InvalidArgumentException If the product or a plan id fails validation.
	 */
	private function validate( int $product_id, ProductApplicability $applicability ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			throw new InvalidArgumentException(
				esc_html( sprintf( 'ApplicabilityStore: product %d does not exist.', $product_id ) )
			);
		}

		if ( ! in_array( $product->get_type(), self::SUPPORTED_PRODUCT_TYPES, true ) ) {
			throw new InvalidArgumentException(
				esc_html( sprintf( 'ApplicabilityStore: product %d must be a simple or variable parent product, got "%s".', $product_id, $product->get_type() ) )
			);
		}

		if ( ProductApplicability::MODE_INHERIT_SELECT !== $applicability->get_mode() ) {
			return;
		}

		$plan_ids = $applicability->get_plan_ids();
		if ( [] === $plan_ids ) {
			return;
		}

		$owned_plans = Plans::list(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'ids'            => $plan_ids,
				'limit'          => count( $plan_ids ),
			]
		);
		$found       = [];
		foreach ( $owned_plans as $plan ) {
			$found[ $plan->get_id() ] = true;
		}

		foreach ( $plan_ids as $plan_id ) {
			if ( ! isset( $found[ $plan_id ] ) ) {
				throw new InvalidArgumentException(
					esc_html( sprintf( 'ApplicabilityStore: plan %d does not exist for extension "%s".', $plan_id, Package::EXTENSION_SLUG ) )
				);
			}
		}
	}
}
