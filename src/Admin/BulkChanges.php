<?php
/** Apply a reviewed action to a merchant's selected subscriptions. */
namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionControls;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionReview;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;

defined( 'ABSPATH' ) || exit;

final class BulkChanges {
	const COMMANDS = [ 'pause','suspend','resume','cancel','reactivate','trash','restore','delete' ];

	public static function render( $table ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( SubscriptionList::BULK, 'wcsl_bulk_nonce' );
		echo '<input type="hidden" name="action" value="' . esc_attr( SubscriptionList::BULK ) . '">';
		$key = sanitize_key( $_GET['bulk_review'] ?? '' );
		$draft = $key ? get_transient( self::key( $key ) ) : false;
		if ( $draft ) {
			echo '<div class="notice notice-warning inline" role="dialog" aria-label="Review selected subscriptions"><h3>Review selected subscriptions</h3>';
			foreach ( $draft['reviews'] as $r ) { echo '<p>' . esc_html( $r['summary'] ) . '</p>'; }
			foreach ( $draft['skipped'] as $reason ) { echo '<p>' . esc_html( $reason ) . '</p>'; }
			echo '<p>' . count( $draft['reviews'] ) . ' eligible, ' . count( $draft['skipped'] ) . ' skipped. ';
			if ( in_array( $draft['action'], [ 'pause','resume','suspend','cancel','reactivate' ], true ) ) { echo count( $draft['reviews'] ) . ' subscriber notifications, subject to email settings. '; }
			if ( $draft['totals'] ) { echo count( $draft['reviews'] ) . ' subscriptions will be charged today. '; }
			foreach ( $draft['totals'] as $currency => $total ) { echo 'Amount charged today: ' . wp_kses_post( wc_price( $total, [ 'currency' => $currency ] ) ) . '. '; }
			echo '</p><input type="hidden" name="review" value="' . esc_attr( $key ) . '"><button class="button button-primary">Confirm ' . esc_html( SubscriptionControls::LABELS[ $draft['action'] ] ) . '</button> <a href="' . esc_url( PageController::page_url() ) . '">Go back</a></div>';
		} else {
			echo '<details><summary>Bulk actions</summary><p><label>Action <select name="command">';
			foreach ( self::COMMANDS as $action ) { echo '<option value="' . esc_attr( $action ) . '">' . esc_html( SubscriptionControls::LABELS[ $action ] ) . '</option>'; }
			echo '</select></label></p><p><label>When (pause, cancel or resume) <select name="timing"><option value="">Choose a time</option><option value="now">Immediately</option><option value="end">End of paid period</option><option value="date">On selected resume date</option></select></label></p><label>Pause length in billing cycles <input type="number" name="cycles" min="1" value="1"></label> <label>Resume date <input type="date" name="resume_date"></label><p><button class="button">Review selected subscriptions</button></p></details>';
		}
		$table->display();
		echo '</form>';
	}

	private static function key( string $token ): string { return 'wcsl_bulk_' . get_current_user_id() . '_' . $token; }

	public static function post(): void {
		if ( ! current_user_can( PageController::CAPABILITY ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) { wp_die( 'Permission denied.', '', [ 'response' => 403 ] ); }
		check_admin_referer( SubscriptionList::BULK, 'wcsl_bulk_nonce' );
		$data = wc_clean( wp_unslash( $_POST ) );
		$url = PageController::page_url();
		try {
			if ( empty( $data['review'] ) ) {
				$action = $data['command'] ?? '';
				if ( ! in_array( $action, self::COMMANDS, true ) ) { throw new \DomainException( 'Choose a bulk action.' ); }
				if ( in_array( $action, [ 'pause','cancel','resume' ], true ) && empty( $data['timing'] ) ) { throw new \DomainException( 'Choose when this action takes effect.' ); }
				$data['immediate'] = 'now' === ( $data['timing'] ?? '' );
				if ( 'resume' === $action && ! $data['immediate'] && ( empty( $data['resume_date'] ) || 'date' !== $data['timing'] ) ) { throw new \DomainException( 'Choose an immediate resume or a resume date.' ); }
				if ( 'resume' === $action && $data['immediate'] ) { unset( $data['resume_date'] ); }
				$ids = array_unique( array_map( 'absint', (array) ( $data['ids'] ?? [] ) ) );
				if ( ! $ids || count( $ids ) > PageController::PER_PAGE ) { throw new \DomainException( 'Select subscriptions on this page.' ); }
				$draft = [ 'action' => $action, 'reviews' => [], 'skipped' => [], 'totals' => [] ];
				foreach ( $ids as $id ) {
					$c = Contracts::get( $id );
					if ( ! $c || ! in_array( $action, SubscriptionControls::actions( $c, true ), true ) || $c->get_lock_state() ) {
						$draft['skipped'][] = "#$id: unavailable in current status or another change is in progress."; continue;
					}
					$draft['reviews'][ $id ] = SubscriptionReview::prepare( $c, $action, $data, true );
					if ( 'reactivate' === $action || ( 'resume' === $action && $data['immediate'] ) ) {
						$currency = $c->get_currency();
						$draft['totals'][ $currency ] = ( $draft['totals'][ $currency ] ?? 0 ) + (float) $c->get_billing_total();
					}
				}
				$token = strtolower( wp_generate_password( 24, false, false ) );
				set_transient( self::key( $token ), $draft, 15 * MINUTE_IN_SECONDS );
				$url = add_query_arg( 'bulk_review', $token, $url );
			} else {
				$key = self::key( sanitize_key( $data['review'] ) );
				$draft = get_transient( $key );
				if ( ! $draft || ! delete_transient( $key ) ) { throw new \DomainException( 'This confirmation expired. Review the selection again.' ); }
				$results = $draft['skipped'];
				$changed = 0;
				foreach ( $draft['reviews'] as $id => $review ) {
					try {
						$c = Contracts::get( $id );
						if ( ! $c ) { $results[] = "#$id was already removed."; continue; }
						$r = SubscriptionReview::apply( $c, $review, false );
						$results[] = $r['message'];
						$changed += count( $r['changed'] );
						if ( 'delete' !== $draft['action'] && in_array( $id, $r['changed'], true ) ) {
							History::add_as_merchant( $id, 'bulk-action', [ 'payload' => [ 'action' => $draft['action'] ] ] );
						}
					} catch ( \Throwable $e ) { $results[] = "#$id: " . $e->getMessage(); }
				}
				$selected = count( $draft['reviews'] ) + count( $draft['skipped'] );
				PageController::set_flash_notice( 'info', sprintf( '%d changed, %d unchanged. ', $changed, $selected - $changed ) . implode( ' ', $results ) );
			}
		} catch ( \Throwable $e ) { PageController::set_flash_notice( 'error', $e->getMessage() ); }
		wp_safe_redirect( $url ); exit;
	}
}
