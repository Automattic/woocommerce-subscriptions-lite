<?php
/**
 * TermsAgreementBlock - the "Subscription terms" block of the Checkout block.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout\Blocks;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\OrderButtonText;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementCheckboxSetting;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTextRenderer;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\TermsAgreementTexts;
use WP_Block_Type_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the disclosure, with the agreement checkbox or the agreement sentence, in the block
 * checkout, and gives the order button the merchant's text. WordPress adds the block before
 * "Actions" on pages saved without it (`blockHooks` in block.json); the editor script adds it to a
 * Checkout block added in the editor.
 */
final class TermsAgreementBlock implements IntegrationInterface {

	/**
	 * Name of the integration, and namespace of the block's data in the checkout request. The
	 * scripts repeat it.
	 */
	public const INTEGRATION_NAME = 'woocommerce-subscriptions-lite-terms-agreement';

	private const BLOCK_NAME = 'woocommerce-subscriptions-lite/terms-agreement';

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
		return self::INTEGRATION_NAME;
	}

	/**
	 * Register the block with its scripts and style.
	 */
	public function initialize(): void {
		register_block_type( Package::get_path() . '/build/blocks/terms-agreement', [ 'render_callback' => [ $this, 'render' ] ] );

		// Load both in the footer, as WooCommerce requires of scripts that use its packages. WordPress has no setting for it in block.json.
		foreach ( array_merge( $this->get_script_handles(), $this->get_editor_script_handles() ) as $handle ) {
			wp_script_add_data( $handle, 'group', 1 );
		}
	}

	/**
	 * Lock the block that WordPress adds, so the editor does not offer to delete it. The merchant can
	 * move or hide it; block.json turns "Unlock" off. The lock is no full protection: another block
	 * pasted over this one still replaces it. It is not the block type's default, because WooCommerce
	 * adds a block of a locked type itself, after the order button.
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
	 * Script handles of the storefront; none when the block is not built. WooCommerce makes them
	 * dependencies of its checkout script, and an unknown one would keep the checkout from loading.
	 *
	 * @return string[]
	 */
	public function get_script_handles(): array {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		return null === $block_type ? [] : $block_type->view_script_handles;
	}

	/**
	 * Script handles of the editor; none when the block is not built.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles(): array {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK_NAME );

		return null === $block_type ? [] : $block_type->editor_script_handles;
	}

	/**
	 * Texts for the scripts. The order button's is plain text, empty when the button keeps the store's
	 * label. The others are safe HTML, with `[order_button]` left for the scripts; the checkbox label
	 * is empty when the setting is off.
	 *
	 * @return array<string, string>
	 */
	public function get_script_data(): array {
		return [
			'disclosure'               => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::DISCLOSURE ),
			'agreement_sentence'       => TermsAgreementTextRenderer::get_html( TermsAgreementTexts::AGREEMENT_SENTENCE ),
			'agreement_checkbox_label' => AgreementCheckboxSetting::is_enabled() ? TermsAgreementTextRenderer::get_html( TermsAgreementTexts::AGREEMENT_CHECKBOX_LABEL ) : '',
			'order_button_text'        => OrderButtonText::get_merchant_text(),
		];
	}
}
