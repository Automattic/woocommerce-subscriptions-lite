<?php
/**
 * OrderReceived - the subscription summary beneath the order details table.
 *
 * On `woocommerce_order_details_after_order_table` (the same hook WooCommerce
 * Subscriptions uses) it renders a "Related subscriptions" table directly below
 * the order details table on the order-received (thank-you) and My Account
 * view-order pages, resolving the contract created from the order (by origin order)
 * through the engine's public facade. The table reuses WooCommerce's My Account orders-table markup and
 * classes, so it inherits the active theme's order-table styling. When a
 * subscription was intended but not created (see {@see ContractCreationHandler}),
 * it prints a warning notice instead.
 *
 * The classic order details template and the block Order Confirmation page (its
 * Totals block) both fire this hook, so the table or the notice shows on the
 * thank-you page either way, and on the My Account view-order page. The
 * subscription is always available in the customer portal.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Checkout
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Checkout;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\CustomerVisibility;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\Endpoints;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\Formatter;
use RuntimeException;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Render the order's subscription (or a deferral warning) below the order table.
 *
 * Reads the contract, with its saved terms, through the engine facade; covered by
 * integration tests that render a real order end to end.
 */
final class OrderReceived {

	/**
	 * Wire the order-details hook. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_details_after_order_table', [ new self(), 'render' ], 10, 1 );
	}

	/**
	 * Print the subscription table, or the deferral warning, for an order. When the subscription
	 * cannot be read, it prints nothing and logs the failure; terms it cannot read leave the
	 * cadence out.
	 *
	 * @param mixed $order A `WC_Order` (as the hook passes) or an order id.
	 */
	public function render( $order ): void {
		$order = $order instanceof WC_Order ? $order : wc_get_order( (int) $order );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		try {
			$contracts = $this->find_contracts( $order );
		} catch ( RuntimeException $e ) {
			wc_get_logger()->error(
				sprintf( 'OrderReceived: failed to read the subscription of order %d: %s', $order->get_id(), $e->getMessage() ),
				[
					'source'   => Package::EXTENSION_SLUG,
					'order_id' => $order->get_id(),
				]
			);
			return;
		}

		if ( $contracts ) {
			foreach ( $contracts as $contract ) {
				$this->render_table( $contract );
			}
			echo '<p>' . wp_kses_post( Agreement::wording( 'cancellation_instructions' ) ) . '</p>';
			return;
		}

		if ( '' !== (string) $order->get_meta( ContractCreationHandler::CREATION_DEFERRED_META ) ) {
			printf(
				'<p class="woocommerce-info wc-subscriptions-lite-order-notice">%s</p>',
				esc_html__( 'This order includes a subscription that could not be set up automatically. Please contact the store and we will get it sorted.', 'woocommerce-subscriptions-lite' )
			);
		}
	}

	/**
	 * The Lite-owned, non-draft contract created from `$order` and owned by the order's
	 * customer, or null: a contract of another extension is skipped.
	 *
	 * @param WC_Order $order The order.
	 */
	private function find_contracts( WC_Order $order ): array {
		$matches = [];
		$customer_id = $order->get_customer_id();
		if ( $customer_id <= 0 ) {
			return [];
		}

		$contracts = Contracts::find_by_origin_order( $order->get_id() );
		foreach ( Contracts::find_cycles_by_order( $order->get_id() ) as $cycle ) {
			$contract = Contracts::get( $cycle->get_contract_id() );
			if ( $contract ) {
				$contracts[] = $contract;
			}
		}
		foreach ( $contracts as $contract ) {
			if ( $customer_id === $contract->get_customer_id() && CustomerVisibility::is_visible( $contract ) ) {
				$matches[ $contract->get_id() ] = $contract;
			}
		}

		return $matches;
	}

