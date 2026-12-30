<?php
/**
 * PlanWriteValidation - validates Lite's billing and pricing terms when the
 * engine asks a plan's owner to validate a write.
 *
 * Hooks the engine's plan validation action, which fires before every plan
 * create and update (PHP facade or REST) with an error collector and a view of
 * the would-be plan. Only Lite-owned plans are checked: the billing payload must be
 * valid ({@see BillingTerms::validate()}), and the pricing terms (`discount`) must
 * have the canonical shape ({@see PricingTerms::validate()}): in both, keys the shape
 * does not define are refused. Billing is checked on
 * every create and update. Each problem is
 * added to the collector with an engine error code, a translated field-free message
 * and `field` (dot path, such as `billing_policy.max_cycles`) / `params` data, so the
 * engine's plans route reports it under that field and its request arg. The engine
 * fires the action even for a plan it refuses, so its own errors (an empty name) and
 * Lite's arrive in one response. The plan is stored exactly as sent.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Pricing
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Write-path validation for Lite-owned plans.
 */
final class PlanWriteValidation {

	/**
	 * Register the engine plan validation action.
	 */
	public static function register(): void {
		add_action( 'woocommerce_subscriptions_engine_validate_plan', [ new self(), 'validate_plan' ], 10, 3 );
	}

	/**
	 * Add a coded error for each invalid billing or pricing term of a Lite plan.
	 *
	 * @param WP_Error $errors         Error collector.
	 * @param PlanView $plan           View of the plan about to be written.
	 * @param string   $extension_slug Owning extension slug.
	 */
	public function validate_plan( WP_Error $errors, PlanView $plan, string $extension_slug ): void {
		if ( Package::EXTENSION_SLUG !== $extension_slug ) {
			return;
		}

		$errors->merge_from( BillingTerms::validate( $plan->get_billing_policy() ) );

		$pricing_policy = $plan->get_pricing_policy();
		if ( null === $pricing_policy ) {
			return;
		}

		$errors->merge_from( PricingTerms::validate( $pricing_policy ) );
	}
}
