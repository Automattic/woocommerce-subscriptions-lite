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

	/**
	 * The text a sighted shopper reads: as_text() without WooCommerce's screen reader text.
	 *
	 * @param string $html Price HTML.
	 */
	private static function shown_text( string $html ): string {
		return self::as_text( (string) preg_replace( '#<span class="screen-reader-text">.*?</span>#s', '', $html ) );
	}

	/**
	 * A payload going in with WooCommerce's variation price shown in the form.
	 *
	 * @return array<string, mixed>
	 */
	private static function shown_price_payload(): array {
		return [ 'price_html' => '<span class="price">shown</span>' ];
	}

	public function test_plans_are_keyed_by_plan_id_and_priced_per_variation(): void {
		$plan      = $this->discounted_plan();
		$parent    = $this->subscribable_parent();
		$expensive = $this->dispatch_payload( self::shown_price_payload(), $parent, $this->variation_of( $parent, '30.00' ) );
		$cheap     = $this->dispatch_payload( self::shown_price_payload(), $parent, $this->variation_of( $parent, '20.00' ) );

		$plan_id = (int) $plan->get_id();
		$this->assertSame( [ $plan_id ], array_keys( $expensive['subscriptions_lite']['plans'] ) );
		$this->assertSame( '$30.00 $27.00', self::shown_text( $expensive['subscriptions_lite']['plans'][ $plan_id ]['price_html'] ) );
		$this->assertStringStartsWith( '<span class="price">', $expensive['subscriptions_lite']['plans'][ $plan_id ]['price_html'] );
		$this->assertTrue( $expensive['subscriptions_lite']['plans'][ $plan_id ]['saves'] );
		$this->assertSame( '$20.00 $18.00', self::shown_text( $cheap['subscriptions_lite']['plans'][ $plan_id ]['price_html'] ) );
	}

	public function test_a_variation_on_sale_is_priced_on_its_sale_price(): void {
		$plan      = $this->discounted_plan();
		$parent    = $this->subscribable_parent();
		$variation = $this->variation_of( $parent, '20.00' );
		$variation->set_sale_price( '12.00' );
		$variation->save();

		$payload = $this->dispatch_payload( self::shown_price_payload(), $parent, $variation );

		$this->assertSame( '$12.00 $10.80', self::shown_text( $payload['subscriptions_lite']['plans'][ (int) $plan->get_id() ]['price_html'] ) );
	}

	public function test_plans_carry_the_taxed_price_when_prices_display_with_tax(): void {
		$this->enable_taxes( 'incl' );
		$plan    = $this->discounted_plan();
		$parent  = $this->subscribable_parent();
		$payload = $this->dispatch_payload( self::shown_price_payload(), $parent, $this->variation_of( $parent, '20.00' ) );

		$this->assertSame( '$22.00 $19.80', self::shown_text( $payload['subscriptions_lite']['plans'][ (int) $plan->get_id() ]['price_html'] ) );
	}

	/**
	 * WooCommerce shows no variation price in the form, or another plugin emptied it.
	 *
	 * @dataProvider provide_hidden_price_html
	 *
	 * @param string $price_html WooCommerce's variation price HTML.
	 */
	public function test_without_a_variation_price_shown_the_plans_carry_only_the_saving( string $price_html ): void {
		$plan   = $this->discounted_plan();
		$parent = $this->subscribable_parent();

		$payload = $this->dispatch_payload( [ 'price_html' => $price_html ], $parent, $this->variation_of( $parent, '30.00' ) );

		$this->assertSame(
			[
				'price_html' => '',
				'saves'      => true,
			],
			$payload['subscriptions_lite']['plans'][ (int) $plan->get_id() ]
		);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_hidden_price_html(): array {
		return [
			'no variation price in the form' => [ '' ],
			'emptied by a price HTML filter' => [ '<span class="price"></span>' ],
		];
	}

	public function test_a_variation_price_another_plugin_hid_stays_hidden(): void {
		$plan      = $this->discounted_plan();
		$parent    = $this->subscribable_parent();
		$variation = $this->variation_of( $parent, '30.00' );
		add_filter( 'woocommerce_show_variation_price', '__return_true' );
		add_filter( 'woocommerce_get_price_html', '__return_empty_string' );

		$payload = $parent->get_available_variation( $variation );

		$this->assertSame( '', $payload['subscriptions_lite']['plans'][ (int) $plan->get_id() ]['price_html'] );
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
	 * The view module injects the plan prices via innerHTML, so they pass through
	 * wp_kses_post - markup a price suffix filter smuggles in is reduced to its safe subset.
	 */
	public function test_plan_prices_pass_through_kses(): void {
		$this->discounted_plan( false );
		$parent    = $this->subscribable_parent();
		$variation = $this->variation_of( $parent, '30.00' );

		add_filter(
			'woocommerce_get_price_suffix',
			static function ( $suffix ) {
				return '<script>alert(1)</script>' . $suffix;
			}
		);

		$result = $this->dispatch_payload( self::shown_price_payload(), $parent, $variation );

		$price_html = implode( '', array_column( $result['subscriptions_lite']['plans'], 'price_html' ) );
		$this->assertStringNotContainsString( '<script', $price_html, 'Script tags never reach the innerHTML sink.' );
		$this->assertStringContainsString( 'woocommerce-Price-amount', $price_html, 'The allowed price markup survives.' );
		$this->assertSame( '$30.00', self::shown_text( str_replace( 'alert(1)', '', $price_html ) ) );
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
		$this->assertSame( [ (int) $plan->get_id() ], array_keys( $next['subscriptions_lite']['plans'] ) );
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
