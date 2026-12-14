<?php
/** Membership and download entitlements for Lite subscriptions. */
declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

final class SubscriptionAccess {
	public static function register(): void {
		add_filter( 'woocommerce_customer_available_downloads', [ self::class, 'filter_downloads' ] );
		add_action( 'woocommerce_download_product', [ self::class, 'check_download' ], 1, 6 );
	}

	public static function customer_has_access( int $user_id, int $product_id = 0 ): bool {
		if ( $user_id < 1 ) {
			return false;
		}
		$args = [ 'extension_slug' => Package::EXTENSION_SLUG, 'status' => [ 'active', 'payment-pending', 'pending-cancellation' ] ];
		$offset = 0;
		do {
			$list = Contracts::list_for_customer( $user_id, 100, $offset, $args );
			foreach ( $list as $contract ) {
				if ( ! SubscriptionLifecycle::has_access( $contract ) ) {
					continue;
				}
				if ( ! $product_id || self::contains( Contracts::get( $contract->get_id() ), $product_id ) ) {
					return true;
				}
			}
			$offset += count( $list );
		} while ( count( $list ) === 100 );
		return false;
	}

	private static function contains( ContractView $contract, int $product_id ): bool {
		foreach ( $contract->get_items() ?? [] as $item ) {
			if ( (int) $item['product_id'] === $product_id || (int) $item['variation_id'] === $product_id ) {
				return true;
			}
		}
		return false;
	}

	public static function on_event( string $event, ContractView $contract ): void {
		if ( ! in_array( $event, [ 'created', 'paused', 'resumed', 'suspended', 'past-due', 'payment-pending', 'cancelled', 'expired', 'reactivated', 'renewal-paid', 'cancellation-undone' ], true ) ) {
			return;
		}
		$user = get_userdata( (int) $contract->get_customer_id() );
		if ( ! $user ) {
			return;
		}
		// The two roles Lite manages are independent of any other membership or editorial role.
		if ( ! user_can( $user, 'manage_woocommerce' ) && ! is_super_admin( $user->ID ) ) {
			$has_access = self::customer_has_access( $user->ID );
			if ( $has_access ) {
				if ( ! in_array( 'subscriber', $user->roles, true ) || in_array( 'customer', $user->roles, true ) ) {
					$user->add_role( 'subscriber' );
					$user->remove_role( 'customer' );
				}
				update_user_meta( $user->ID, '_wcsl_membership_role', 'granted' );
			} elseif ( get_user_meta( $user->ID, '_wcsl_membership_role', true ) ) {
				$user->add_role( 'customer' );
				$user->remove_role( 'subscriber' );
				delete_user_meta( $user->ID, '_wcsl_membership_role' );
			}
		}
		$id = $contract->get_id();
		$grants = SubscriptionLifecycle::has_access( $contract );
		$key = '_wcsl_access_granted';
		$flag = $grants ? 'yes' : 'no';
		if ( Contracts::get_meta( $id, $key, true ) === $flag ) {
			return;
		}
		Contracts::update_meta( $id, Package::EXTENSION_SLUG, $key, $flag, null, HeldLocks::get( $id ) );
		$products = array_map( static function ( $item ) {
			return (int) ( $item['variation_id'] ?: $item['product_id'] );
		}, $contract->get_items() ?? [] );
		History::add_system( $id, $grants ? 'access-restored' : 'access-blocked', [ 'payload' => [ 'product_ids' => $products ] ] );
		do_action( 'woocommerce_subscriptions_lite_access_updated', $user->ID, $id, $grants, $products );
	}

	/** Determine entitlement per originating order and product, preserving independent purchases. */
	public static function download_allowed( int $order_id, int $product_id ): bool {
		$matched = false;
		foreach ( Contracts::find_cycles_by_order( $order_id ) as $cycle ) {
			$c = Contracts::get( $cycle->get_contract_id() );
			if ( ! $c || Package::EXTENSION_SLUG !== $c->get_extension_slug() ) {
				continue;
			}
			// Look at billed items: editing a contract must not turn its old
			// subscription-only permission into an unrestricted one-time purchase.
			$snapshot_id = $cycle->get_items_snapshot_id();
			$snapshot = $snapshot_id ? Contracts::get_items_snapshot( $c->get_id(), $snapshot_id ) : null;
			$rows = $snapshot ? $snapshot->get_payload()['items'] ?? [] : $c->get_items();
			foreach ( $rows ?? [] as $item ) {
				if ( $product_id !== (int) $item['product_id'] && $product_id !== (int) $item['variation_id'] ) {
					continue;
				}
				$matched = true;
				if ( SubscriptionLifecycle::has_access( $c ) && self::contains( $c, $product_id ) ) {
					return true;
				}
			}
		}
		if ( $matched ) {
			$order = wc_get_order( $order_id );
			if ( $order && \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder::CREATED_VIA !== $order->get_created_via() ) {
				foreach ( $order->get_items() as $item ) {
					if ( in_array( $product_id, [ (int) $item->get_product_id(), (int) $item->get_variation_id() ], true )
						&& ! $item->get_meta( '_wcsl_plan_snapshot' ) && ! $item->get_meta( '_wcsl_selling_plan_id' ) ) {
						return true;
					}
				}
			}
		}
		return ! $matched;
	}

	public static function filter_downloads( array $downloads ): array {
		return array_values( array_filter( $downloads, static function ( $row ) {
			return self::download_allowed( (int) $row['order_id'], (int) $row['product_id'] );
		} ) );
	}

	public static function check_download( $email, $order_key, $product_id, $user_id, $download_id, $order_id ): void {
		if ( ! self::download_allowed( (int) $order_id, (int) $product_id ) ) {
			wp_die( esc_html__( 'This subscription does not currently grant access to the file.', 'woocommerce-subscriptions-lite' ), '', [ 'response' => 403 ] );
		}
	}
}
