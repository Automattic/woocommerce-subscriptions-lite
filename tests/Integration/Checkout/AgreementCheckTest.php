<?php
/**
 * Integration tests for the agreement check at checkout: an order from a page that showed the
 * checkbox without a tick is refused.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\AgreementCheck;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementCheckboxSetting;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WP_Error;

/**
 * The check runs through the hooks that Bootstrap registers.
 *
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\AgreementCheck
 */
final class AgreementCheckTest extends LiteIntegrationTestCase {

	use FillsCart {
		set_up as private set_up_cart;
	}

	private const MESSAGE = 'Please agree to the recurring charges to place your order.';

	private const REQUEST_NAMESPACE = 'woocommerce-subscriptions-lite-terms-agreement';

	/**
	 * Plan of the product in the cart.
	 *
	 * @var int
	 */
	private $plan_id;

	/**
	 * Put a product on a plan in the cart of a customer who can check out.
	 */
	public function set_up(): void {
		$this->set_up_cart();
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );

		// WooCommerce keeps the fields an earlier test built, with that test's required state.
		WC()->checkout()->checkout_fields = null;

		[ $product_id, $this->plan_id ] = $this->make_product_on_plan();
		$this->make_virtual( $product_id );
		$this->add_to_cart( $product_id, $this->plan_id );
		wc_clear_notices();
	}

	/**
	 * The body of a block checkout request with the given data of the terms block.
	 *
	 * @param array<string, bool|null> $data Data of the block.
	 * @return array<string, mixed>
	 */
	private static function get_block_body( array $data ): array {
		return [ 'extensions' => [ self::REQUEST_NAMESPACE => $data ] ];
	}

	private function assert_no_order(): void {
		$this->assertSame( [], wc_get_orders( [ 'customer_id' => get_current_user_id() ] ), 'No order exists.' );
	}

	/**
	 * The page decides, not the setting: it can change after the page was loaded.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_enabled Whether the setting is on when the order is placed.
	 */
	public function test_classic_checkout_without_a_tick_is_refused( bool $is_enabled ): void {
		AgreementCheckboxSetting::set_enabled( $is_enabled );

		$response = $this->submit_classic_checkout( [ AgreementCheck::CHECKBOX_FIELD => '0' ] );

		$this->assertSame( 'failure', $response['result'] ?? null, (string) wp_json_encode( $response ) );
		$this->assertStringContainsString( self::MESSAGE, (string) $response['messages'] );
		$this->assertStringContainsString( 'data-id="woocommerce_subscriptions_lite_agreement_checkbox"', (string) $response['messages'] );
		$this->assert_no_order();
	}

	/**
	 * @testWith [{"_wcsl_agreement_checkbox": "1"}]
	 *           [{}]
	 *
	 * @param array<string, string> $fields Posted fields.
	 */
	public function test_classic_checkout_with_a_tick_or_without_the_box_is_accepted( array $fields ): void {
		AgreementCheckboxSetting::set_enabled( true );

		$response = $this->submit_classic_checkout( $fields );

		$this->assertSame( 'success', $response['result'] ?? null, (string) wp_json_encode( $response ) );
	}

	public function test_an_update_of_the_classic_totals_is_not_refused(): void {
		$_POST[ AgreementCheck::CHECKBOX_FIELD ] = '0';
		$check                                   = new AgreementCheck();
		$update_errors                           = new WP_Error();
		$order_errors                            = new WP_Error();

		$check->refuse_classic_checkout( [ 'woocommerce_checkout_update_totals' => true ], $update_errors );
		$check->refuse_classic_checkout( [ 'woocommerce_checkout_update_totals' => false ], $order_errors );
		unset( $_POST[ AgreementCheck::CHECKBOX_FIELD ] );

		$this->assertFalse( $update_errors->has_errors() );
		$this->assertTrue( $order_errors->has_errors() );
	}

	/**
	 * The page decides, not the setting: it can change after the page was loaded.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_enabled Whether the setting is on when the order is placed.
	 */
	public function test_block_checkout_without_a_tick_is_refused( bool $is_enabled ): void {
		AgreementCheckboxSetting::set_enabled( $is_enabled );

		$response = $this->place_store_api_order( 'cod', self::get_block_body( [ 'checkbox_checked' => false ] ) );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( 'woocommerce_subscriptions_lite_agreement_required', $data['code'] );
		$this->assertSame( self::MESSAGE, $data['message'] );
		$this->assert_no_order();
	}

	/**
	 * What a page with a tick, and a page without the box, can send.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public function provide_accepted_block_bodies(): array {
		return [
			'ticked'       => [ self::get_block_body( [ 'checkbox_checked' => true ] ) ],
			'null'         => [ self::get_block_body( [ 'checkbox_checked' => null ] ) ],
			// WordPress decodes an empty JSON object as an empty array.
			'empty object' => [ self::get_block_body( [] ) ],
			'no data'      => [ [] ],
		];
	}

	/**
	 * @dataProvider provide_accepted_block_bodies
	 *
	 * @param array<string, mixed> $body Body parameters.
	 */
	public function test_block_checkout_with_a_tick_or_without_the_box_is_accepted( array $body ): void {
		AgreementCheckboxSetting::set_enabled( true );

		$response = $this->place_store_api_order( 'cod', $body );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_block_checkout_reports_changed_plan_terms_first(): void {
		$body = self::get_block_body( [ 'checkbox_checked' => false ] );
		$this->change_plan( $this->plan_id, 'edited' );

		$first  = $this->place_store_api_order( 'cod', $body )->get_data();
		$second = $this->place_store_api_order( 'cod', $body )->get_data();

		$this->assertSame( 'woocommerce_subscriptions_lite_plan_terms_changed', $first['code'] );
		$this->assertSame( 'woocommerce_subscriptions_lite_agreement_required', $second['code'] );
	}

	public function test_classic_checkout_reports_changed_plan_terms_too(): void {
		$this->change_plan( $this->plan_id, 'edited' );

		$response = $this->submit_classic_checkout( [ AgreementCheck::CHECKBOX_FIELD => '0' ] );

		$this->assertStringContainsString( 'have changed', (string) $response['messages'] );
		$this->assertStringContainsString( self::MESSAGE, (string) $response['messages'] );
	}
}
