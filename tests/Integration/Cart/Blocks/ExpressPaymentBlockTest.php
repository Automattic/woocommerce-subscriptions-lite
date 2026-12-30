<?php
/**
 * Integration tests for hiding the express payment area of the Cart and Checkout blocks for a
 * cart with a subscription.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress's render_block_{name} hook, named after the block.

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\Blocks;

use Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\ExpressPaymentBlock;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart\FillsCart;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks\ExpressPaymentBlock
 */
final class ExpressPaymentBlockTest extends LiteIntegrationTestCase {

	use FillsCart;

	/**
	 * The express payment area as WooCommerce renders it: an empty element its script fills in,
	 * in a saved page (with the block's attributes as data) and in the fallback layout.
	 *
	 * @param string $block `cart` or `checkout`.
	 * @param bool   $saved Whether as a saved inner block, with attributes.
	 */
	private static function express_area( string $block, bool $saved = true ): string {
		return $saved
			? sprintf( '<div data-block-name="woocommerce/%1$s-express-payment-block" data-show-button-styles="false" data-button-height="48" class="wp-block-woocommerce-%1$s-express-payment-block"></div>', $block )
			: sprintf( '<div data-block-name="woocommerce/%1$s-express-payment-block" class="wp-block-woocommerce-%1$s-express-payment-block"></div>', $block );
	}

	/**
	 * A rendered Cart or Checkout block, with the express area between two other inner blocks.
	 *
	 * @param string $block `cart` or `checkout`.
	 * @param bool   $saved Whether the express area is a saved inner block.
	 */
	private static function rendered_block( string $block, bool $saved = true ): string {
		return sprintf(
			'<div class="wp-block-woocommerce-%1$s"><div data-block-name="woocommerce/%1$s-fields-block">%2$s<div data-block-name="woocommerce/%1$s-contact-information-block" class="x">Email</div></div></div>',
			$block,
			self::express_area( $block, $saved )
		);
	}

	/**
	 * @testWith ["cart", true]
	 *           ["cart", false]
	 *           ["checkout", true]
	 *           ["checkout", false]
	 *
	 * @param string $block The block.
	 * @param bool   $saved Whether the express area is a saved inner block.
	 */
	public function test_the_express_area_is_left_out_for_a_cart_with_a_subscription( string $block, bool $saved ): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$html = apply_filters( 'render_block_woocommerce/' . $block, self::rendered_block( $block, $saved ), [] );

		$this->assertStringNotContainsString( 'express-payment-block', $html );
		$this->assertStringContainsString( 'contact-information-block" class="x">Email</div>', $html, 'The rest of the block is untouched.' );
	}

	/**
	 * @testWith ["cart"]
	 *           ["checkout"]
	 *
	 * @param string $block The block.
	 */
	public function test_the_express_area_stays_for_a_one_time_cart( string $block ): void {
		$this->make_plan();
		$this->add_new_product_to_cart( null );

		$this->assertSame( self::rendered_block( $block ), apply_filters( 'render_block_woocommerce/' . $block, self::rendered_block( $block ), [] ) );
	}

	public function test_a_gateway_that_draws_the_agreement_itself_can_keep_the_area(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		$seen = [];
		add_filter(
			'woocommerce_subscriptions_lite_hide_express_payment_block',
			static function ( $hide, $cart ) use ( &$seen ) {
				$seen[] = [ $hide, $cart ];
				return false;
			},
			10,
			2
		);

		$html = apply_filters( 'render_block_woocommerce/checkout', self::rendered_block( 'checkout' ), [] );

		$this->assertSame( self::rendered_block( 'checkout' ), $html );
		$this->assertSame( [ [ true, WC()->cart ] ], $seen );
		$this->assertFalse( ExpressPaymentBlock::is_hidden_for( WC()->cart ) );
	}

	public function test_an_area_the_merchant_gave_a_class_is_left_out_too(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		$area = '<div data-block-name="woocommerce/checkout-express-payment-block" class="wp-block-woocommerce-checkout-express-payment-block my-class"></div>';

		$html = apply_filters( 'render_block_woocommerce/checkout', '<div>' . $area . '<p>after</p></div>', [] );

		$this->assertSame( '<div><p>after</p></div>', $html );
	}

	public function test_a_rendered_block_that_is_not_a_string_is_left_alone(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$this->assertNull( ( new ExpressPaymentBlock() )->remove_express_payment_area( null ) );
	}
}
