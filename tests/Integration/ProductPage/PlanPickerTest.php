<?php
/**
 * Integration tests for the PDP plan picker.
 *
 * The picker runs END TO END: real products, plans resolved through Lite's
 * plan resolver from real applicability meta, and the packaged template
 * rendered through the real wc_get_template() - so the gating, the
 * server-painted picker states, and the theme-override seam are all exercised
 * as in production.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\ProductPage;

use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanPicker;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DOMDocument;
use DOMXPath;
use WC_Product;
use WC_Product_External;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_HTML_Tag_Processor;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanPicker
 */
final class PlanPickerTest extends LiteIntegrationTestCase {

	/**
	 * Path of the temporary theme-override template, when a test creates one.
	 *
	 * @var string|null
	 */
	private $override_template = null;

	public function tear_down(): void {
		if ( null !== $this->override_template && file_exists( $this->override_template ) ) {
			wp_delete_file( $this->override_template );
			$this->override_template = null;
		}
		wp_dequeue_script_module( PlanPicker::MODULE_ID );
		wp_dequeue_style( PlanPicker::STYLE_HANDLE );
		parent::tear_down();
	}

	/**
	 * Create a saved product of the given class, priced and marked as selling
	 * on all storewide plans.
	 *
	 * @param string $product_class  Product class (a WC_Product subclass) to instantiate.
	 * @param bool   $allow_one_time Whether one-time purchase stays offered.
	 */
	private function subscribable_product( string $product_class = WC_Product_Simple::class, bool $allow_one_time = true ): WC_Product {
		$product = new $product_class();
		$product->set_name( 'Coffee Box' );
		if ( ! $product instanceof WC_Product_Variable ) {
			$product->set_regular_price( '24.00' );
		}
		$product->save();

		( new ApplicabilityStore() )->set(
			$product->get_id(),
			new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL, [], $allow_one_time )
		);