	/**
	 * Print the "Related subscriptions" table for a created contract.
	 *
	 * Mirrors WooCommerce's My Account orders-table markup so the theme styles it
	 * identically to the order details table above it.
	 *
	 * @param ContractView $contract The created contract.
	 */
	private function render_table( ContractView $contract ): void {
		$contract_id  = $contract->get_id();
		$status       = $contract->get_status();
		$url          = ( new Endpoints() )->detail_url( $contract_id );
		$cadence      = $this->get_cadence( $contract );
		$amount       = wc_price( (float) $contract->get_billing_total(), [ 'currency' => (string) ( $contract->get_currency() ?? '' ) ] );
		$next_gmt     = $contract->get_next_payment_gmt();
		$next_ts      = null !== $next_gmt ? strtotime( $next_gmt . ' UTC' ) : false;
		$next_out     = false !== $next_ts ? wp_date( wc_date_format(), $next_ts ) : '';
		$button_class = wc_wp_theme_get_element_class_name( 'button' );
		$button_class = $button_class ? ' ' . $button_class : '';
		/* translators: %s: subscription number. */
		$view_label = sprintf( __( 'View subscription %s', 'woocommerce-subscriptions-lite' ), $contract_id );
		?>
		<header>
			<h2><?php esc_html_e( 'Related subscriptions', 'woocommerce-subscriptions-lite' ); ?></h2>
		</header>
		<table class="shop_table shop_table_responsive my_account_orders woocommerce-orders-table woocommerce-orders-table--subscriptions wc-subscriptions-lite-order-subscriptions">
			<thead>
				<tr>
					<th class="subscription-id order-number woocommerce-orders-table__header woocommerce-orders-table__header-order-number"><span class="nobr"><?php esc_html_e( 'Subscription', 'woocommerce-subscriptions-lite' ); ?></span></th>
					<th class="subscription-status order-status woocommerce-orders-table__header woocommerce-orders-table__header-order-status"><span class="nobr"><?php echo esc_html_x( 'Status', 'table heading', 'woocommerce-subscriptions-lite' ); ?></span></th>
					<th class="subscription-next-payment order-date woocommerce-orders-table__header woocommerce-orders-table__header-order-date"><span class="nobr"><?php echo esc_html_x( 'Next payment', 'table heading', 'woocommerce-subscriptions-lite' ); ?></span></th>
					<th class="subscription-total order-total woocommerce-orders-table__header woocommerce-orders-table__header-order-total"><span class="nobr"><?php echo esc_html_x( 'Total', 'table heading', 'woocommerce-subscriptions-lite' ); ?></span></th>
					<th class="subscription-actions order-actions woocommerce-orders-table__header woocommerce-orders-table__header-order-actions">&nbsp;</th>
				</tr>
			</thead>
			<tbody>
				<tr class="order woocommerce-orders-table__row woocommerce-orders-table__row--status-<?php echo esc_attr( $status ); ?>">
					<td class="subscription-id order-number woocommerce-orders-table__cell woocommerce-orders-table__cell-order-number" data-title="<?php esc_attr_e( 'Subscription', 'woocommerce-subscriptions-lite' ); ?>">
						<a href="<?php echo esc_url( $url ); ?>" aria-label="<?php echo esc_attr( $view_label ); ?>">
							<?php echo esc_html( sprintf( '#%d', $contract_id ) ); ?>
						</a>
					</td>
					<td class="subscription-status order-status woocommerce-orders-table__cell woocommerce-orders-table__cell-order-status" style="white-space:nowrap;" data-title="<?php echo esc_attr_x( 'Status', 'table heading', 'woocommerce-subscriptions-lite' ); ?>">
						<?php echo esc_html( $this->status_label( $status ) ); ?>
					</td>
					<td class="subscription-next-payment order-date woocommerce-orders-table__cell woocommerce-orders-table__cell-order-date" data-title="<?php echo esc_attr_x( 'Next payment', 'table heading', 'woocommerce-subscriptions-lite' ); ?>">
						<?php echo esc_html( '' !== $next_out ? $next_out : '-' ); ?>
					</td>
					<td class="subscription-total order-total woocommerce-orders-table__cell woocommerce-orders-table__cell-order-total" data-title="<?php echo esc_attr_x( 'Total', 'table heading', 'woocommerce-subscriptions-lite' ); ?>">
						<?php
						echo wp_kses_post( $amount );
						if ( '' !== $cadence ) {
							echo ' ' . esc_html( $cadence );
						}
						?>
					</td>
					<td class="subscription-actions order-actions woocommerce-orders-table__cell woocommerce-orders-table__cell-order-actions">
						<a href="<?php echo esc_url( $url ); ?>" class="woocommerce-button button view wc-subscriptions-lite-manage-subscription<?php echo esc_attr( $button_class ); ?>" aria-label="<?php echo esc_attr( $view_label ); ?>">
							<?php echo esc_html_x( 'View', 'view a subscription', 'woocommerce-subscriptions-lite' ); ?>
						</a>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The price cadence suffix (`/ month`) of the contract's saved terms, or '' when it has no
	 * usable ones. Reads the shared wording off {@see Formatter} so the checkout summary matches
	 * the cart and portal without reaching into another surface's formatter.
	 *
	 * @param ContractView $contract The contract.
	 */
	private function get_cadence( ContractView $contract ): string {
		$terms = ContractTerms::get_saved_billing_terms_for( $contract );

		if ( ! $terms ) {
			return '';
		}
		$cadence = Formatter::price_cadence( $terms->get_period(), $terms->get_interval() );
		if ( $terms->get_max_cycles() ) {
			$cadence .= ' ' . sprintf( _n( 'for %d payment', 'for %d payments', $terms->get_max_cycles(), 'woocommerce-subscriptions-lite' ), $terms->get_max_cycles() );
		}
		return $cadence;
	}

	/**
	 * Human-readable label for a contract status (e.g. "active" -> "Active").
	 *
	 * @param string $status The engine status slug.
	 */
	private function status_label( string $status ): string {
		return ucwords( str_replace( [ '-', '_' ], ' ', $status ) );
	}
}
