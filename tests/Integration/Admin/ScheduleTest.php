<?php
/**
 * Integration tests for the Schedule meta box.
 *
 * Contracts are seeded through the real checkout path, so the box reads the
 * cadence, length and trial off the contract's saved terms as production does, and
 * the schedule dates come from the real contract.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes\Schedule;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes\Schedule
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Admin\Formatting::billing_cadence
 */
final class ScheduleTest extends LiteIntegrationTestCase {

	public function test_output_renders_cadence_length_and_dates(): void {
		$customer = $this->create_customer();
		$id       = $this->create_contract(
			$customer,
			[
				'period'     => 'month',
				'interval'   => 3,
				'max_cycles' => 12,
			]
		);

		$html = $this->render( $id );

		$this->assertStringContainsString( 'Every 3 months', $html );
		$this->assertStringContainsString( '12 cycles', $html );
		$this->assertStringContainsString( 'Start date', $html );
		$this->assertStringContainsString( 'Next payment', $html );
	}

	public function test_output_renders_singular_cadence(): void {
		$customer = $this->create_customer();
		$id       = $this->create_contract(
			$customer,
			[
				'period'   => 'month',
				'interval' => 1,
			]
		);

		$this->assertStringContainsString( 'Every 1 month', $this->render( $id ) );
	}

	public function test_open_ended_plan_shows_no_cycles_row(): void {
		$customer = $this->create_customer();
		// No max_cycles -> open-ended, so no "cycles" length row is rendered.
		$id   = $this->create_contract( $customer, [ 'period' => 'week' ] );
		$html = $this->render( $id );

		$this->assertStringContainsString( 'Every 1 week', $html );
		$this->assertStringNotContainsString( 'cycles', $html );
	}

	/**
	 * @testWith ["edited"]
	 *           ["archived"]
	 *           ["deleted"]
	 *
	 * @param string $change What happened to the plan.
	 */
	public function test_the_saved_billing_rows_are_kept_after_the_plan_changes( string $change ): void {
		$id = $this->create_contract(
			$this->create_customer(),
			[
				'period'     => 'week',
				'interval'   => 2,
				'max_cycles' => 6,
			]
		);
		$this->change_plan( (int) $this->get_contract( $id )->get_selling_plan_id(), $change );
		$this->fail_every_query( self::plan_read() );

		$html = $this->render( $id );

		$this->assertStringContainsString( 'Every 2 weeks', $html );
		$this->assertStringContainsString( '6 cycles', $html );
	}

	public function test_a_contract_without_saved_terms_shows_only_the_dates(): void {
		$id = $this->create_contract( $this->create_customer() );
		$this->remove_terms( $id );

		$html = $this->render( $id );

		$this->assertStringNotContainsString( 'Billing', $html );
		$this->assertStringContainsString( 'Start date', $html );
		$this->assertStringContainsString( 'End date', $html );
	}

	/**
	 * A contract with the terms of a plan that has this pricing entry.
	 *
	 * @param array<string, mixed> $policy    Pricing entry.
	 * @param array<string, mixed> $overrides Other plan fields.
	 * @return array{0: int, 1: int} Contract id, plan id.
	 */
	private function create_discounted_contract( array $policy, array $overrides = [] ): array {
		$id   = $this->create_contract( $this->create_customer() );
		$plan = $this->make_unvalidated_plan( 'month', 1, null, $overrides + [ 'pricing_policy' => [ 'policies' => [ $policy ] ] ] );
		$this->store_terms( $id, $plan );

		return [ $id, $plan->get_id() ];
	}

	public function test_the_saved_discount_follows_the_billing_rows_and_stays_after_the_plan_is_edited(): void {
		[ $id, $plan_id ] = $this->create_discounted_contract(
			[
				'type'            => 'percentage',
				'value'           => 10,
				'duration_cycles' => 3,
			]
		);
		$this->change_plan( $plan_id, 'edited' );

		$text = wp_strip_all_tags( $this->render( $id ) );

		$this->assertStringContainsString( 'Discount', $text );
		$this->assertStringContainsString( '10% off (3 cycles)', $text );
		$this->assertLessThan( strpos( $text, 'Discount' ), strpos( $text, 'Every 1 month' ) );
		$this->assertLessThan( strpos( $text, 'Start date' ), strpos( $text, 'Discount' ) );
	}

	public function test_a_fixed_price_is_labelled_as_a_price_not_a_discount(): void {
		[ $id ] = $this->create_discounted_contract(
			[
				'type'            => 'price',
				'value'           => 90,
				'duration_cycles' => 1,
			]
		);

		$text = html_entity_decode( wp_strip_all_tags( $this->render( $id ) ), ENT_QUOTES );

		$this->assertStringContainsString( 'Fixed price', $text );
		$this->assertStringContainsString( '$90.00 (first cycle)', $text );
		$this->assertStringNotContainsString( 'off', $text );
		$this->assertStringNotContainsString( 'Discount', $text );
	}

	public function test_an_amount_discount_is_in_the_contract_currency(): void {
		[ $id ] = $this->create_discounted_contract(
			[
				'type'  => 'fixed_amount',
				'value' => 5,
			]
		);
		Contracts::update(
			$id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'currency'       => 'EUR',
			]
		);

		$text = html_entity_decode( wp_strip_all_tags( $this->render( $id ) ), ENT_QUOTES );

		$this->assertSame( 'USD', get_woocommerce_currency() );
		$this->assertStringContainsString( "\u{20AC}5.00 off", $text );
	}

	public function test_the_discount_does_not_need_valid_billing_terms(): void {
		[ $id ] = $this->create_discounted_contract(
			[
				'type'  => 'percentage',
				'value' => 10,
			],
			[ 'billing_policy' => null ]
		);

		$html = $this->render( $id );

		$this->assertStringNotContainsString( 'Billing', $html );
		$this->assertStringContainsString( '10% off', $html );
	}

	public function test_no_discount_shows_no_discount_row(): void {
		$this->assertStringNotContainsString( 'Discount', $this->render( $this->create_contract( $this->create_customer() ) ) );
	}

	/**
	 * Capture the meta box output for a seeded contract.
	 *
	 * @param int $id Contract id.
	 */
	private function render( int $id ): string {
		$contract = Contracts::get( $id );
		$this->assertNotNull( $contract );

		ob_start();
		Schedule::output( $contract );
		return (string) ob_get_clean();
	}
}