		return $product;
	}

	public function test_render_returns_empty_for_unsupported_product_types(): void {
		$this->make_plan();
		$product = new WC_Product_External();
		$product->set_name( 'Affiliate Gadget' );
		$product->save();

		$this->assertSame( '', ( new PlanPicker() )->render( $product ) );
	}

	public function test_render_returns_empty_when_no_plans_resolve(): void {
		$this->make_plan();

		// A real plan exists storewide, but the product's applicability keeps
		// the default (disable), so nothing resolves for it.
		$product = new WC_Product_Simple();
		$product->set_name( 'One-time Mug' );
		$product->set_regular_price( '24.00' );
		$product->save();

		$this->assertSame( '', ( new PlanPicker() )->render( $product ) );
	}

	public function test_render_paints_the_one_time_preselected_picker(): void {
		$plan    = $this->make_plan();
		$product = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( 'data-wp-interactive="woocommerce-subscriptions-lite/plan-picker"', $html );
		$this->assertStringContainsString( 'name="_wcsl_selling_plan_id"', $html, 'The chosen plan posts as the key the checkout slice reads.' );
		$this->assertStringContainsString( 'value="' . (int) $plan->get_id() . '"', $html, 'Each plan renders as a select option.' );
		$this->assertStringContainsString( 'value="one-time"', $html );
		$this->assertStringContainsString( 'checked="checked"', $html, 'One-time purchase is preselected when allowed.' );
		$this->assertStringContainsString( 'value="subscribe"', $html, 'The subscribe mode radio renders alongside one-time.' );
		$this->assertMatchesRegularExpression(
			'/value="subscribe"\s+disabled="disabled"/',
			$html,
			'The subscribe radio is server-painted disabled: the no-JS fallback stays on one-time; the view module enables it on hydration.'
		);
		$this->assertMatchesRegularExpression( '/class="wc-subscriptions-lite-plan-picker__plans"[^>]*\shidden/s', $html, 'The plans block starts server-painted hidden.' );
	}

	/**
	 * The picker's Interactivity API context, decoded.
	 *
	 * @param string $html Picker HTML.
	 * @return array<string, mixed>
	 */
	private static function context_of( string $html ): array {
		preg_match( '/data-wp-context="([^"]*)"/', $html, $matches );

		return (array) json_decode( html_entity_decode( $matches[1] ?? '', ENT_QUOTES ), true );
	}

	/**
	 * The text a sighted shopper reads: as_text() without WooCommerce's screen reader text.
	 *
	 * @param string $html Price HTML.
	 */
	private static function shown_text( string $html ): string {
		return self::as_text( (string) preg_replace( '#<span class="screen-reader-text">.*?</span>#s', '', $html ) );
	}

	public function test_options_show_the_plan_names_without_a_price(): void {
		$monthly   = $this->make_plan( 'month', 1, null, [ 'name' => 'Monthly coffee' ] );
		$quarterly = $this->make_plan( 'month', 3, null, [ 'name' => 'Every quarter, a long name that stays whole' ] );
		$product   = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		preg_match_all( '#<option value="(\d+)">\s*(.*?)\s*</option>#s', $html, $options );
		$this->assertSame( [ (string) $monthly->get_id(), (string) $quarterly->get_id() ], $options[1] );
		$this->assertSame( [ 'Monthly coffee', 'Every quarter, a long name that stays whole' ], $options[2] );
		$this->assertStringNotContainsString( '$', implode( ' ', $options[2] ) );
	}

	public function test_the_context_carries_the_plan_choices_the_first_plan_and_the_labels(): void {
		$ten     = $this->make_policy_plan( 'percentage', 10 );
		$none    = $this->make_policy_plan( null );
		$product = $this->subscribable_product();

		$context = self::context_of( ( new PlanPicker() )->render( $product ) );

		$this->assertSame( [ (string) $ten->get_id(), (string) $none->get_id() ], array_map( 'strval', array_keys( $context['plans'] ) ) );
		$this->assertSame( '$24.00 $21.60', self::shown_text( $context['plans'][ $ten->get_id() ]['price_html'] ) );
		$this->assertTrue( $context['plans'][ $ten->get_id() ]['saves'] );
		$this->assertSame( '$24.00', self::shown_text( $context['plans'][ $none->get_id() ]['price_html'] ) );
		$this->assertFalse( $context['plans'][ $none->get_id() ]['saves'] );
		$this->assertSame( (string) $ten->get_id(), $context['planId'] );
		$this->assertSame(
			[
				'subscribe'        => 'Subscribe',
				'subscribeAndSave' => 'Subscribe & save',
			],
			$context['labels']
		);
	}

	public function test_a_simple_product_s_hidden_price_leaves_its_plans_without_a_price(): void {
		$plan    = $this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product();
		add_filter( 'woocommerce_get_price_html', '__return_empty_string' );

		$context = self::context_of( ( new PlanPicker() )->render( $product ) );

		$this->assertSame( '', $context['plans'][ $plan->get_id() ]['price_html'] );
	}

	public function test_a_simple_product_on_sale_prices_its_plans_on_the_sale_price(): void {
		$plan    = $this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product();
		$product->set_sale_price( '12.00' );
		$product->save();

		$context = self::context_of( ( new PlanPicker() )->render( $product ) );

		$this->assertSame( '$12.00 $10.80', self::shown_text( $context['plans'][ $plan->get_id() ]['price_html'] ) );
	}

	public function test_plan_prices_show_the_taxed_price_when_prices_display_with_tax(): void {
		$this->enable_taxes( 'incl' );
		$plan    = $this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product();

		$context = self::context_of( ( new PlanPicker() )->render( $product ) );

		$this->assertSame( '$26.40 $23.76', self::shown_text( $context['plans'][ $plan->get_id() ]['price_html'] ) );
	}

	public function test_the_label_reads_subscribe_and_save_when_the_first_plan_saves(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertMatchesRegularExpression( '#<span data-wp-text="state.subscribeLabel">Subscribe &amp; save</span>#', $html );
	}

	public function test_the_label_reads_subscribe_when_the_first_plan_does_not_save(): void {
		$this->make_policy_plan( null );
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertMatchesRegularExpression( '#<span data-wp-text="state.subscribeLabel">Subscribe</span>#', $html );
	}

	/**
	 * The `autocomplete` value of every mode radio and plan select, in document order.
	 *
	 * @param string $html Picker HTML.
	 * @return array<int, string|true|null>
	 */
	private static function autocomplete_of_controls( string $html ): array {
		$values = [];
		$tags   = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			if ( in_array( $tags->get_tag(), [ 'INPUT', 'SELECT' ], true ) ) {
				$values[] = $tags->get_attribute( 'autocomplete' );
			}
		}

		return $values;
	}

	/**
	 * The browser must not restore the controls on a reload: the context always starts on the
	 * default mode and the first plan, so restored controls would show and post another choice.
	 */
	public function test_the_mode_radios_and_the_plan_select_are_not_restored_on_reload(): void {
		$this->make_plan();

		$html = ( new PlanPicker() )->render( $this->subscribable_product() );

		$this->assertSame( [ 'off', 'off', 'off' ], self::autocomplete_of_controls( $html ), 'Two radios and the select.' );
	}

	public function test_a_subscription_only_product_s_plan_select_is_not_restored_on_reload(): void {
		$this->make_plan();

		$html = ( new PlanPicker() )->render( $this->subscribable_product( WC_Product_Simple::class, false ) );

		$this->assertSame( [ 'off' ], self::autocomplete_of_controls( $html ) );
	}

	public function test_a_subscription_only_product_shows_the_label_without_radios(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product( WC_Product_Simple::class, false );

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringNotContainsString( 'type="radio"', $html );
		$this->assertMatchesRegularExpression( '#<p class="wc-subscriptions-lite-plan-picker__mode-label" data-wp-text="state.subscribeLabel">Subscribe &amp; save</p>#', $html );
	}

	public function test_a_product_sold_both_ways_shows_two_radios(): void {
		$this->make_plan();
		$product = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertSame( 2, substr_count( $html, 'type="radio"' ) );
		$this->assertStringNotContainsString( 'wc-subscriptions-lite-plan-picker__mode-label', $html );
		$this->assertStringContainsString( 'data-wp-init="callbacks.initPriceBridge"', $html );
		$this->assertStringContainsString( sprintf( 'data-wcsl-product-id="%d"', $product->get_id() ), $html, 'The script finds the product\'s price markers by its id.' );
	}

	public function test_a_variable_product_starts_with_no_plan_prices_and_the_subscribe_label(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product( WC_Product_Variable::class );

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( '&quot;plans&quot;:{}', $html );
		$this->assertMatchesRegularExpression( '#<span data-wp-text="state.subscribeLabel">Subscribe</span>#', $html );
	}

	public function test_render_paints_subscribe_only_when_one_time_is_disallowed(): void {
		$this->make_plan();
		$product = $this->subscribable_product( WC_Product_Simple::class, false );

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( 'name="_wcsl_selling_plan_id"', $html );
		$this->assertStringNotContainsString( 'wc-subscriptions-lite-plan-picker__modes', $html, 'No mode radios without a one-time option.' );
		$this->assertStringNotContainsString( "disabled='disabled'", $html, 'The plan select starts enabled.' );
		$this->assertStringNotContainsString( 'disabled="disabled"', $html );
		$this->assertDoesNotMatchRegularExpression( '/class="wc-subscriptions-lite-plan-picker__plans"[^>]*\shidden/s', $html, 'The plans block starts visible.' );
	}

	public function test_render_marks_variable_products(): void {
		$this->make_plan();
		$product = $this->subscribable_product( WC_Product_Variable::class );

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( 'wc-subscriptions-lite-plan-picker--variable', $html );
		$this->assertStringContainsString( 'data-wp-init="callbacks.initVariationBridge"', $html );
	}

	public function test_variable_product_hides_the_picker_until_a_variation_is_chosen(): void {
		$this->make_plan();
		$product = $this->subscribable_product( WC_Product_Variable::class );

		$html = ( new PlanPicker() )->render( $product );

		// The body wrapper binds its visibility to the variation-chosen state,
		// is server-painted hidden, and seeds variationChosen false; the view
		// module reveals it on show_variation. The `\s+hidden\s*>` guard
		// matches only the standalone boolean attribute, not the "hidden" inside
		// data-wp-bind--hidden.
		$this->assertStringContainsString( 'data-wp-bind--hidden="state.isPickerHidden"', $html );
		$this->assertMatchesRegularExpression(
			'/class="wc-subscriptions-lite-plan-picker__body"[^>]*?\s+hidden\s*>/s',
			$html,
			'A variable product paints the picker body hidden until a variation is chosen.'
		);
		$this->assertStringContainsString( '&quot;variationChosen&quot;:false', $html, 'Variable products start with no variation chosen.' );
	}

	public function test_simple_product_never_hides_the_picker_body(): void {
		$this->make_plan();
		$product = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		// The body wrapper exists but is not server-painted hidden, and the
		// picker seeds variationChosen true so nothing waits on a variation.
		$this->assertStringContainsString( 'wc-subscriptions-lite-plan-picker__body', $html );
		$this->assertDoesNotMatchRegularExpression(
			'/class="wc-subscriptions-lite-plan-picker__body"[^>]*?\s+hidden\s*>/s',
			$html,
			'A simple product never hides the picker body.'
		);
		$this->assertStringContainsString( '&quot;variationChosen&quot;:true', $html );
	}

	public function test_render_labels_the_plan_select_deliver_for_physical_products(): void {
		$this->make_plan();
		$product = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( 'Deliver:', $html, 'Physical products ship, so the plan cadence reads as delivery.' );
		$this->assertStringNotContainsString( 'Renew:', $html );
	}

	public function test_render_labels_the_plan_select_renew_for_virtual_products(): void {
		$this->make_plan();
		$product = $this->subscribable_product();
		$product->set_virtual( true );
		$product->save();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( 'Renew:', $html, 'Nothing ships on a virtual product - access renews.' );
		$this->assertStringNotContainsString( 'Deliver:', $html );
	}

	/**
	 * A variable parent is never virtual in WooCommerce (virtual-ness lives on
	 * the variations), so the picker reads "Deliver:" even before a variation
	 * is chosen - the label is painted once at render.
	 */
	public function test_render_labels_the_plan_select_deliver_for_variable_products_with_physical_variations(): void {
		$this->make_plan();
		$product = $this->subscribable_product( WC_Product_Variable::class );

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_regular_price( '24.00' );
		$variation->save();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( 'Deliver:', $html );
		$this->assertStringNotContainsString( 'Renew:', $html );
	}

	public function test_the_label_stays_associated_with_the_plan_select(): void {
		$this->make_plan();
		$product = $this->subscribable_product();

		$html = ( new PlanPicker() )->render( $product );

		$this->assertSame(
			1,
			preg_match( '/<label class="wc-subscriptions-lite-plan-picker__plans-label" for="([^"]+)">/', $html, $label ),
			'The label keeps an explicit for association.'
		);
		$this->assertSame( 1, preg_match( '/<select\s+id="([^"]+)"/', $html, $select ) );
		$this->assertSame( $select[1], $label[1], 'The label points at the plan select.' );
	}

	/**
	 * The default renderer routes through wc_get_template(), so a theme copy
	 * of the template still wins - the `wc_get_template` filter stands in for
	 * the theme's located file here.
	 */
	public function test_the_template_stays_theme_overridable(): void {
		$this->make_plan();
		$product = $this->subscribable_product();

		$this->override_template = get_temp_dir() . 'wcsl-plan-picker-override.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture in the temp dir.
		file_put_contents( $this->override_template, '<p>OVERRIDDEN PICKER</p>' );

		$override = $this->override_template;
		add_filter(
			'wc_get_template',
			static function ( string $located, string $template_name ) use ( $override ): string {
				return PlanPicker::TEMPLATE === $template_name ? $override : $located;
			},
			10,
			2
		);

		$html = ( new PlanPicker() )->render( $product );

		$this->assertSame( '<p>OVERRIDDEN PICKER</p>', $html );
	}

	/**
	 * End to end through the real hook table: the bootstrap-registered picker
	 * prints for the global product when WooCommerce fires the add-to-cart
	 * form hook.
	 */
	public function test_the_picker_prints_on_the_add_to_cart_hook(): void {
		$this->make_plan();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- seeding the product global the PDP hook reads; unset below.
		$GLOBALS['product'] = $this->subscribable_product();

		ob_start();
		do_action( 'woocommerce_before_add_to_cart_button' );
		$html = (string) ob_get_clean();

		unset( $GLOBALS['product'] );

		$this->assertStringContainsString( 'name="_wcsl_selling_plan_id"', $html );
	}

	/**
	 * A `[product_page]` shortcode or a Single Product block renders the picker on a page that is
	 * not the product's, after `wp_enqueue_scripts` ran: rendering enqueues the assets.
	 */
	public function test_rendering_the_picker_outside_a_product_page_enqueues_its_assets(): void {
		$this->make_plan();
		$product = $this->subscribable_product();
		$this->assertFalse( is_product() );

		( new PlanPicker() )->render( $product );

		$this->assertContains( PlanPicker::MODULE_ID, wp_script_modules()->get_queue() );
		$this->assertTrue( wp_style_is( PlanPicker::STYLE_HANDLE, 'enqueued' ) );
	}

	public function test_nothing_is_enqueued_when_the_picker_does_not_render(): void {
		$this->make_plan();
		$product = new WC_Product_Simple();
		$product->set_regular_price( '24.00' );
		$product->save();

		( new PlanPicker() )->render( $product );

		$this->assertNotContains( PlanPicker::MODULE_ID, wp_script_modules()->get_queue() );
		$this->assertFalse( wp_style_is( PlanPicker::STYLE_HANDLE, 'enqueued' ) );
	}

	public function test_render_returns_empty_and_logs_when_the_plans_cannot_be_read(): void {
		$this->make_plan();
		$product = $this->subscribable_product();
		$this->capture_log();

		$this->fail_next_query( self::plan_read() );

		$this->assertSame( '', ( new PlanPicker() )->render( $product ) );
		$this->assertTrue( $this->has_logged( 'table_that_does_not_exist' ), 'The engine message is logged.' );
	}

	public function test_server_directive_processing_keeps_the_painted_state_of_a_product_sold_both_ways(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product();

		$html = wp_interactivity_process_directives( ( new PlanPicker() )->render( $product ) );

		$this->assertMatchesRegularExpression( '#<span data-wp-text="state.subscribeLabel">Subscribe &amp; save</span>#', $html );
		$this->assertMatchesRegularExpression( '/class="wc-subscriptions-lite-plan-picker__plans"[^>]*\shidden/s', $html, 'The plans block stays hidden on the one-time option.' );
		$this->assertMatchesRegularExpression( '/<select[^>]*\sdisabled/s', $html, 'The plan select stays disabled on the one-time option.' );
	}

	public function test_server_directive_processing_keeps_the_painted_state_of_a_subscription_only_product(): void {
		$this->make_policy_plan( null );
		$product = $this->subscribable_product( WC_Product_Simple::class, false );

		$html = wp_interactivity_process_directives( ( new PlanPicker() )->render( $product ) );

		$this->assertMatchesRegularExpression( '#data-wp-text="state.subscribeLabel">Subscribe</p>#', $html );
		$this->assertDoesNotMatchRegularExpression( '/class="wc-subscriptions-lite-plan-picker__plans"[^>]*\shidden/s', $html );
		$this->assertDoesNotMatchRegularExpression( '/<select[^>]*\sdisabled/s', $html );
	}

	public function test_server_directive_processing_keeps_a_variable_product_s_picker_hidden(): void {
		$this->make_policy_plan( 'percentage', 10 );
		$product = $this->subscribable_product( WC_Product_Variable::class );

		$html = wp_interactivity_process_directives( ( new PlanPicker() )->render( $product ) );

		$this->assertMatchesRegularExpression( '/class="wc-subscriptions-lite-plan-picker__body"[^>]*\shidden/s', $html );
		$this->assertMatchesRegularExpression( '#<span data-wp-text="state.subscribeLabel">Subscribe</span>#', $html );
	}

	public function test_the_renewal_line_shows_the_merchant_s_text_with_its_placeholders_filled_in(): void {
		$this->make_plan();
		$product = $this->subscribable_product();
		$this->assertStringContainsString( 'Renews automatically. Cancel anytime.', ( new PlanPicker() )->render( $product ) );

		TermsAgreementTexts::set( TermsAgreementTexts::RENEWAL_LINE, 'It renews. <a href="https://example.com/policy">Policy</a>. [cancellation_instructions]' );
		$html = ( new PlanPicker() )->render( $product );

		$this->assertStringContainsString( 'It renews. <a href="https://example.com/policy">Policy</a>. You can cancel any time from ', $html );
		$this->assertStringNotContainsString( 'Renews automatically.', $html );
	}

	/**
	 * The plans block is hidden on the one-time option, so the line inside it is hidden too.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $allow_one_time Whether the product also sells one-time.
	 */
	public function test_the_renewal_line_sits_inside_the_plans_block( bool $allow_one_time ): void {
		$this->make_plan();

		$document = new DOMDocument();
		$document->loadHTML( ( new PlanPicker() )->render( $this->subscribable_product( WC_Product_Simple::class, $allow_one_time ) ) );
		$lines = ( new DOMXPath( $document ) )->query( '//div[@class="wc-subscriptions-lite-plan-picker__plans"]//div[@class="wc-subscriptions-lite-plan-picker__renewal-line"]' );

		$this->assertCount( 1, $lines );
	}

	/**
	 * @dataProvider provide_first_plan_lengths
	 *
	 * @param int|null $first_length  Number of payments of the first plan.
	 * @param int|null $second_length Number of payments of the second plan.
	 */
	public function test_the_fixed_length_sentence_follows_the_first_plan( ?int $first_length, ?int $second_length ): void {
		$first   = $this->make_plan( 'month', 1, $first_length );
		$second  = $this->make_plan( 'week', 1, $second_length );
		$product = $this->subscribable_product();

		$html       = ( new PlanPicker() )->render( $product );
		$fixed_plan = null !== $first_length ? $first : $second;

		$this->assertSame( [ (string) $fixed_plan->get_id() ], self::context_of( $html )['fixedLengthPlanIds'] );
		// Block themes process the directives on the server; the painted state is the same.
		foreach ( [ $html, wp_interactivity_process_directives( $html ) ] as $page ) {
			$this->assertSame( null !== $first_length, $this->is_fixed_length_sentence_shown( $page ) );
		}
	}

	/**
	 * @return array<string, array{0: int|null, 1: int|null}>
	 */
	public function provide_first_plan_lengths(): array {
		return [
			'fixed length first' => [ 12, null ],
			'open-ended first'   => [ null, 12 ],
		];
	}

	/**
	 * Whether the element with the fixed-length sentence has no `hidden` attribute of its own.
	 *
	 * @param string $html Picker HTML.
	 */
	private function is_fixed_length_sentence_shown( string $html ): bool {
		$this->assertStringContainsString( 'The subscription ends after the last payment.', $html );
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'span' ) ) {
			if ( '!state.isFixedLength' === $tags->get_attribute( 'data-wp-bind--hidden' ) ) {
				return null === $tags->get_attribute( 'hidden' );
			}
		}

		$this->fail( 'The sentence has no binding.' );
	}
}
