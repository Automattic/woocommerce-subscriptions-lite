<?php
/**
 * Integration tests for the agreement captured when an order with a subscription is placed, in
 * the classic checkout and through the Store API.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout;

use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Cart\OutdatedPlanTerms;
use Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringSummary;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\AgreementCapture;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementRecord;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DateTimeImmutable;
use WC_Order;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\AgreementCapture
 */
final class AgreementCaptureTest extends LiteIntegrationTestCase {

	/**
	 * The product in the cart: $20.00, sold on a monthly plan at 10% off, so $18.00 a month.
	 *
	 * @var int
	 */
	private $product_id;

	/**
	 * The first renewal the checkout shows for the cart, as a UTC moment. Read before the order is
	 * placed: checkout empties the cart.
	 *
	 * @var DateTimeImmutable
	 */
	private $first_renewal;

	/**
	 * The first renewal date as the checkout shows it.
	 *
	 * @var string
	 */
	private $first_renewal_date;

	/**
	 * Put a product on a plan in the cart of a customer who can check out.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( did_action( 'wp_loaded' ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		// WordPress redirects and starts output buffers on this hook, so only Lite's handler runs.
		remove_all_actions( 'template_redirect' );
		OutdatedPlanTerms::register();
		$this->enable_only_gateways( [ 'cod' ] );
		$this->support_engine_charges( 'cod' );
		wp_set_current_user( $this->create_customer() );

		// WooCommerce keeps the fields an earlier test built, with that test's required state.
		WC()->checkout()->checkout_fields = null;

		[ $this->product_id, $plan_id ] = $this->make_product_on_plan();
		$this->make_virtual( $this->product_id );
		$_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] = (string) $plan_id;
		WC()->cart->add_to_cart( $this->product_id );
		wc_clear_notices();

		$summary = RecurringSummary::from_cart( WC()->cart );
		$this->assertNotNull( $summary );
		$this->first_renewal      = $summary->get_first_renewal();
		$this->first_renewal_date = $summary->get_first_renewal_date();
	}

	/**
	 * Empty the cart and forget the session and the posted plan between tests.
	 */
	public function tear_down(): void {
		WC()->cart->empty_cart();
		wc_clear_notices();
		WC()->session->forget_session();
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		parent::tear_down();
	}

	/**
	 * The customer's only order.
	 */
	private function get_only_order(): WC_Order {
		$orders = wc_get_orders( [ 'customer_id' => get_current_user_id() ] );
		$this->assertCount( 1, $orders );

		return $orders[0];
	}

	/**
	 * The record kept on the customer's only order.
	 */
	private function get_recorded(): AgreementRecord {
		$saved  = $this->get_only_order()->get_meta( AgreementRecord::ORDER_META_KEY );
		$record = AgreementRecord::from_payload( $saved );
		$this->assertNotNull( $record, implode( '; ', AgreementRecord::get_problems( $saved ) ) );

		return $record;
	}

	/**
	 * Assert the record holds what the checkout showed for the cart: the default texts with
	 * `$label` in them, and the summary's figures.
	 *
	 * @param AgreementRecord $record          The record.
	 * @param string          $label           The order button's label in the record.
	 * @param bool            $label_from_page Whether the page reported it.
	 */
	private function assert_records_the_checkout( AgreementRecord $record, string $label, bool $label_from_page ): void {
		$this->assertSame( AgreementRecord::PAGE_CHECKOUT, $record->get_page() );
		$this->assertNull( $record->get_order_id(), 'The order is tied to the record when it reaches the history.' );
		$this->assertEqualsWithDelta( time(), $record->get_agreed_at()->getTimestamp(), 60, 'Agreed just now.' );
		$this->assertSame(
			[
				'means'           => AgreementRecord::MEANS_ORDER_BUTTON,
				'label'           => $label,
				'label_from_page' => $label_from_page,
			],
			$record->get_agreed_by()
		);
		$this->assertSame(
			[
				'enabled' => false,
				'shown'   => false,
			],
			$record->get_tick_box()
		);

		$texts = $record->get_texts();
		$this->assertStringStartsWith( 'Your cart contains an automatically renewing subscription.', $texts['disclosure'] );
		$this->assertStringContainsString( 'You can cancel any time from <a href="', $texts['disclosure'], 'The cancellation instructions are filled in, with their link.' );
		$this->assertSame( 'By selecting ' . esc_html( $label ) . ', you expressly agree to these charges.', $texts['agreement_sentence'] );

		$figures = $record->get_summary();
		$this->assertSame( '18.00', $figures['recurring_total'] );
		$this->assertSame( 'USD', $figures['currency'] );
		$this->assertSame( 'month', $figures['period'] );
		$this->assertSame( 1, $figures['interval'] );
		$this->assertSame( $this->first_renewal->format( 'Y-m-d' ), substr( $figures['first_renewal_gmt'], 0, 10 ) );
		$this->assertNull( $figures['max_cycles'] );
		$this->assertNull( $figures['final_payment_gmt'] );
		$this->assertSame(
			[
				'recurring_total'    => '$18.00 / month',
				'first_renewal_date' => $this->first_renewal_date,
				'length'             => '',
			],
			$figures['shown']
		);
	}

