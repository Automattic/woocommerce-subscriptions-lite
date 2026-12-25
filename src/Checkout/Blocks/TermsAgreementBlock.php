<?php
/**
 * TermsAgreementBlock - the "Subscription terms" block of the Checkout block.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the disclosure and the agreement sentence in the block checkout. WordPress adds the block
 * before "Actions" on pages saved without it (`blockHooks` in block.json); the editor script adds
 * it to a Checkout block added in the editor.
 */
final class TermsAgreementBlock implements IntegrationInterface {

	private const BLOCK_NAME = 'woocommerce-subscriptions-lite/terms-agreement';

	private const SCRIPT_HANDLE = 'wc-subscriptions-lite-terms-agreement-block';

	private const EDITOR_SCRIPT_HANDLE = 'wc-subscriptions-lite-terms-agreement-block-editor';

	/**
	 * Register the integration with the Checkout block.
	 */
	public static function register(): void {
		$instance = new self();

		add_action(
			'woocommerce_blocks_checkout_block_registration',
			static function ( $registry ) use ( $instance ): void {
				$registry->register( $instance );
			}
		);
		add_filter( 'hooked_block_' . self::BLOCK_NAME, [ $instance, 'add_lock' ] );
	}

	/**
	 * Integration name. The scripts read the data under it.
	 */
	public function get_name(): string {
		return 'woocommerce-subscriptions-lite-terms-agreement';
	}

	/**
	 * Register the block with its script and style. The editor's script is registered only on the
	 * screens with a block editor.
	 */
	public function initialize(): void {
		self::register_script( self::SCRIPT_HANDLE, 'terms-agreement-block' );
		add_action( 'enqueue_block_editor_assets', [ $this, 'register_editor_script' ] );

		wp_register_style(
			self::SCRIPT_HANDLE,
			Package::get_url() . '/build/scripts/style-terms-agreement-block.css',
			[],
			Package::get_build_asset( 'scripts/terms-agreement-block' )['version']
		);
		wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );

		register_block_type(
			Package::get_path() . '/src/blocks/terms-agreement',
			[
				'render_callback' => [ $this, 'render' ],
				'style_handles'   => [ self::SCRIPT_HANDLE ],
			]
		);
	}

	/**
	 * Lock the block that WordPress adds, so it cannot be deleted. The merchant can move or hide it;
	 * block.json turns "Unlock" off. The lock is not the block type's default: WooCommerce adds a
	 * block of a locked type itself, after the order button.
	 *
	 * The argument is untyped and checked here, because a filter guarantees no types.
	 *
	 * @param mixed $hooked_block Parsed block, or null when another callback removed it.
	 * @return mixed
	 */
	public function add_lock( $hooked_block ) {
		if ( ! is_array( $hooked_block ) ) {
			return $hooked_block;
		}

		$hooked_block['attrs']['lock'] = [
			'remove' => true,
			'move'   => false,
		];

		return $hooked_block;
	}

	/**
	 * Get the element that the checkout script fills in.
	 */
	public function render(): string {
		return '<div ' . get_block_wrapper_attributes() . '></div>';
	}

	/**
	 * Script handles of the storefront.
	 *
	 * @return string[]
	 */
	public function get_script_handles(): array {
		return [ self::SCRIPT_HANDLE ];
	}

	/**
	 * Script handles of the editor.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles(): array {
		return [ self::EDITOR_SCRIPT_HANDLE ];
	}

	/**
	 * Texts for both scripts, as safe HTML. `[order_button]` is left for the scripts.
	 *
	 * @return array<string, string>
	 */
	public function get_script_data(): array {
		return [
			'disclosure'         => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::DISCLOSURE ),
			'agreement_sentence' => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::AGREEMENT_SENTENCE ),
		];
	}

	/**
	 * Register the editor's script.
	 */
	public function register_editor_script(): void {
		self::register_script( self::EDITOR_SCRIPT_HANDLE, 'terms-agreement-block-editor' );
	}

	/**
	 * Register a script from the build output.
	 *
	 * @param string $handle Script handle.
	 * @param string $name   Name of the script in the build.
	 */
	private static function register_script( string $handle, string $name ): void {
		$asset = Package::get_build_asset( 'scripts/' . $name );

		wp_register_script( $handle, Package::get_url() . "/build/scripts/{$name}.js", $asset['dependencies'], $asset['version'], true );
	}
}
