<?php
/**
 * Cart/Checkout Blocks integration - enqueues the checkout-filters script.
 *
 * A WooCommerce Blocks `IntegrationInterface` so the script loads only with the
 * Cart and Checkout blocks (not on every front-end page). The script registers
 * `registerCheckoutFilters` that read {@see StoreApiExtension}'s per-item and
 * cart-level data to append the billing cadence to the price and relabel the
 * order total "Total due today", and one that puts the merchant's text on the
 * order button.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart\Blocks;

use WC_Cart;
use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use Automattic\WooCommerce\SubscriptionsLite\Cart\CartItemPlan;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the checkout-filters bundle with the Cart and Checkout blocks.
 */
final class Integration implements IntegrationInterface {

	private const SCRIPT_HANDLE = 'woocommerce-subscriptions-lite-checkout-filters';

	/**
	 * Register the integration with the Cart and Checkout block registries.
	 */
	public static function register(): void {
		$add = static function ( $registry ): void {
			$registry->register( new self() );
		};
		add_action( 'woocommerce_blocks_cart_block_registration', $add );
		add_action( 'woocommerce_blocks_checkout_block_registration', $add );
	}

	/**
	 * Integration name.
	 */
	public function get_name(): string {
		return Package::EXTENSION_SLUG;
	}

	/**
	 * Register the checkout-filters script from the build output, and its stylesheet for pages
	 * with one of the blocks.
	 */
	public function initialize(): void {
		$asset = Package::get_build_asset( 'scripts/checkout-filters' );

		wp_register_script(
			self::SCRIPT_HANDLE,
			Package::get_url() . '/build/scripts/checkout-filters.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations(
			self::SCRIPT_HANDLE,
			'woocommerce-subscriptions-lite',
			Package::get_path() . '/languages'
		);

		foreach ( [ 'woocommerce/cart', 'woocommerce/checkout' ] as $block_name ) {
			wp_enqueue_block_style(
				$block_name,
				[
					'handle' => self::SCRIPT_HANDLE,
					'src'    => Package::get_url() . '/build/scripts/style-checkout-filters.css',
					'ver'    => $asset['version'],
				]
			);
		}
	}

	/**
	 * Front-end script handles the blocks should load.
	 *
	 * @return string[]
	 */
	public function get_script_handles(): array {
		return [ self::SCRIPT_HANDLE ];
	}

	/**
	 * Editor script handles (none - this is a storefront-only integration).
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles(): array {
		return [];
	}

	/**
	 * Data passed to the script: the merchant's text for the order button, empty when the button
	 * keeps the store's label. The other data rides the Store API extension.
	 *
	 * @return array<string, mixed>
	 */
	public function get_script_data(): array {
		$cart             = WC()->cart;
		$has_subscription = $cart instanceof WC_Cart && CartItemPlan::has_item_with_plan( $cart );

		return [ 'order_button_text' => $has_subscription ? TermsAgreementTexts::get( TermsAgreementTexts::ORDER_BUTTON_TEXT ) : '' ];
	}
}
