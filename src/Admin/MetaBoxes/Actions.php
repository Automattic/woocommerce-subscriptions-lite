<?php
/**
 * Actions meta box - Renew now / Suspend / Cancel / Back.
 *
 * The side-column actions box. The status-gated state changes (Renew now, Suspend, Cancel)
 * are self-contained POST forms (see {@see PageController}) so no nonce rides in a URL,
 * and the back-to-list navigation lives here rather than the page title. Every control
 * renders as a link, stacked one per line.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes;

use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;

defined( 'ABSPATH' ) || exit;

/**
 * "Actions" meta box.
 */
final class Actions {

	/**
	 * Render the box body.
	 *
	 * @param ContractView $contract The contract being viewed.
	 */
	public static function output( ContractView $contract ): void {
		// Back-to-list navigation lives in this box, not in the page title.
		$items = [
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( PageController::page_url() ),
				esc_html__( 'Back to subscriptions', 'woocommerce-subscriptions-lite' )
			),
		];

		$forms = [
			PageController::get_renewal_form( $contract ),
			PageController::get_suspend_form( $contract ),
			PageController::get_cancel_form( $contract ),
		];
		// A form is '' when its action is not offered.
		$items = array_merge( $items, array_filter( $forms ) );

		$list = '';

		foreach ( $items as $item ) {
			$list .= '<li>' . $item . '</li>';
		}

		// The forms and the back link escape their dynamic parts at source.
		echo '<ul class="wc-subs-lite-detail-actions">' . $list . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped form + link markup.
	}
}