	public function test_the_classic_checkout_prints_the_label_field_with_the_stores_label(): void {
		ob_start();
		do_action( 'woocommerce_review_order_before_submit' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString(
			sprintf( '<input type="hidden" name="%s" class="%s" value="Place order" />', AgreementCapture::LABEL_FIELD, AgreementCapture::LABEL_FIELD_CLASS ),
			$html
		);
	}

	public function test_a_one_time_cart_prints_no_label_field(): void {
		WC()->cart->empty_cart();
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		WC()->cart->add_to_cart( $this->product_id );

		ob_start();
		do_action( 'woocommerce_review_order_before_submit' );

		$this->assertStringNotContainsString( AgreementCapture::LABEL_FIELD, (string) ob_get_clean() );
	}

	public function test_the_classic_checkout_keeps_the_record_on_the_order_with_the_label_the_page_showed(): void {
		$response = $this->submit_classic_checkout( [ AgreementCapture::LABEL_FIELD => 'Pay now' ] );

		$this->assertSame( 'success', $response['result'] ?? null, (string) wp_json_encode( $response ) );
		$this->assert_records_the_checkout( $this->get_recorded(), 'Pay now', true );
	}

	public function test_without_a_reported_label_the_stores_label_stands_and_the_record_says_so(): void {
		add_filter(
			'woocommerce_order_button_text',
			static function (): string {
				return 'Subscribe & pay';
			}
		);

		$this->submit_classic_checkout();

		$this->assert_records_the_checkout( $this->get_recorded(), 'Subscribe & pay', false );
	}

	public function test_a_reported_label_is_kept_as_text_and_capped(): void {
		$this->submit_classic_checkout( [ AgreementCapture::LABEL_FIELD => ' <b>Pay</b> ' . str_repeat( 'now ', 60 ) ] );

		$label = $this->get_recorded()->get_agreed_by()['label'];
		$this->assertStringStartsWith( 'Pay now now', $label );
		$this->assertStringNotContainsString( '<', $label );
		$this->assertLessThanOrEqual( 200, mb_strlen( $label ) );
	}

	public function test_a_blank_reported_label_counts_as_none(): void {
		$this->submit_classic_checkout( [ AgreementCapture::LABEL_FIELD => '   ' ] );

		$this->assert_records_the_checkout( $this->get_recorded(), 'Place order', false );
	}

	public function test_the_record_holds_the_texts_as_the_merchant_edited_them_with_their_links(): void {
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'It renews. See our <a href="https://example.com/terms">terms</a>. [cancellation_instructions]' );
		TermsAgreementTexts::set( TermsAgreementTexts::AGREEMENT_SENTENCE, 'Press [order_button] to agree.' );

		$this->submit_classic_checkout( [ AgreementCapture::LABEL_FIELD => 'Go' ] );
		// A later edit never reaches the record.
		TermsAgreementTexts::set( TermsAgreementTexts::DISCLOSURE, 'Changed since.' );

		$texts = $this->get_recorded()->get_texts();
		$this->assertStringStartsWith( 'It renews. See our <a href="https://example.com/terms">terms</a>. You can cancel any time from <a href="', $texts['disclosure'] );
		$this->assertSame( 'Press Go to agree.', $texts['agreement_sentence'] );
	}

	public function test_a_one_time_order_gets_no_record(): void {
		WC()->cart->empty_cart();
		unset( $_POST[ CartItemPlan::SELLING_PLAN_ID_KEY ] );
		WC()->cart->add_to_cart( $this->product_id );

		$this->submit_classic_checkout( [ AgreementCapture::LABEL_FIELD => 'Pay now' ] );

		$this->assertFalse( $this->get_only_order()->meta_exists( AgreementRecord::ORDER_META_KEY ) );
	}

	public function test_the_block_checkout_keeps_the_record_with_the_label_its_request_carries(): void {
		$response = $this->place_store_api_order( 'cod', [ 'extensions' => [ Package::EXTENSION_SLUG => [ AgreementCapture::LABEL_PARAM => 'Place Order' ] ] ] );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assert_records_the_checkout( $this->get_recorded(), 'Place Order', true );
	}

	public function test_a_block_checkout_request_without_the_label_falls_back_to_the_stores(): void {
		$response = $this->place_store_api_order( 'cod' );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_records_the_checkout( $this->get_recorded(), 'Place order', false );
	}

	public function test_the_store_api_checkout_schema_declares_the_label(): void {
		$schema     = \Automattic\WooCommerce\StoreApi\StoreApi::container()->get( \Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema::class );
		$properties = (array) $schema->get_endpoint_schema( \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER );
		$lite       = $properties[ Package::EXTENSION_SLUG ]['properties'] ?? [];

		$this->assertArrayHasKey( AgreementCapture::LABEL_PARAM, $lite );
		$this->assertArrayHasKey( 'plan_terms_hashes', $lite, 'The schema keeps its other key.' );
	}

	public function test_a_capture_that_fails_is_logged_and_never_blocks_the_order(): void {
		$this->capture_log();
		add_filter(
			'woocommerce_order_button_text',
			static function (): string {
				return ''; // No label at all: the record is refused.
			}
		);

		$response = $this->submit_classic_checkout();

		$this->assertSame( 'success', $response['result'] ?? null, (string) wp_json_encode( $response ) );
		$this->assertFalse( $this->get_only_order()->meta_exists( AgreementRecord::ORDER_META_KEY ) );
		$this->assertSame( [ Package::EXTENSION_SLUG ], $this->logged_sources_of( 'AgreementCapture: the agreement could not be recorded at checkout: The agreement record is not canonical: agreed_by.label is not a non-empty string.' ) );
	}
}
