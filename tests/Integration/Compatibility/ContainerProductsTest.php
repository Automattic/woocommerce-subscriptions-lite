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
	 * @testWith ["order_again_bundled_by"]
	 *           ["order_again_composite_parent"]
	 *           ["order_again_mnm_container"]
	 *
	 * @param string $key Cart item data key a container plugin sets on a child while ordering again.
	 */
	public function test_an_order_again_key_alone_does_not_make_a_child( string $key ): void {
		$this->assertTrue( ContainerProducts::has_order_again_child_key( [ $key => 'x' ] ) );
		$this->assertFalse( ContainerProducts::is_child_cart_item( [ $key => 'x' ] ) );
	}

	public function test_an_ordinary_line_is_not_a_child(): void {
		$this->assertFalse( ContainerProducts::has_order_again_child_key( [ 'product_id' => 1 ] ) );
		$this->assertFalse( ContainerProducts::is_child_cart_item( [ 'product_id' => 1 ] ) );
	}
}
