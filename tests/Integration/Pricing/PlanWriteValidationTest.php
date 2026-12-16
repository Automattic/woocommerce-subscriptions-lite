<?php
/**
 * Integration tests for Lite's billing and pricing validation on plan writes,
 * dispatched through the engine plan facade, its plans REST route and the plan
 * validation action.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Pricing;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ValidationException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanWriteValidation;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Pricing\PlanWriteValidation
 * @group plans-rest
 */
final class PlanWriteValidationTest extends LiteIntegrationTestCase {

	private const BASE = '/wc/v3/subscriptions-engine/plans';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		rest_get_server();
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * @dataProvider provide_invalid_pricing
	 *
	 * @param array<string, mixed>                                       $pricing_policy Invalid pricing payload.
	 * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $expected       Every error as code, field and params.
	 */
	public function test_an_invalid_create_is_rejected_and_nothing_is_stored( array $pricing_policy, array $expected ): void {
		$response = $this->create_plan( $pricing_policy );

		$this->assert_invalid_param( $response, $expected );
		$this->assertSame( [], $this->list_plans() );
	}

	/**
	 * One row per wrong form (R2, R6), each under its own field path and code.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: list<array{0: string, 1: string, 2: array<string, mixed>}>}>
	 */
	public function provide_invalid_pricing(): array {
		$unknown = 'additional_properties_forbidden';
		$number  = [ 'type' => 'number' ];

		return [
			'old policies list'        => [
				[ 'policies' => [ self::discount( 'percentage', 10 ) ] ],
				[ [ $unknown, 'pricing_policy.policies', [] ] ],
			],
			'top-level starting cycle' => [
				[ 'starting_cycle' => 2 ],
				[ [ $unknown, 'pricing_policy.starting_cycle', [] ] ],
			],
			'bogo type'                => [
				[ 'discount' => self::discount( 'bogo', 0 ) ],
				[ [ 'not_in_enum', 'pricing_policy.discount.type', [ 'allowed' => [ 'percentage', 'fixed_amount', 'price' ] ] ] ],
			],
			'discount field marker'    => [
				[ 'discount' => self::discount( 'percentage', 10 ) + [ 'field' => 'discount' ] ],
				[ [ $unknown, 'pricing_policy.discount.field', [] ] ],
			],
			'discount duration cycles' => [
				[ 'discount' => self::discount( 'percentage', 10 ) + [ 'duration_cycles' => 3 ] ],
				[ [ $unknown, 'pricing_policy.discount.duration_cycles', [] ] ],
			],
			'discount starting cycle'  => [
				[ 'discount' => self::discount( 'percentage', 10 ) + [ 'starting_cycle' => 2 ] ],
				[ [ $unknown, 'pricing_policy.discount.starting_cycle', [] ] ],
			],
			'string discount value'    => [
				[ 'discount' => self::discount( 'percentage', '10' ) ],
				[ [ 'invalid_type', 'pricing_policy.discount.value', $number ] ],
			],
			'unknown discount type'    => [
				[ 'discount' => self::discount( 'mystery', 1 ) ],
				[ [ 'not_in_enum', 'pricing_policy.discount.type', [ 'allowed' => [ 'percentage', 'fixed_amount', 'price' ] ] ] ],
			],
			'percentage over 100'      => [
				[ 'discount' => self::discount( 'percentage', 150 ) ],
				[ [ 'out_of_bounds', 'pricing_policy.discount.value', [ 'max' => 100 ] ] ],
			],
			'negative fee'             => [
				[ 'one_time_fees' => [ self::fee( [ 'amount' => -5 ] ) ] ],
				[ [ 'out_of_bounds', 'pricing_policy.one_time_fees.0.amount', [ 'min' => 0 ] ] ],
			],
			'string fee amount'        => [
				[ 'one_time_fees' => [ self::fee( [ 'amount' => '5' ] ) ] ],
				[ [ 'invalid_type', 'pricing_policy.one_time_fees.0.amount', $number ] ],
			],
			'string fee taxable'       => [
				[ 'one_time_fees' => [ self::fee( [ 'taxable' => 'false' ] ) ] ],
				[ [ 'invalid_type', 'pricing_policy.one_time_fees.0.taxable', [ 'type' => 'boolean' ] ] ],
			],
			'fee without tax class'    => [
				[
					'one_time_fees' => [
						[
							'kind'    => 'setup',
							'amount'  => 5,
							'taxable' => false,
						],
					],
				],
				[ [ 'required', 'pricing_policy.one_time_fees.0.tax_class', [] ] ],
			],
		];
	}

