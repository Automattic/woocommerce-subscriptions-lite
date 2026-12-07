<?php
/**
 * Integration tests for the container plugins' cart lines.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Compatibility;

use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts
 */
final class ContainerProductsTest extends LiteIntegrationTestCase {

	/**
	 * @testWith ["bundled_by"]
	 *           ["order_again_bundled_by"]
	 *           ["is_order_again_bundled"]
	 *           ["composite_parent"]
	 *           ["order_again_composite_parent"]
	 *           ["is_order_again_composited"]
	 *           ["mnm_container"]
	 *           ["order_again_mnm_container"]
	 *           ["is_order_again_mnm_item"]
	 *
	 * @param string $key Cart item data key a container plugin sets on a child.
	 */
	public function test_a_key_alone_looks_like_a_child_but_is_not_one( string $key ): void {
		$this->assertTrue( ContainerProducts::maybe_is_child_cart_item( [ $key => 'x' ] ) );
		$this->assertFalse( ContainerProducts::is_child_cart_item( [ $key => 'x' ] ) );
	}

	public function test_an_ordinary_line_is_not_a_child(): void {
		$this->assertFalse( ContainerProducts::maybe_is_child_cart_item( [ 'product_id' => 1 ] ) );
		$this->assertFalse( ContainerProducts::is_child_cart_item( [ 'product_id' => 1 ] ) );
	}
}
