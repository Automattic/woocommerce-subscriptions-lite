<?php
/**
 * AgreementRecordDetails - the record of what the customer agreed to, opened from its history entry.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes;

use Automattic\WooCommerce\SubscriptionsLite\Admin\Formatting;
use Automattic\WooCommerce\SubscriptionsLite\Admin\OrderLinks;
use Automattic\WooCommerce\SubscriptionsLite\TermsAgreement\AgreementRecord;

defined( 'ABSPATH' ) || exit;

/**
 * Renders an agreement entry's record under its row in the History box: the facts of the
 * agreement, then the terms as the customer saw them. Read-only: the record cannot be edited or
 * deleted here.
 */
final class AgreementRecordDetails {

	/**
	 * Render the record held in an `agreement` entry's payload.
	 *
	 * @param array<int|string, mixed> $payload The entry's payload.
	 */
	public static function output( array $payload ): void {
		// The actor is the entry's, not the record's.
		unset( $payload['actor'] );
		$record = AgreementRecord::from_payload( $payload );
		if ( null === $record ) {
			$message = AgreementRecord::is_newer_version( $payload )
				? __( 'This record was saved by a newer version of the plugin and cannot be shown by this one.', 'woocommerce-subscriptions-lite' )
				: __( 'This record could not be read.', 'woocommerce-subscriptions-lite' );
			echo '<p class="wc-subs-lite-agreement-record-unreadable">' . esc_html( $message ) . '</p>';
			return;
		}

		$summary = $record->get_summary();
		$texts   = $record->get_texts();
		$facts   = [
			[ __( 'Agreed on', 'woocommerce-subscriptions-lite' ), esc_html( Formatting::date_time( $record->get_agreed_at_gmt() ) ) ],
			[ __( 'Page', 'woocommerce-subscriptions-lite' ), esc_html( self::get_page_label( $record->get_page() ) ) ],
			[ __( 'Order', 'woocommerce-subscriptions-lite' ), self::get_order_html( $record->get_order_id() ) ],
			[ __( 'Agreed by', 'woocommerce-subscriptions-lite' ), esc_html( self::get_agreed_by_label( $record->get_agreed_by() ) ) ],
			[ __( 'Tick box', 'woocommerce-subscriptions-lite' ), esc_html( self::get_tick_box_label( $record->get_tick_box() ) ) ],
			[ __( 'Recurring total shown', 'woocommerce-subscriptions-lite' ), esc_html( $summary['shown']['recurring_total'] ) ],
			[ __( 'First renewal shown', 'woocommerce-subscriptions-lite' ), esc_html( $summary['shown']['first_renewal_date'] ) ],
		];
		if ( '' !== $summary['shown']['length'] ) {
			$facts[] = [ __( 'Length shown', 'woocommerce-subscriptions-lite' ), esc_html( $summary['shown']['length'] ) ];
		}
		?>
		<details class="wc-subs-lite-agreement-record">
			<summary><?php esc_html_e( 'View the terms as the customer saw them', 'woocommerce-subscriptions-lite' ); ?></summary>
			<dl class="wc-subs-lite-agreement-record-facts">
				<?php foreach ( $facts as $fact ) : ?>
					<dt><?php echo esc_html( $fact[0] ); ?></dt>
					<dd><?php echo wp_kses_post( $fact[1] ); ?></dd>
				<?php endforeach; ?>
			</dl>
			<div class="wc-subs-lite-agreement-record-texts">
				<p><?php echo wp_kses_post( $texts['disclosure'] ); ?></p>
				<p><?php echo wp_kses_post( $texts['agreement_sentence'] ); ?></p>
			</div>
		</details>
		<?php
	}

	/**
	 * The page's label.
	 *
	 * @param string $page One of the {@see AgreementRecord} `PAGE_*` constants.
	 */
	private static function get_page_label( string $page ): string {
		return AgreementRecord::PAGE_CHECKOUT === $page ? __( 'Checkout', 'woocommerce-subscriptions-lite' ) : $page;
	}

	/**
	 * The order as a link to its edit screen, or the placeholder without one.
	 *
	 * @param int|null $order_id Order id.
	 */
	private static function get_order_html( ?int $order_id ): string {
		if ( null === $order_id ) {
			return esc_html( \Automattic\WooCommerce\SubscriptionsLite\Utilities\Formatter::PLACEHOLDER );
		}

		return sprintf( '<a href="%1$s">#%2$d</a>', esc_url( OrderLinks::edit_url( $order_id ) ), $order_id );
	}

	/**
	 * How the customer agreed, with the button's label; when the page did not report the label it
	 * showed, the store's own label stands, and the sentence says so.
	 *
	 * @param array{means: string, label: string, label_from_page: bool} $agreed_by The record's `agreed_by`.
	 */
	private static function get_agreed_by_label( array $agreed_by ): string {
		$label = $agreed_by['label_from_page']
			/* translators: %s: label of the order button, e.g. "Place order". */
			? sprintf( __( 'Selecting the order button "%s"', 'woocommerce-subscriptions-lite' ), $agreed_by['label'] )
			/* translators: %s: label of the order button, e.g. "Place order". */
			: sprintf( __( 'Selecting the order button, labelled "%s" by the store (the page did not report the label it showed)', 'woocommerce-subscriptions-lite' ), $agreed_by['label'] );

		return AgreementRecord::MEANS_ORDER_BUTTON === $agreed_by['means'] ? $label : $agreed_by['means'];
	}

	/**
	 * The tick-box setting when the customer agreed, and whether the box was shown.
	 *
	 * @param array{enabled: bool, shown: bool} $tick_box The record's `tick_box`.
	 */
	private static function get_tick_box_label( array $tick_box ): string {
		if ( ! $tick_box['enabled'] ) {
			return __( 'Setting off; the agreement sentence was shown instead', 'woocommerce-subscriptions-lite' );
		}

		return $tick_box['shown']
			? __( 'Setting on; the box was shown', 'woocommerce-subscriptions-lite' )
			: __( 'Setting on; the box was not shown', 'woocommerce-subscriptions-lite' );
	}
}
