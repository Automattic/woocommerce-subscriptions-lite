<?php
/**
 * Integration tests for the "Subscription terms" block of the Checkout block.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout\Blocks;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks\TermsAgreementBlock;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementCheckboxSetting;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use WP_Block_Type_Registry;
use WP_REST_Request;

/**
 * The block is the one that Bootstrap registers with WooCommerce's Checkout block.
 *
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks\TermsAgreementBlock
 */
final class TermsAgreementBlockTest extends LiteIntegrationTestCase {

	private const TERMS = '<!-- wp:woocommerce-subscriptions-lite/terms-agreement';

	private const ACTIONS = '<!-- wp:woocommerce/checkout-actions-block';

	private const BLOCK_NAME = 'woocommerce-subscriptions-lite/terms-agreement';

	/**
	 * Create a page with a Checkout block, as an administrator: only they can load it in the editor.
	 *
	 * @param string $fields Markup of the blocks in the main column.
	 */
	private function create_checkout_page( string $fields ): int {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		return self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"><!-- wp:woocommerce/checkout-fields-block --><div class="wp-block-woocommerce-checkout-fields-block">'
					. $fields
					. '</div><!-- /wp:woocommerce/checkout-fields-block --></div><!-- /wp:woocommerce/checkout -->',
			]
		);
	}

	/**
	 * Get the markup of an "Actions" block.
	 *
	 * @param string $attributes Attributes as JSON.
	 */
	private static function get_actions_block( string $attributes = '' ): string {
		return self::ACTIONS . ' ' . $attributes . ' --><div class="wp-block-woocommerce-checkout-actions-block"></div><!-- /wp:woocommerce/checkout-actions-block -->';
	}

	/**
	 * Get the content of a page as the editor loads it.
	 *
	 * @param int $page_id Page.
	 */
	private function get_editor_content( int $page_id ): string {
		$request = new WP_REST_Request( 'GET', '/wp/v2/pages/' . $page_id );
		$request->set_param( 'context', 'edit' );

		return rest_do_request( $request )->get_data()['content']['raw'];
	}

	/**
	 * Save the content of a page as the editor does.
	 *
	 * @param int    $page_id Page.
	 * @param string $content Content.
	 */
	private function save_editor_content( int $page_id, string $content ): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $page_id );
		$request->set_param( 'content', $content );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_a_page_saved_without_the_block_gets_it_locked_before_actions(): void {
		$page_id = $this->create_checkout_page( self::get_actions_block() );

		$this->assertStringContainsString(
			self::TERMS . ' {"lock":{"remove":true,"move":false}} /-->' . self::ACTIONS,
			$this->get_editor_content( $page_id )
		);
	}

	public function test_the_block_stays_where_the_merchant_moved_it(): void {
		$page_id = $this->create_checkout_page( self::get_actions_block() . self::TERMS . ' /-->' );

		$content = $this->get_editor_content( $page_id );

		$this->assertSame( 1, substr_count( $content, self::TERMS ) );
		$this->assertGreaterThan( strpos( $content, self::ACTIONS ), strpos( $content, self::TERMS ) );
	}

	public function test_a_deleted_block_does_not_come_back(): void {
		$page_id = $this->create_checkout_page( self::get_actions_block() );
		$content = $this->get_editor_content( $page_id );

		$this->save_editor_content( $page_id, (string) preg_replace( '~<!-- wp:woocommerce-subscriptions-lite/terms-agreement .*?/-->~', '', $content ) );

		$this->assertStringNotContainsString( self::TERMS, $this->get_editor_content( $page_id ) );
		// The record that the editor script reads.
		$this->assertStringContainsString( '"ignoredHookedBlocks":["woocommerce-subscriptions-lite/terms-agreement"]', str_replace( '\/', '/', $this->get_editor_content( $page_id ) ) );
	}

	public function test_the_storefront_has_an_element_for_the_checkout_script(): void {
		$html = do_blocks( self::TERMS . ' /-->' );

		$this->assertMatchesRegularExpression( '~^<div [^>]*class="wp-block-woocommerce-subscriptions-lite-terms-agreement"[^>]*></div>$~', $html );
		$this->assertStringContainsString( 'data-block-name="woocommerce-subscriptions-lite/terms-agreement"', $html );
	}

	public function test_a_block_that_another_callback_removed_stays_removed(): void {
		$this->assertNull( ( new TermsAgreementBlock() )->add_lock( null ) );
	}

	public function test_the_merchant_cannot_unlock_the_block(): void {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		$this->assertFalse( $block_type->supports['lock'] );
		// WooCommerce adds a block of a locked type itself, after the order button.
		$this->assertArrayNotHasKey( 'default', $block_type->attributes['lock'] ?? [] );
	}

	public function test_the_scripts_get_the_texts_as_safe_html_and_no_checkbox_label_with_the_setting_off(): void {
		update_option( 'woocommerce_subscriptions_lite_disclosure', '<strong onclick="alert(1)">Renews.</strong>' );
		$block = new TermsAgreementBlock();

		$this->assertSame(
			[
				'disclosure'               => '<strong>Renews.</strong>',
				'agreement_sentence'       => 'By selecting [order_button], you expressly agree to these charges.',
				'agreement_checkbox_label' => '',
				'order_button_text'        => '',
			],
			$block->get_script_data()
		);
	}

	public function test_the_scripts_get_the_checkbox_label_with_the_setting_on(): void {
		AgreementCheckboxSetting::set_enabled( true );
		update_option( 'woocommerce_subscriptions_lite_disclosure', 'Renews.' );
		update_option( 'woocommerce_subscriptions_lite_agreement_checkbox_label', '<strong onclick="alert(1)">I agree</strong>: [order_button].' );

		$this->assertSame(
			[
				'disclosure'               => 'Renews.',
				'agreement_sentence'       => 'By selecting [order_button], you expressly agree to these charges.',
				'agreement_checkbox_label' => '<strong>I agree</strong>: [order_button].',
				'order_button_text'        => '',
			],
			( new TermsAgreementBlock() )->get_script_data()
		);
	}

	public function test_the_checkout_and_the_editor_get_the_files_that_block_json_names(): void {
		$block      = new TermsAgreementBlock();
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		// The scripts read their data from the setting "<name>_data".
		$this->assertSame( 'woocommerce-subscriptions-lite-terms-agreement', $block->get_name() );
		$this->assertCount( 1, $block->get_script_handles() );
		$this->assertStringEndsWith( '/terms-agreement/frontend.js', wp_scripts()->registered[ $block->get_script_handles()[0] ]->src );
		$this->assertCount( 1, $block->get_editor_script_handles() );
		$this->assertStringEndsWith( '/terms-agreement/index.js', wp_scripts()->registered[ $block->get_editor_script_handles()[0] ]->src );
		$this->assertCount( 1, $block_type->style_handles );
		$this->assertTrue( wp_style_is( $block_type->style_handles[0], 'registered' ) );
	}

	public function test_a_missing_build_gives_the_checkout_no_unknown_script(): void {
		$registry   = WP_Block_Type_Registry::get_instance();
		$block_type = $registry->unregister( self::BLOCK_NAME );
		$block      = new TermsAgreementBlock();

		$handles = array_merge( $block->get_script_handles(), $block->get_editor_script_handles() );
		$registry->register( $block_type );

		$this->assertSame( [], $handles );
	}

	public function test_an_update_changes_the_url_of_the_style(): void {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		$metadata = wp_json_file_decode( Package::get_path() . '/build/blocks/terms-agreement/block.json', [ 'associative' => true ] );

		$this->assertSame( Package::get_version(), $metadata['version'] ?? null, 'Raise the version in block.json with the plugin.' );
		$this->assertNotEmpty( wp_styles()->registered[ $block_type->style_handles[0] ]->ver );
	}

	public function test_the_scripts_load_after_the_scripts_and_data_of_woocommerce(): void {
		$block               = new TermsAgreementBlock();
		[ $checkout_script ] = $block->get_script_handles();
		[ $editor_script ]   = $block->get_editor_script_handles();

		$this->assertContains( 'wc-blocks-checkout', wp_scripts()->registered[ $checkout_script ]->deps );
		$this->assertContains( 'wc-settings', wp_scripts()->registered[ $checkout_script ]->deps );
		$this->assertContains( 'wc-settings', wp_scripts()->registered[ $editor_script ]->deps );
		foreach ( [ $checkout_script, $editor_script ] as $handle ) {
			$dependencies = wp_scripts()->registered[ $handle ]->deps;
			$this->assertContains( 'wc-blocks-components', $dependencies );
			foreach ( $dependencies as $dependency ) {
				$this->assertTrue( wp_script_is( $dependency, 'registered' ), "$dependency is registered; an unknown one keeps the checkout from loading." );
			}
		}
		// In the footer. For a script in the header, WooCommerce logs a warning on every page.
		$this->assertSame( 1, wp_scripts()->get_data( $checkout_script, 'group' ) );
		$this->assertSame( 1, wp_scripts()->get_data( $editor_script, 'group' ) );
	}
}
