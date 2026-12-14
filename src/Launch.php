<?php
namespace Automattic\WooCommerce\SubscriptionsLite;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\OwnerData;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;

defined( 'ABSPATH' ) || exit;

/** Plugin coexistence, deactivation and reactivation policy. */
final class Launch {
	public static function pro_active(): bool {
		return defined( 'WCS_VERSION' ) || class_exists( 'WC_Subscriptions', false )
			|| in_array( 'woocommerce-subscriptions/woocommerce-subscriptions.php', (array) get_option( 'active_plugins' ), true )
			|| isset( get_site_option( 'active_sitewide_plugins', [] )['woocommerce-subscriptions/woocommerce-subscriptions.php'] );
	}

	/** Query the authoritative Woo order store even when Pro is no longer installed. */
	public static function has_pro_data( bool $live_only = true ): bool {
		global $wpdb;
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
		$type = $hpos ? 'type' : 'post_type';
		$status = $hpos ? 'status' : 'post_status';
		$where = $live_only ? " AND $status IN ('wc-active','wc-on-hold','wc-pending-cancel')" : '';
		return (bool) $wpdb->get_var( "SELECT 1 FROM $table WHERE $type = 'shop_subscription' $where LIMIT 1" );
	}

	public static function activation_check(): void {
		if ( ! self::has_pro_data() ) {
			return;
		}
		if ( OwnerData::is_installed() && Contracts::count( [ 'extension_slug' => Package::EXTENSION_SLUG ] ) ) {
			return;
		}
		wp_die( esc_html__( 'This store has live WooCommerce Subscriptions contracts. Subscriptions Lite cannot take them over. End those subscriptions before activating Lite.', 'woocommerce-subscriptions-lite' ), '', [ 'back_link' => true ] );
	}

	public static function register(): void {
		add_action( 'init', [ __CLASS__, 'recover' ], 0 );
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
		add_action( 'admin_post_wcsl_dismiss_launch_notice', [ __CLASS__, 'dismiss' ] );
		add_filter( 'plugin_action_links_woocommerce-subscriptions-lite/woocommerce-subscriptions-lite.php', [ __CLASS__, 'deactivation_warning' ] );
		add_filter( 'woocommerce_tracker_data', [ Usage::class, 'append' ] );
	}

	public static function deactivation_warning( $links ) {
		if ( isset( $links['deactivate'] ) && self::has_running() ) {
			$message = __( 'Deactivating Lite stops renewals. Subscriptions that miss a renewal will be suspended when Lite returns. Deleting Lite keeps your records unless the WooCommerce remove-all-data switch is enabled. Continue?', 'woocommerce-subscriptions-lite' );
			$links['deactivate'] = str_replace( '<a ', '<a onclick="return confirm(' . esc_attr( wp_json_encode( $message ) ) . ')" ', $links['deactivate'] );
		}
		return $links;
	}

	private static function has_running(): bool {
		foreach ( [ 'active', 'paused', 'suspended', 'past-due', 'payment-pending', 'pending-cancellation' ] as $status ) {
			if ( Contracts::count( [ 'extension_slug' => Package::EXTENSION_SLUG, 'status' => $status ] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function recover(): void {
		$since = (int) get_option( 'wcsl_deactivated_at' );
		if ( ! $since ) {
			return;
		}
		$until = (int) get_option( 'wcsl_reactivated_at' );
		if ( ! $until ) {
			add_option( 'wcsl_reactivated_at', time(), '', false );
			$until = (int) get_option( 'wcsl_reactivated_at' );
		}
		$count = 0;
		$busy = false;
		foreach ( self::contracts() as $row ) {
			$due = $row->get_next_payment_gmt();
			if ( ! empty( Lifecycle\SubscriptionLifecycle::state( $row->get_id() )['stock_due'] ) ) { continue; }
			if ( 'active' !== $row->get_status() || ! $due || strtotime( $due . ' UTC' ) < $since || strtotime( $due . ' UTC' ) > $until ) {
				continue;
			}
			try {
				$lock = Lifecycle\HeldLocks::acquire( $row->get_id(), 'missed-renewal' );
				if ( ! $lock ) {
					$busy = true;
					continue;
				}
				try {
					$fresh = Contracts::get( $row->get_id() );
					if ( $fresh && $due === $fresh->get_next_payment_gmt() && 'active' === $fresh->get_status() ) {
						Lifecycle\SubscriptionLifecycle::suspend( $fresh, $lock, 'system', 'missed-renewal' );
						Contracts::update_meta( $row->get_id(), Package::EXTENSION_SLUG, '_wcsl_missed_renewal', $due, null, $lock );
						History::add_system( $row->get_id(), 'missed-renewal', [ 'payload' => [ 'due' => $due ] ] );
						++$count;
					}
				} finally {
					Lifecycle\HeldLocks::release( $lock );
				}
			} catch ( \Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException $error ) {
				$busy = true;
			}
		}
		if ( $count ) {
			update_option( 'wcsl_missed_count', $count + (int) get_option( 'wcsl_missed_count' ) );
		}
		if ( ! $busy ) {
			update_option( 'wcsl_restored_count', Contracts::count( [ 'extension_slug' => Package::EXTENSION_SLUG ] ), false );
			delete_option( 'wcsl_deactivated_at' );
			delete_option( 'wcsl_reactivated_at' );
		}
	}

	/** Stable paging over owned records while a consumer updates statuses. */
	public static function contracts(): \Generator {
		for ( $offset = 0; ; $offset += 100 ) {
			$rows = Contracts::list( [ 'limit' => 100, 'offset' => $offset, 'order' => 'ASC', 'orderby' => 'id', 'extension_slug' => Package::EXTENSION_SLUG ] );
			yield from $rows;
			if ( count( $rows ) < 100 ) {
				break;
			}
		}
	}

	public static function notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$count = (int) get_option( 'wcsl_missed_count' );
		$both = self::pro_active();
		if ( ! $both && get_option( 'wcsl_pro_notice_seen' ) ) {
			delete_option( 'wcsl_pro_notice_seen' );
		}
		if ( $both && ! get_option( 'wcsl_pro_notice_seen' ) ) {
			self::show( 'Pro handles new subscription sales. Existing Lite subscriptions stay in Subscriptions Lite, where they keep renewing. Moving them to Pro is currently unavailable.', 'pro' );
		}
		$restored = (int) get_option( 'wcsl_restored_count' );
		if ( $restored || $count ) {
			self::show( sprintf( '%d existing subscriptions are back. %d subscriptions missed a renewal while Lite was inactive and were suspended. Subscribers were not emailed. Review them in WooCommerce > Subscriptions.', $restored, $count ), 'missed' );
		}
	}

	private static function show( string $text, string $kind ): void {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=wcsl_dismiss_launch_notice&kind=' . $kind ), 'wcsl_notice_' . $kind );
		echo '<div class="notice notice-info"><p>' . esc_html( $text ) . ' <a href="' . esc_url( $url ) . '">Dismiss</a></p></div>';
	}

	public static function dismiss(): void {
		$kind = sanitize_key( wp_unslash( $_GET['kind'] ?? '' ) );
		check_admin_referer( 'wcsl_notice_' . $kind );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden', '', [ 'response' => 403 ] );
		}
		if ( 'pro' === $kind ) {
			update_option( 'wcsl_pro_notice_seen', 1 );
		} elseif ( 'missed' === $kind ) {
			delete_option( 'wcsl_missed_count' );
			delete_option( 'wcsl_restored_count' );
		}
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}
}
