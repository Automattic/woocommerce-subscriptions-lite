<?php
/**
 * Integration tests for the "Subscription terms" block of the Checkout block.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Checkout\Blocks;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks\TermsAgreementBlock;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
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

	/**
	 * Create a page with a Checkout block.
	 *
	 * @param string $fields Markup of the blocks in the main column.
	 */
	private function create_checkout_page( string $fields ): int {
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
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$page_id = $this->create_checkout_page( self::get_actions_block() );

		$this->assertStringContainsString(
			self::TERMS . ' {"lock":{"remove":true,"move":false}} /-->' . self::ACTIONS,
			$this->get_editor_content( $page_id )
		);
	}

	public function test_the_block_stays_where_the_merchant_moved_it(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$page_id = $this->create_checkout_page( self::get_actions_block() . self::TERMS . ' /-->' );

		$content = $this->get_editor_content( $page_id );

		$this->assertSame( 1, substr_count( $content, self::TERMS ) );
		$this->assertGreaterThan( strpos( $content, self::ACTIONS ), strpos( $content, self::TERMS ) );
	}

	public function test_a_deleted_block_does_not_come_back(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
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

	public function test_the_block_type_has_no_lock_of_its_own(): void {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( 'woocommerce-subscriptions-lite/terms-agreement' );

		// WooCommerce puts a deleted block of a locked type back, after the order button.
		$this->assertArrayNotHasKey( 'default', $block_type->attributes['lock'] ?? [] );
		$this->assertSame( [ 'wc-subscriptions-lite-terms-agreement-block' ], $block_type->style_handles );
	}

	public function test_the_scripts_get_both_texts_as_safe_html(): void {
		update_option( 'woocommerce_subscriptions_lite_disclosure', '<strong onclick="alert(1)">Renews.</strong>' );
		$block = new TermsAgreementBlock();

		$this->assertSame(
			[
				'disclosure'         => '<strong>Renews.</strong>',
				'agreement_sentence' => 'By selecting [order_button], you expressly agree to these charges.',
			],
			$block->get_script_data()
		);
		foreach ( array_merge( $block->get_script_handles(), $block->get_editor_script_handles() ) as $handle ) {
			$this->assertTrue( wp_script_is( $handle, 'registered' ), $handle );
		}
	}
}