	public function test_an_editor_shaped_create_is_stored_and_read_back_unchanged(): void {
		$pricing_policy = [
			'discount'      => self::discount( 'percentage', 12.5 ),
			'one_time_fees' => [ self::fee() ],
		];
		$billing_policy = [
			'period'         => 'month',
			'interval'       => 1,
			'min_cycles'     => null,
			'max_cycles'     => 12,
			'trial_duration' => null,
		];
		$response       = $this->create_plan( $pricing_policy, Package::EXTENSION_SLUG, self::BASE, $billing_policy );

		$id = $this->plan_id( $response );
		$this->assertSame( $pricing_policy, $this->fetch_pricing_policy( $id ) );
		$plan = Plans::get( $id );
		$this->assertNotNull( $plan );
		$this->assertSame( $billing_policy, $plan->get_billing_policy() );
	}

	public function test_an_editor_shaped_patch_changes_only_what_it_sends(): void {
		$id = $this->plan_id(
			$this->create_plan(
				[
					'discount'      => self::discount( 'percentage', 10 ),
					'one_time_fees' => [ self::fee() ],
				]
			)
		);

		$changed = [
			'discount'      => self::discount( 'fixed_amount', 2 ),
			'one_time_fees' => [ self::fee() ],
		];
		$this->assertSame( 200, $this->patch_plan( $id, $changed )->get_status() );
		$this->assertSame( $changed, $this->fetch_pricing_policy( $id ) );

		$cleared = [
			'discount'      => null,
			'one_time_fees' => [ self::fee() ],
		];
		$this->assertSame( 200, $this->patch_plan( $id, $cleared )->get_status() );
		$this->assertSame( $cleared, $this->fetch_pricing_policy( $id ) );
	}

	public function test_an_invalid_patch_is_refused_and_leaves_the_stored_plan_unchanged(): void {
		$id     = $this->plan_id( $this->create_plan( [ 'discount' => self::discount( 'percentage', 10 ) ] ) );
		$before = $this->fetch_pricing_policy( $id );

		$invalid = $this->patch_plan( $id, [ 'one_time_fees' => [ self::fee( [ 'amount' => 'five' ] ) ] ] );
		$this->assert_invalid_param( $invalid, [ [ 'invalid_type', 'pricing_policy.one_time_fees.0.amount', [ 'type' => 'number' ] ] ] );
		$this->assertSame( 'Must be a number.', $this->error_data( $invalid )['errors']['pricing_policy.one_time_fees.0.amount'][0]['message'] );

		$response = $this->patch_plan( $id, [ 'discount' => self::discount( 'percentage', 101 ) ] );
		$this->assert_invalid_param( $response, [ [ 'out_of_bounds', 'pricing_policy.discount.value', [ 'max' => 100 ] ] ] );
		$this->assertSame( $before, $this->fetch_pricing_policy( $id ) );
	}

	public function test_a_differently_cased_route_is_still_validated(): void {
		$response = $this->create_plan(
			[
				'discount' => [
					'type'  => 'percentage',
					'value' => 150,
				],
			],
			Package::EXTENSION_SLUG,
			'/wc/v3/subscriptions-engine/PLANS'
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $this->error_code( $response ) );
		$this->assertSame( [], $this->list_plans() );
	}

