<?php
/**
 * Actions meta box - Renew now / Cancel / Back.
 *
 * The side-column actions box. The status-gated state changes (Renew now, Cancel) are
 * self-contained POST forms (see {@see PageController::action_form()}) so no nonce rides
 * in a URL, and the back-to-list navigation lives here rather than the page title. Every
 * control renders as a link, stacked one per line.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes;

use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cancellation;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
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
		\Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionControls::render( $contract, true );
		echo '<p><a href="' . esc_url( PageController::page_url() ) . '">Back to subscriptions</a></p>';
	}
}
