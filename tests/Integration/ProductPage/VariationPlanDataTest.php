<?php
/**
 * Integration tests for the variation-payload plan data filter.
 *
 * The payload paths run END TO END: real variable products and variations,
 * plans resolved through Lite's plan resolver from real applicability meta,
 * and the bootstrap-registered filter dispatched through the real hook table.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\VariationPlanData;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WC_Product_Variable;
use WC_Product_Variation;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\VariationPlanData
 */
final class VariationPlanDataTest extends LiteIntegrationTestCase {

	/**
	 * Persist a Lite-owned monthly plan with a 10% discount, or without a
	 * pricing policy when $discount is false.
	 *
	 * @param bool $discount Whether the plan carries the 10% discount.
	 */
	private function discounted_plan( bool $discount = true ): PlanView {
		return $this->make_plan(
			'month',
			1,
			null,
			[
				'name'           => 'Monthly',
				'pricing_policy' => $discount ? [
					'discount' => [
						'type'  => 'percentage',
						'value' => 10.0,
					],
				] : null,
			]
		);
	}

	/**
	 * Create a saved variable product marked as selling on all plans.
	 */
	private function subscribable_parent(): WC_Product_Variable {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Coffee Box' );
		$parent->save();

		( new ApplicabilityStore() )->set(
			$parent->get_id(),
			new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], true )
		);

		return $parent;
	}

	/**
	 * Create a saved variation of a parent at the given price.
	 *
	 * @param WC_Product_Variable $parent Parent variable product.
	 * @param string              $price  Variation price.
	 */
	private function variation_of( WC_Product_Variable $parent, string $price ): WC_Product_Variation {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( $price );
		$variation->save();

		return $variation;
	}

	/**
	 * Dispatch a variation payload through the real hook table (the
	 * bootstrap-registered filter instance with its default facade wiring).
	 *
	 * @param array<string, mixed> $data      Payload going in.
	 * @param WC_Product_Variable  $parent    Parent variable product.
	 * @param WC_Product_Variation $variation Variation being serialized.
	 * @return array<string, mixed> Filtered payload.
	 */
	private function dispatch_payload( array $data, WC_Product_Variable $parent, WC_Product_Variation $variation ): array {
		return (array) apply_filters( 'woocommerce_available_variation', $data, $parent, $variation );
	}

	public function test_payload_is_untouched_when_no_plans_resolve(): void {
		$this->discounted_plan();

		// A real plan exists storewide, but the parent keeps the default
		// applicability (disable), so nothing resolves for it.
		$parent = new WC_Product_Variable();
		$parent->set_name( 'One-time Box' );
		$parent->save();
		$variation = $this->variation_of( $parent, '30.00' );

		$data   = [ 'variation_id' => $variation->get_id() ];
		$result = $this->dispatch_payload( $data, $parent, $variation );

		$this->assertSame( $data, $result );
		$this->assertArrayNotHasKey( 'subscriptions_lite', $result );
	}

	public function test_option_html_is_keyed_by_plan_id_and_priced_per_variation(): void {
		$plan      = $this->discounted_plan();
		$parent    = $this->subscribable_parent();
		$expensive = $this->dispatch_payload( [], $parent, $this->variation_of( $parent, '30.00' ) );
		$cheap     = $this->dispatch_payload( [], $parent, $this->variation_of( $parent, '20.00' ) );

		$plan_id = (int) $plan->get_id();
		$this->assertSame( [ $plan_id ], array_keys( $expensive['subscriptions_lite']['option_html'] ) );
		$this->assertSame(
			'$27.00 / month (10% off)',
			self::as_text( $expensive['subscriptions_lite']['option_html'][ $plan_id ] )
		);
		$this->assertSame(
			'$18.00 / month (10% off)',
			self::as_text( $cheap['subscriptions_lite']['option_html'][ $plan_id ] )
		);
	}

	public function test_a_variation_on_sale_is_priced_on_its_sale_price(): void {
		$plan      = $this->discounted_plan();
		$parent    = $this->subscribable_parent();
		$variation = $this->variation_of( $parent, '20.00' );
		$variation->set_sale_price( '12.00' );
		$variation->save();

		$payload = $this->dispatch_payload( [], $parent, $variation );

		$this->assertSame(
			'$10.80 / month (10% off)',
			self::as_text( $payload['subscriptions_lite']['option_html'][ (int) $plan->get_id() ] )
		);
	}

	public function test_option_html_carries_the_taxed_price_when_prices_display_with_tax(): void {
		$this->enable_taxes( 'incl' );
		$plan    = $this->discounted_plan();
		$parent  = $this->subscribable_parent();
		$payload = $this->dispatch_payload( [], $parent, $this->variation_of( $parent, '20.00' ) );

		$this->assertSame(
			'$19.80 / month (10% off)',
			self::as_text( $payload['subscriptions_lite']['option_html'][ (int) $plan->get_id() ] )
		);
	}

	public function test_a_parent_s_variations_share_one_plans_read(): void {
		$this->discounted_plan();
		$parent = $this->subscribable_parent();
		$reads  = 0;
		$this->count_plan_reads( $reads );

		$this->dispatch_payload( [], $parent, $this->variation_of( $parent, '30.00' ) );
		$this->dispatch_payload( [], $parent, $this->variation_of( $parent, '20.00' ) );

		$this->assertSame( 1, $reads );
	}

	/**
	 * The view module injects option_html via innerHTML, so the payload
	 * strings pass through wp_kses_post - markup a filtered wc_price() smuggles
	 * in is reduced to its safe subset.
	 */
	public function test_option_html_passes_through_kses(): void {
		$this->discounted_plan( false );
		$parent    = $this->subscribable_parent();
		$variation = $this->variation_of( $parent, '30.00' );

		add_filter(
			'wc_price',
			static function (): string {
				return '<script>alert(1)</script><span class="amount">$30.00</span>';
			}
		);

		$result = $this->dispatch_payload( [], $parent, $variation );

		$option_html = implode( '', $result['subscriptions_lite']['option_html'] );
		$this->assertStringNotContainsString( '<script', $option_html, 'Script tags never reach the innerHTML sink.' );
		$this->assertStringContainsString( '<span class="amount">$30.00</span>', $option_html, 'The allowed price markup survives.' );
	}

	/**
	 * A failed read leaves the payload untouched and is not cached: the parent's
	 * next variation reads the plans again.
	 */
	public function test_payload_is_untouched_when_the_plans_cannot_be_read_and_the_failure_is_not_cached(): void {
		$plan   = $this->discounted_plan();
		$parent = $this->subscribable_parent();
		$data   = new VariationPlanData();
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );
		$failed = $data->filter_available_variation( [ 'variation_id' => 1 ], $parent, $this->variation_of( $parent, '30.00' ) );

		$this->assertSame( [ 'variation_id' => 1 ], $failed );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );

		$next = $data->filter_available_variation( [], $parent, $this->variation_of( $parent, '20.00' ) );
		$this->assertSame( [ (int) $plan->get_id() ], array_keys( $next['subscriptions_lite']['option_html'] ) );
	}

	public function test_a_parent_whose_plans_cannot_be_read_logs_once(): void {
		$this->discounted_plan();
		$parent = $this->subscribable_parent();
		$this->capture_log();

		$this->fail_every_query( self::plan_read() );
		$this->dispatch_payload( [], $parent, $this->variation_of( $parent, '30.00' ) );
		$this->dispatch_payload( [], $parent, $this->variation_of( $parent, '20.00' ) );

		$this->assertCount( 1, $this->logged_sources_of( sprintf( 'VariationPlanData: failed to read the plans for product %d:', $parent->get_id() ) ) );
	}
}