	public function test_a_plan_owned_by_another_extension_is_stored_as_given(): void {
		$payload  = [
			'policies' => [
				[
					'type'           => 'bogo',
					'starting_cycle' => '2',
				],
			],
			'discount' => self::discount( 'tiered', '5' ),
		];
		$response = $this->create_plan( $payload, 'other-extension' );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $payload, $this->fetch_pricing_policy( $this->plan_id( $response ), 'other-extension' ) );
	}

	public function test_an_unauthenticated_invalid_create_gets_the_route_auth_error(): void {
		wp_set_current_user( 0 );

		$response = $this->create_plan( [ 'discount' => self::discount( 'mystery', 1 ) ] );

		$this->assertContains( $response->get_status(), [ 401, 403 ] );
		$this->assertNotSame( 'rest_invalid_param', $this->error_code( $response ) );
	}

	public function test_an_earlier_callback_error_accumulates_with_lite_errors(): void {
		$earlier = static function ( WP_Error $errors ): void {
			$errors->add( 'earlier_error', 'Earlier.', [ 'status' => 418 ] );
		};
		add_action( 'woocommerce_subscriptions_engine_validate_plan', $earlier, 5 );

		$response = $this->create_plan( [ 'discount' => self::discount( 'mystery', 1 ) ] );

		remove_action( 'woocommerce_subscriptions_engine_validate_plan', $earlier, 5 );
		$this->assert_invalid_param( $response, [ [ 'not_in_enum', 'pricing_policy.discount.type', [ 'allowed' => [ 'percentage', 'fixed_amount', 'price' ] ] ] ] );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertSame( [ 'earlier_error' ], array_column( $data['additional_errors'], 'code' ) );
		$this->assertSame( 'Earlier.', $data['additional_errors'][0]['message'] );
		$this->assertSame( [], $this->list_plans() );
	}

	public function test_a_foreign_extension_plan_adds_no_errors(): void {
		$errors = new WP_Error();

		( new PlanWriteValidation() )->validate_plan( $errors, $this->lite_view( [ 'discount' => self::discount( 'mystery', 1 ) ] ), 'other-extension' );

		$this->assertFalse( $errors->has_errors() );
	}

	public function test_a_valid_lite_plan_adds_no_errors_and_is_not_changed(): void {
		$pricing_policy = [
			'discount'      => self::discount( 'percentage', 10 ),
			'one_time_fees' => [ self::fee() ],
		];
		$plan           = $this->lite_view( $pricing_policy );
		$errors         = new WP_Error();

		( new PlanWriteValidation() )->validate_plan( $errors, $plan, Package::EXTENSION_SLUG );

		$this->assertFalse( $errors->has_errors() );
		$this->assertSame( $pricing_policy, $plan->get_pricing_policy() );
	}

	public function test_each_invalid_term_adds_an_error_and_keeps_earlier_ones(): void {
		$errors = new WP_Error( 'earlier_error', 'Earlier.' );
		$plan   = $this->lite_view(
			[
				'discount'      => self::discount( 'mystery', 1 ),
				'one_time_fees' => [ self::fee( [ 'amount' => -5 ] ) ],
			]
		);

		( new PlanWriteValidation() )->validate_plan( $errors, $plan, Package::EXTENSION_SLUG );

		$this->assertSame( [ 'earlier_error', 'not_in_enum', 'out_of_bounds' ], $errors->get_error_codes() );
		$this->assertSame( [ 'Earlier.' ], $errors->get_error_messages( 'earlier_error' ) );
		$this->assertSame(
			[
				'field'  => 'pricing_policy.discount.type',
				'params' => [ 'allowed' => [ 'percentage', 'fixed_amount', 'price' ] ],
			],
			$errors->get_error_data( 'not_in_enum' )
		);
		$this->assertSame(
			[
				'field'  => 'pricing_policy.one_time_fees.0.amount',
				'params' => [ 'min' => 0 ],
			],
			$errors->get_error_data( 'out_of_bounds' )
		);
	}

	public function test_a_status_only_update_validates_the_stored_payloads(): void {
		// Store the old shape with Lite's validation unhooked, as a pre-existing row would be.
		remove_all_actions( 'woocommerce_subscriptions_engine_validate_plan' );
		$id = $this->plan_id( $this->create_plan( [ 'policies' => [ self::discount( 'percentage', 10 ) ] ] ) );
		PlanWriteValidation::register();

		try {
			Plans::update(
				$id,
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'status'         => 'archived',
				]
			);
			$this->fail( 'A status-only update of a plan with invalid stored pricing must be refused.' );
		} catch ( ValidationException $e ) {
			$this->assertSame( [ 'additional_properties_forbidden' ], $e->get_errors()->get_error_codes() );
			$this->assertSame( 'pricing_policy.policies', $e->get_errors()->get_error_data( 'additional_properties_forbidden' )['field'] );
		}

		$plan = Plans::get( $id );
		$this->assertNotNull( $plan );
		$this->assertSame( 'active', $plan->get_status() );
	}

	/**
	 * @dataProvider provide_unusable_billing
	 *
	 * @param array<string, mixed>|null                                  $billing_policy Billing payload.
	 * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $expected       Every error as code, field and params.
	 */
	public function test_a_create_without_usable_billing_is_rejected_and_nothing_is_stored( ?array $billing_policy, array $expected ): void {
		$response = $this->create_plan( null, Package::EXTENSION_SLUG, self::BASE, $billing_policy );

		$this->assert_invalid_param( $response, $expected );
		$this->assertSame( [], $this->list_plans() );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>|null, 1: list<array{0: string, 1: string, 2: array<string, mixed>}>}>
	 */
	public function provide_unusable_billing(): array {
		$units = [ 'allowed' => [ 'day', 'week', 'month', 'year' ] ];

		return [
			'no billing policy'   => [ null, [ [ 'required', 'billing_policy', [] ] ] ],
			'missing interval'    => [ [ 'period' => 'month' ], [ [ 'required', 'billing_policy.interval', [] ] ] ],
			'unknown period'      => [
				[
					'period'   => 'fortnight',
					'interval' => 1,
				],
				[ [ 'not_in_enum', 'billing_policy.period', $units ] ],
			],
			'zero interval'       => [
				[
					'period'   => 'month',
					'interval' => 0,
				],
				[ [ 'out_of_bounds', 'billing_policy.interval', [ 'min' => 1 ] ] ],
			],
			'string interval'     => [
				[
					'period'   => 'month',
					'interval' => '1',
				],
				[ [ 'invalid_type', 'billing_policy.interval', [ 'type' => 'integer' ] ] ],
			],
			'unknown trial unit'  => [
				[
					'period'         => 'month',
					'interval'       => 1,
					'trial_duration' => [
						'length' => 1,
						'unit'   => 'fortnight',
					],
				],
				[ [ 'not_in_enum', 'billing_policy.trial_duration.unit', $units ] ],
			],
			'min above max cycle' => [
				[
					'period'     => 'month',
					'interval'   => 1,
					'min_cycles' => 5,
					'max_cycles' => 2,
				],
				[ [ 'out_of_bounds', 'billing_policy.min_cycles', [ 'max' => 2 ] ] ],
			],
			'zero max cycles'     => [
				[
					'period'     => 'month',
					'interval'   => 1,
					'max_cycles' => 0,
				],
				[ [ 'out_of_bounds', 'billing_policy.max_cycles', [ 'min' => 1 ] ] ],
			],
			'string min cycles'   => [
				[
					'period'     => 'month',
					'interval'   => 1,
					'min_cycles' => '2',
				],
				[ [ 'invalid_type', 'billing_policy.min_cycles', [ 'type' => 'integer' ] ] ],
			],
			'string max cycles'   => [
				[
					'period'     => 'month',
					'interval'   => 1,
					'max_cycles' => '6',
				],
				[ [ 'invalid_type', 'billing_policy.max_cycles', [ 'type' => 'integer' ] ] ],
			],
			'interval and max'    => [
				[
					'period'     => 'month',
					'interval'   => 0,
					'max_cycles' => 0,
				],
				[
					[ 'out_of_bounds', 'billing_policy.interval', [ 'min' => 1 ] ],
					[ 'out_of_bounds', 'billing_policy.max_cycles', [ 'min' => 1 ] ],
				],
			],
		];
	}

	public function test_a_billing_error_reaches_rest_translated(): void {
		$translate = static function ( string $translation, string $text, string $domain ): string {
			return 'woocommerce-subscriptions-lite' === $domain && 'Must not exceed %d.' === $text ? 'At most %d.' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );

		try {
			$response = $this->create_plan(
				null,
				Package::EXTENSION_SLUG,
				self::BASE,
				[
					'period'     => 'month',
					'interval'   => 1,
					'min_cycles' => 5,
					'max_cycles' => 2,
				]
			);
		} finally {
			remove_filter( 'gettext', $translate, 10 );
		}

		$this->assert_invalid_param( $response, [ [ 'out_of_bounds', 'billing_policy.min_cycles', [ 'max' => 2 ] ] ] );
		$data = $this->error_data( $response );
		$this->assertSame( 'At most 2.', $data['errors']['billing_policy.min_cycles'][0]['message'] );
		$this->assertSame( 'billing_policy.min_cycles: At most 2.', $data['params']['billing_policy'] );
	}

	public function test_billing_and_pricing_errors_are_reported_together(): void {
		$over_100 = [
			'type'  => 'percentage',
			'value' => 150,
		];
		$response = $this->create_plan(
			[
				'discount'      => $over_100,
				'one_time_fees' => [ self::fee( [ 'amount' => -1 ] ) ],
			],
			Package::EXTENSION_SLUG,
			self::BASE,
			[
				'period'     => 'month',
				'interval'   => 1,
				'min_cycles' => 5,
				'max_cycles' => 2,
			]
		);

		$this->assert_invalid_param(
			$response,
			[
				[ 'out_of_bounds', 'billing_policy.min_cycles', [ 'max' => 2 ] ],
				[ 'out_of_bounds', 'pricing_policy.discount.value', [ 'max' => 100 ] ],
				[ 'out_of_bounds', 'pricing_policy.one_time_fees.0.amount', [ 'min' => 0 ] ],
			]
		);
		$data = $this->error_data( $response );
		$this->assertSame(
			'pricing_policy.discount.value: Must not exceed 100 for a percentage discount. pricing_policy.one_time_fees.0.amount: Must not be negative.',
			$data['params']['pricing_policy']
		);
		$this->assertSame(
			[
				'field'  => 'pricing_policy.discount.value',
				'params' => [ 'max' => 100 ],
			],
			$data['details']['pricing_policy']['data'],
			'A Lite error reaches `details` with its field and params.'
		);
		$this->assertSame( [], $this->list_plans() );
	}

	public function test_an_engine_refusal_and_a_lite_error_are_reported_together(): void {
		$request = new WP_REST_Request( 'POST', self::BASE );
		$request->set_body_params(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'name'           => '',
				'billing_policy' => [
					'period'   => 'month',
					'interval' => 1,
				],
				'pricing_policy' => [ 'discount' => self::discount( 'mystery', 1 ) ],
			]
		);

		$response = rest_do_request( $request );

		$this->assert_invalid_param(
			$response,
			[
				[ 'required', 'name', [] ],
				[ 'not_in_enum', 'pricing_policy.discount.type', [ 'allowed' => [ 'percentage', 'fixed_amount', 'price' ] ] ],
			]
		);
		$this->assertSame( [], $this->list_plans() );
	}

	public function test_a_plan_with_unusable_stored_billing_can_be_archived_but_not_restored(): void {
		$plan = $this->make_unvalidated_plan( 'month', 1, null, [ 'billing_policy' => null ] );
		$id   = $plan->get_id();

		$this->assertInstanceOf(
			PlanView::class,
			Plans::update(
				$id,
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'status'         => 'archived',
				]
			),
			'Archiving skips the billing check.'
		);

		try {
			Plans::update(
				$id,
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'status'         => 'active',
				]
			);
			$this->fail( 'Restoring a plan without usable billing must be refused.' );
		} catch ( ValidationException $e ) {
			$this->assertSame( [ 'required' ], $e->get_errors()->get_error_codes() );
			$this->assertSame( 'billing_policy', $e->get_errors()->get_error_data( 'required' )['field'] );
		}

		$stored = Plans::get( $id );
		$this->assertNotNull( $stored );
		$this->assertSame( 'archived', $stored->get_status() );
	}

	public function test_an_archived_plan_billing_change_is_validated(): void {
		$id = $this->make_plan( 'month', 1, null, [ 'status' => 'archived' ] )->get_id();

		try {
			Plans::update(
				$id,
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'billing_policy' => [
						'period'   => 'month',
						'interval' => 0,
					],
				]
			);
			$this->fail( 'An unbillable billing payload must be refused on an archived plan too.' );
		} catch ( ValidationException $e ) {
			$this->assertSame( [ 'out_of_bounds' ], $e->get_errors()->get_error_codes() );
			$this->assertSame( 'billing_policy.interval', $e->get_errors()->get_error_data( 'out_of_bounds' )['field'] );
		}

		$stored = Plans::update(
			$id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'name'           => 'Renamed',
				'billing_policy' => [
					'period'   => 'week',
					'interval' => 2,
				],
			]
		);

		$this->assertNotNull( $stored, 'A billable change to an archived plan is accepted.' );
		$this->assertSame( 'week', $stored->get_billing_policy()['period'] ?? null );
	}

	public function test_creating_an_archived_plan_validates_its_billing(): void {
		$this->expectException( ValidationException::class );

		Plans::create(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'name'           => 'Archived on arrival',
				'status'         => 'archived',
				'billing_policy' => null,
			]
		);
	}

	public function test_the_php_facade_runs_the_lite_validation(): void {
		try {
			Plans::create(
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'name'           => 'Fortnightly',
					'billing_policy' => [
						'period'   => 'fortnight',
						'interval' => 1,
					],
				]
			);
			$this->fail( 'Plans::create() must run the Lite billing validation.' );
		} catch ( ValidationException $e ) {
			$this->assertSame( [ 'not_in_enum' ], $e->get_errors()->get_error_codes() );
			$this->assertSame( 'billing_policy.period', $e->get_errors()->get_error_data( 'not_in_enum' )['field'] );
		}

		$this->assertSame( [], Plans::list( [ 'extension_slug' => Package::EXTENSION_SLUG ] ) );
	}

	public function test_a_foreign_extension_plan_without_billing_is_not_checked(): void {
		$plan = Plans::create(
			[
				'extension_slug' => 'other-extension',
				'name'           => 'No cadence',
			]
		);

		$this->assertGreaterThan( 0, $plan->get_id() );
	}

	/**
	 * A discount.
	 *
	 * @param string $type  Discount type.
	 * @param mixed  $value Discount value.
	 * @return array<string, mixed>
	 */
	private static function discount( string $type, $value ): array {
		return [
			'type'  => $type,
			'value' => $value,
		];
	}

	/**
	 * A fee with every key, as the editor writes it.
	 *
	 * @param array<string, mixed> $overrides Keys to replace.
	 * @return array<string, mixed>
	 */
	private static function fee( array $overrides = [] ): array {
		return array_merge(
			[
				'kind'      => 'setup',
				'amount'    => 4.99,
				'taxable'   => true,
				'tax_class' => '',
			],
			$overrides
		);
	}

	/**
	 * A stored Lite plan with the given pricing payload, written unvalidated.
	 *
	 * @param array<string, mixed> $pricing_policy Pricing payload.
	 */
	private function lite_view( array $pricing_policy ): PlanView {
		return $this->make_unvalidated_plan( 'month', 1, null, [ 'pricing_policy' => $pricing_policy ] );
	}

	/**
	 * POST a monthly plan.
	 *
	 * @param array<string, mixed>|null $pricing_policy Pricing payload.
	 * @param string                    $extension_slug Owner slug.
	 * @param string                    $route          Route to POST to.
	 * @param array<string, mixed>|null $billing_policy Billing payload.
	 */
	private function create_plan(
		?array $pricing_policy,
		string $extension_slug = Package::EXTENSION_SLUG,
		string $route = self::BASE,
		?array $billing_policy = [
			'period'   => 'month',
			'interval' => 1,
		]
	): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params(
			[
				'extension_slug' => $extension_slug,
				'name'           => 'Monthly',
				'billing_policy' => $billing_policy,
				'pricing_policy' => $pricing_policy,
			]
		);

		return rest_do_request( $request );
	}

	/**
	 * PATCH a Lite plan's pricing payload.
	 *
	 * @param int                  $id             Plan id.
	 * @param array<string, mixed> $pricing_policy Pricing payload.
	 */
	private function patch_plan( int $id, array $pricing_policy ): WP_REST_Response {
		$request = new WP_REST_Request( 'PATCH', self::BASE . '/' . $id );
		$request->set_body_params(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'pricing_policy' => $pricing_policy,
			]
		);

		return rest_do_request( $request );
	}

	/**
	 * The stored pricing payload, read back through the route.
	 *
	 * @param int    $id             Plan id.
	 * @param string $extension_slug Owner slug.
	 * @return array<string, mixed>
	 */
	private function fetch_pricing_policy( int $id, string $extension_slug = Package::EXTENSION_SLUG ): array {
		$request = new WP_REST_Request( 'GET', self::BASE . '/' . $id );
		$request->set_query_params( [ 'extension_slug' => $extension_slug ] );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertIsArray( $data['pricing_policy'] );

		return $data['pricing_policy'];
	}

	/**
	 * Lite's stored plans, read back through the route.
	 *
	 * @return array<int, mixed>
	 */
	private function list_plans(): array {
		$request = new WP_REST_Request( 'GET', self::BASE );
		$request->set_query_params( [ 'extension_slug' => Package::EXTENSION_SLUG ] );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * Plan id from a create response.
	 *
	 * @param WP_REST_Response $response Create response.
	 */
	private function plan_id( WP_REST_Response $response ): int {
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return (int) $data['id'];
	}

	/**
	 * Error code of an error response.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private function error_code( WP_REST_Response $response ): string {
		$data = $response->get_data();

		return is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';
	}

	/**
	 * Data of an error response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string, mixed>
	 */
	private function error_data( WP_REST_Response $response ): array {
		// Read the data as a client does: the engine sends empty params as JSON objects.
		$data = json_decode( (string) wp_json_encode( $response->get_data() ), true );
		$this->assertIsArray( $data );
		$this->assertIsArray( $data['data'] ?? null );

		return $data['data'];
	}

	/**
	 * Assert a 400 `rest_invalid_param` response carrying exactly the expected errors: `errors`
	 * maps each field to its codes and params, and `params` / `details` have an entry for each
	 * top-level arg. Order across fields is not asserted; the composed text is left to dedicated tests.
	 *
	 * @param WP_REST_Response                                           $response Response.
	 * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $expected Every error as code, field (dot path) and params.
	 */
	private function assert_invalid_param( WP_REST_Response $response, array $expected ): void {
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $this->error_code( $response ) );

		$data   = $this->error_data( $response );
		$errors = [];
		foreach ( $data['errors'] as $field => $field_errors ) {
			foreach ( $field_errors as $error ) {
				$errors[ $field ][] = [ $error['code'], $error['params'] ];
			}
		}

		$expected_errors = [];
		$args            = [];
		foreach ( $expected as [ $code, $field, $params ] ) {
			$expected_errors[ $field ][] = [ $code, $params ];
			$args[]                      = explode( '.', $field )[0];
		}
		$args = array_values( array_unique( $args ) );
		sort( $args );
		ksort( $expected_errors );
		ksort( $errors );

		$this->assertSame( $expected_errors, $errors );
		foreach ( [ 'params', 'details' ] as $key ) {
			$actual_args = array_keys( $data[ $key ] );
			sort( $actual_args );
			$this->assertSame( $args, $actual_args, "Each top-level arg has a `$key` entry." );
		}
	}

	public function test_a_failed_stored_plan_read_refuses_the_write(): void {
		$id = $this->plan_id( $this->create_plan( [ 'one_time_fees' => [] ] ) );
		$this->set_plan_status( $id, 'archived' );
		// Break the stored-plan read the validation makes, not the engine's own reads before it.
		add_action(
			'woocommerce_subscriptions_engine_validate_plan',
			function (): void {
				$this->fail_next_query( self::plan_read() );
			},
			1
		);

		$response = $this->patch_plan(
			$id,
			[
				'discount' => [
					'type'  => 'percentage',
					'value' => 5,
				],
			]
		);

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_subscriptions_engine_plan_validation_failed', $response->get_data()['code'] );
		$this->assertSame( [ 'one_time_fees' => [] ], $this->fetch_pricing_policy( $id ), 'The plan is not written.' );
	}
}
