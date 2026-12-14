<?php
/**
 * Merchant management API for the subscriptions application.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\CouponTerms;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionControls;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionEdits;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionReview;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\ContractQuote;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class ManagementApi {
	const NAMESPACE = 'wc/v3/subscriptions-lite/manage';
	const REVIEW_TTL = 15 * MINUTE_IN_SECONDS;

	public static function register(): void {
		add_action( 'rest_api_init', [ self::class, 'routes' ] );
	}

	public static function routes(): void {
		$routes = [
			[ '/subscriptions', 'GET', 'subscriptions', [
				'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
				'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ],
				'search' => [ 'type' => 'string', 'default' => '' ],
				'period' => [ 'type' => 'integer', 'enum' => [ 7, 30, 90 ], 'default' => 30 ],
			] ],
			[ '/subscriptions/(?P<id>\d+)', 'GET', 'detail', [] ],
			[ '/review', 'POST', 'review', [
				'ids' => [ 'type' => 'array', 'required' => true, 'minItems' => 1, 'maxItems' => 100, 'items' => [ 'type' => 'integer', 'minimum' => 1 ] ],
				'action' => [ 'type' => 'string', 'required' => true, 'enum' => array_keys( SubscriptionControls::LABELS ) ],
				'input' => self::input_schema(),
			] ],
			[ '/confirm', 'POST', 'confirm', [
				'token' => [ 'type' => 'string', 'required' => true, 'pattern' => '^[a-f0-9]{64}$' ],
			] ],
			[ '/subscriptions/(?P<id>\d+)/notes', 'POST', 'add_note', [
				'text' => [ 'type' => 'string', 'required' => true ],
				'visibility' => [ 'type' => 'string', 'enum' => [ 'private', 'public' ], 'default' => 'private' ],
			] ],
			[ '/subscriptions/(?P<id>\d+)/notes/(?P<entry>\d+)', 'POST,DELETE', 'amend_note', [
				'text' => [ 'type' => 'string' ],
			] ],
			[ '/products', 'GET', 'products', [
				'search' => [ 'type' => 'string', 'default' => '' ],
				'page' => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
			] ],
		];
		foreach ( $routes as [ $path, $methods, $callback, $args ] ) {
			register_rest_route( self::NAMESPACE, $path, [
				'methods' => $methods,
				'callback' => static function ( WP_REST_Request $request ) use ( $callback ) {
					try {
						return self::$callback( $request );
					} catch ( \DomainException $error ) {
						return self::error( $error->getMessage() );
					} catch ( \Throwable $error ) {
						wc_get_logger()->error( 'Management API ' . $callback . ' failed: ' . $error->getMessage(), [ 'source' => Package::EXTENSION_SLUG ] );
						return self::error( __( 'The request could not be completed. Refresh the subscription and try again.', 'woocommerce-subscriptions-lite' ), 500 );
					}
				},
				'permission_callback' => [ self::class, 'permission' ],
				'args' => $args,
			] );
		}
	}

	/** Accept the same explicit edit fields as the existing reviewed forms. */
	private static function input_schema(): array {
		$properties = [];
		foreach ( [ 'timing', 'resume_timing', 'resume_date', 'period', 'next_date', 'remove_coupon' ] as $field ) {
			$properties[ $field ] = [ 'type' => 'string' ];
		}
		foreach ( [ 'cycles', 'interval', 'add_qty' ] as $field ) {
			$properties[ $field ] = [ 'type' => 'integer', 'minimum' => 1 ];
		}
		$properties['add_product'] = [ 'type' => [ 'integer', 'string' ], 'minimum' => 1, 'pattern' => '^(|[1-9][0-9]*)$' ];
		$properties['add_price'] = [ 'type' => [ 'number', 'string' ] ];
		foreach ( [ 'qty', 'price' ] as $field ) {
			$properties[ $field ] = [ 'type' => [ 'array', 'object' ], 'items' => [ 'type' => [ 'number', 'string' ] ], 'additionalProperties' => [ 'type' => [ 'number', 'string' ] ] ];
		}
		$properties['rates'] = [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'string' ] ];
		$fields = [];
		foreach ( \Automattic\WooCommerce\SubscriptionsLite\Contracts\AddressFields::FIELDS as $field ) {
			$fields[ $field ] = [ 'type' => 'string' ];
		}
		$address = [ 'type' => 'object', 'properties' => $fields, 'additionalProperties' => false ];
		$properties['addresses'] = [ 'type' => 'object', 'properties' => [ 'billing' => $address, 'shipping' => $address ], 'additionalProperties' => false ];
		return [ 'type' => 'object', 'default' => [], 'properties' => $properties, 'additionalProperties' => false ];
	}

	public static function permission( WP_REST_Request $request ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return self::error( __( 'You do not have permission to manage subscriptions.', 'woocommerce-subscriptions-lite' ), 403 );
		}
		if ( ! wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return self::error( __( 'Your session expired. Refresh the page and try again.', 'woocommerce-subscriptions-lite' ), 403 );
		}
		return true;
	}

	private static function error( string $message, int $status = 400 ): WP_Error {
		return new WP_Error( 'wcsl_management_' . $status, $message, [ 'status' => $status ] );
	}

	private static function contract( int $id ): ?ContractView {
		$contract = Contracts::get( $id );
		return $contract && Package::EXTENSION_SLUG === $contract->get_extension_slug() && 'draft' !== $contract->get_status() ? $contract : null;
	}

	public static function subscriptions( WP_REST_Request $request ): WP_REST_Response {
		SubscriptionList::clear_cache();
		$params = $request->get_params();
		$params['s'] = $params['search'] ?: ( $params['s'] ?? '' );
		$filter = SubscriptionList::filters( $params );
		$all = SubscriptionList::all();
		$rows = SubscriptionList::filtered( $filter );
		$page = (int) $request['page'];
		$per_page = (int) $request['per_page'];
		$counts = array_fill_keys( [ 'active', 'pauses-soon', 'paused', 'suspended', 'past-due', 'payment-pending', 'pending-cancellation', 'cancelled', 'expired', 'trash' ], 0 );
		$gateways = [ 'none' => __( 'No saved payment method', 'woocommerce-subscriptions-lite' ) ];
		$products = [];
		foreach ( $all as $contract ) {
			$status = SubscriptionList::status( $contract );
			$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + 1;
			if ( in_array( $status, [ 'pauses-soon', 'payment-pending', 'pending-cancellation' ], true ) ) {
				++$counts['active'];
			}
			if ( $contract->get_payment_method() ) {
				$gateways[ $contract->get_payment_method() ] = $contract->get_payment_method_title() ?: $contract->get_payment_method();
			}
			foreach ( $contract->get_items() ?? [] as $item ) {
				$products[ ( $item['variation_id'] ?? 0 ) ?: $item['product_id'] ] = $item['item_name'];
			}
		}
		$statuses = [];
		foreach ( $counts as $status => $count ) {
			$statuses[] = [ 'value' => $status, 'label' => StatusLabels::contract_label( $status ), 'count' => $count ];
		}
		$response = new WP_REST_Response( [
			'items' => array_map( [ self::class, 'row' ], array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ) ),
			'total' => count( $rows ),
			'total_pages' => (int) ceil( count( $rows ) / $per_page ),
			'page' => $page,
			'per_page' => $per_page,
			'counts' => $counts,
			'filters' => [ 'statuses' => $statuses, 'gateways' => self::options( $gateways ), 'products' => self::options( $products ) ],
			'analytics' => Analytics::data( (int) $request['period'] ),
			'export_url' => html_entity_decode( wp_nonce_url( add_query_arg( [ 'action' => SubscriptionList::EXPORT ] + $filter, admin_url( 'admin-post.php' ) ), SubscriptionList::EXPORT ), ENT_QUOTES, 'UTF-8' ),
		] );
		$response->header( 'X-WP-Total', count( $rows ) );
		$response->header( 'X-WP-TotalPages', (int) ceil( count( $rows ) / $per_page ) );
		return $response;
	}

	private static function options( array $values ): array {
		$rows = [];
		foreach ( $values as $value => $label ) {
			$rows[] = [ 'value' => (string) $value, 'label' => self::plain( (string) $label ) ];
		}
		return $rows;
	}

	private static function plain( string $text ): string {
		return html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
	}

	private static function money( $amount, string $currency ): string {
		return self::plain( wc_price( $amount, [ 'currency' => $currency ] ) );
	}

	public static function row( ContractView $contract ): array {
		$id = $contract->get_id();
		$customer = get_userdata( $contract->get_customer_id() );
		$state = SubscriptionLifecycle::state( $id );
		$status = SubscriptionList::status( $contract, $state );
		$labels = [
			'pauses-soon' => __( 'Pauses', 'woocommerce-subscriptions-lite' ),
			'pending-cancellation' => __( 'Access ends', 'woocommerce-subscriptions-lite' ),
			'expired' => __( 'Ended', 'woocommerce-subscriptions-lite' ),
			'cancelled' => __( 'Ended', 'woocommerce-subscriptions-lite' ),
			'paused' => __( 'Resumes', 'woocommerce-subscriptions-lite' ),
			'suspended' => __( 'Resumes', 'woocommerce-subscriptions-lite' ),
			'payment-pending' => __( 'Payment started', 'woocommerce-subscriptions-lite' ),
			'past-due' => __( 'Last attempt', 'woocommerce-subscriptions-lite' ),
		];
		return [
			'id' => $id,
			'status' => $status,
			'status_label' => StatusLabels::contract_label( $status ),
			'raw_status' => $contract->get_status(),
			'customer' => [
				'id' => $contract->get_customer_id(),
				'name' => $customer ? $customer->display_name : __( 'Deleted customer', 'woocommerce-subscriptions-lite' ),
				'email' => $customer ? $customer->user_email : '',
				'url' => $customer ? admin_url( 'user-edit.php?user_id=' . $customer->ID ) : null,
			],
			'total' => $contract->get_billing_total(),
			'currency' => $contract->get_currency(),
			'total_formatted' => self::money( $contract->get_billing_total(), $contract->get_currency() ),
			'cadence' => SubscriptionList::cadence( $contract ),
			'products' => implode( ', ', array_column( $contract->get_items() ?? [], 'item_name' ) ),
			'payment' => [ 'method' => $contract->get_payment_method(), 'title' => $contract->get_payment_method_title(), 'token_id' => $contract->get_payment_token_id() ],
			'dates' => [
				'start' => $contract->get_start_gmt(), 'last_payment' => $contract->get_last_payment_gmt(),
				'next_payment' => $contract->get_next_payment_gmt(), 'end' => $contract->get_end_gmt(),
				'resume' => $state['resume_at'] ?? null, 'pause' => $state['pause_at'] ?? null,
				'last_attempt' => $contract->get_last_attempt_gmt(),
			],
			'next_date' => SubscriptionList::next( $contract ),
			'next_date_label' => $labels[ $status ] ?? __( 'Next renewal', 'woocommerce-subscriptions-lite' ),
			'actions' => array_values( SubscriptionControls::actions( $contract, true ) ),
			'locked' => null !== $contract->get_lock_state(),
			'flags' => [
				'waiting_for_stock' => ! empty( $state['stock_due'] ),
				'missed_renewal' => (bool) Contracts::get_meta( $id, '_wcsl_missed_renewal', true ),
				'has_access' => SubscriptionLifecycle::has_access( $contract ),
			],
		];
	}

	public static function detail( WP_REST_Request $request ) {
		$contract = self::contract( (int) $request['id'] );
		if ( ! $contract ) {
			return self::error( __( 'Subscription not found.', 'woocommerce-subscriptions-lite' ), 404 );
		}
		$id = $contract->get_id();
		$data = self::row( $contract );
		$terms = ContractTerms::get_billing_terms_for( $contract );
		$data['billing'] = [
			'period' => $terms ? $terms->get_period() : null,
			'interval' => $terms ? $terms->get_interval() : null,
			'max_cycles' => $terms ? $terms->get_max_cycles() : null,
			'payments' => SubscriptionLifecycle::payments_in_current_term( $id ),
		];
		$data['items'] = array_map( static function ( array $item ): array {
			$product = wc_get_product( ( $item['variation_id'] ?? 0 ) ?: $item['product_id'] );
			$item['product_url'] = $product ? get_edit_post_link( $product->get_parent_id() ?: $product->get_id(), 'raw' ) : null;
			return $item;
		}, $contract->get_items() ?? [] );
		$data['addresses'] = SubscriptionEdits::clean_addresses( $contract );
		$data['needs_shipping'] = SubscriptionEdits::needs_shipping( $contract );
		$data['shipping_lines'] = ContractQuote::get_shipping( $id );
		$schedule = (array) Contracts::get_meta( $id, CouponTerms::META, true );
		$data['coupons'] = $schedule['coupons'] ?? [];
		$data['coupon_codes'] = array_keys( $data['coupons'] );
		$data['coupon_summary'] = CouponTerms::summary( $contract );
		$state = SubscriptionLifecycle::state( $id );
		$data['stock_message'] = '';
		if ( ! empty( $state['stock_due'] ) ) {
			$names = array_filter( array_map( 'get_the_title', $state['stock_products'] ?? [] ) );
			$data['stock_message'] = sprintf( __( 'Renewal is waiting for stock. Products %1$s. Originally due %2$s.', 'woocommerce-subscriptions-lite' ), implode( ', ', $names ), get_date_from_gmt( $state['stock_due'], get_option( 'date_format' ) ) );
		}
		$data['action_labels'] = SubscriptionControls::LABELS;
		$data['countries'] = self::options( WC()->countries->get_countries() );
		$data['states'] = [];
		foreach ( WC()->countries->get_states() as $country => $states ) {
			$data['states'][ $country ] = self::options( $states );
		}
		$data['history'] = self::history( $id );
		$data['orders'] = self::orders( $contract );
		$data['timezone'] = wp_timezone_string();
		$snapshot = ContractTerms::get_snapshot_for( $contract );
		$data['flags']['newer_terms'] = $snapshot && $snapshot->is_newer_version();
		$data['flags']['live_plan'] = $contract->get_selling_plan_id() !== null;
		$data['tax_total'] = $contract->get_tax_total();
		$data['shipping_total'] = $contract->get_shipping_total();
		$data['discount_total'] = $contract->get_discount_total();
		return $data;
	}

	private static function history( int $id ): array {
		$history = [];
		$contract = self::contract( $id );
		$currency = $contract ? $contract->get_currency() : get_woocommerce_currency();
		for ( $offset = 0; ; $offset += 100 ) {
			$batch = Contracts::get_history( $id, [ 'limit' => 100, 'offset' => $offset ] );
			foreach ( $batch as $entry ) {
				$payload = $entry->get_payload() ?? [];
				$actor = $payload['actor'] ?? [ 'role' => 'system', 'user_id' => null ];
				$user = ! empty( $actor['user_id'] ) ? get_userdata( $actor['user_id'] ) : false;
				$actor['name'] = $user ? $user->display_name : ucfirst( $actor['role'] );
				$history[] = [
					'id' => $entry->get_id(), 'type' => $entry->get_type(),
					'label' => StatusLabels::history_type_label( $entry->get_type() ),
					'date' => $entry->get_date_created_gmt(),
					'text' => self::history_text( $payload, $currency ), 'actor' => $actor,
					'visibility' => $payload['visibility'] ?? 'private',
					'editable' => 'note' === $entry->get_type() && get_current_user_id() === (int) ( $actor['user_id'] ?? 0 ),
					'payload' => $payload,
				];
			}
			if ( count( $batch ) < 100 ) {
				return $history;
			}
		}
	}

	private static function history_text( array $payload, string $currency ): string {
		if ( isset( $payload['text'] ) ) {
			return (string) $payload['text'];
		}
		$parts = [];
		if ( ! empty( $payload['order_id'] ) ) {
			$parts[] = sprintf( __( 'Order #%d', 'woocommerce-subscriptions-lite' ), $payload['order_id'] );
		}
		if ( isset( $payload['before'], $payload['after'] ) && is_scalar( $payload['before'] ) && is_scalar( $payload['after'] ) && (string) $payload['before'] !== (string) $payload['after'] ) {
			$before = $payload['before'];
			$after = $payload['after'];
			if ( is_numeric( $before ) && is_numeric( $after ) ) {
				$before = self::money( $before, $currency );
				$after = self::money( $after, $currency );
			}
			$parts[] = sprintf( __( 'Changed from %1$s to %2$s', 'woocommerce-subscriptions-lite' ), $before, $after );
		}
		foreach ( [ 'billing' => __( 'Billing address updated', 'woocommerce-subscriptions-lite' ), 'shipping' => __( 'Shipping address updated', 'woocommerce-subscriptions-lite' ) ] as $type => $label ) {
			if ( isset( $payload['old_addresses'], $payload['new_addresses'] ) && ( $payload['old_addresses'][ $type ] ?? [] ) !== ( $payload['new_addresses'][ $type ] ?? [] ) ) {
				$parts[] = $label;
			}
		}
		if ( isset( $payload['before_items'], $payload['after_items'] ) && $payload['before_items'] !== $payload['after_items'] ) {
			$parts[] = __( 'Recurring products updated', 'woocommerce-subscriptions-lite' );
		}
		foreach ( [ 'date' => __( 'Next renewal', 'woocommerce-subscriptions-lite' ), 'starts_at' => __( 'Starts', 'woocommerce-subscriptions-lite' ), 'resume_at' => __( 'Resumes', 'woocommerce-subscriptions-lite' ), 'end_gmt' => __( 'Access ends', 'woocommerce-subscriptions-lite' ) ] as $field => $label ) {
			if ( ! empty( $payload[ $field ] ) && is_string( $payload[ $field ] ) ) {
				$parts[] = $label . ' ' . get_date_from_gmt( $payload[ $field ], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
			}
		}
		if ( isset( $payload['reason'] ) && is_string( $payload['reason'] ) ) {
			$parts[] = ucfirst( str_replace( [ '-', '_' ], ' ', $payload['reason'] ) );
		}
		foreach ( [ 'subject', 'recipient' ] as $field ) {
			if ( ! empty( $payload[ $field ] ) && is_string( $payload[ $field ] ) ) {
				$parts[] = $payload[ $field ];
			}
		}
		return implode( '. ', $parts );
	}

	private static function orders( ContractView $contract ): array {
		$ids = [];
		if ( $contract->get_origin_order_id() ) {
			$ids[ $contract->get_origin_order_id() ] = __( 'Initial order', 'woocommerce-subscriptions-lite' );
		}
		for ( $offset = 0; ; $offset += 100 ) {
			$cycles = Contracts::get_cycles( $contract->get_id(), 100, $offset );
			foreach ( $cycles as $cycle ) {
				if ( $cycle->get_order_id() && ! isset( $ids[ $cycle->get_order_id() ] ) ) {
					$ids[ $cycle->get_order_id() ] = __( 'Renewal', 'woocommerce-subscriptions-lite' );
				}
			}
			if ( count( $cycles ) < 100 ) {
				break;
			}
		}
		krsort( $ids );
		$orders = [];
		foreach ( $ids as $id => $type ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			$orders[] = [
				'id' => $id, 'number' => $order->get_order_number(), 'url' => $order->get_edit_order_url(),
				'status' => $order->get_status(), 'status_label' => wc_get_order_status_name( $order->get_status() ),
				'total' => $order->get_total(), 'currency' => $order->get_currency(),
				'total_formatted' => self::money( $order->get_total(), $order->get_currency() ),
				'date' => $order->get_date_created() ? gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ) : null,
				'type' => $type,
			];
		}
		return $orders;
	}

	/** Store only server-prepared drafts. The client receives their display projection. */
	public static function review( WP_REST_Request $request ) {
		$ids = array_values( array_unique( $request['ids'] ) );
		$action = $request['action'];
		$input = (array) $request['input'];
		if ( count( $ids ) > 1 && ! in_array( $action, BulkChanges::COMMANDS, true ) ) {
			return self::error( __( 'Choose an available bulk action.', 'woocommerce-subscriptions-lite' ) );
		}
		if ( in_array( $action, [ 'pause', 'cancel', 'resume' ], true ) ) {
			$timing = $input['resume_timing'] ?? $input['timing'] ?? '';
			if ( ! in_array( $timing, [ 'now', 'end', 'date' ], true ) ) {
				return self::error( __( 'Choose when this change takes effect.', 'woocommerce-subscriptions-lite' ) );
			}
			if ( 'cancel' === $action && 'date' === $timing ) {
				return self::error( __( 'Choose immediate cancellation or the end of the paid period.', 'woocommerce-subscriptions-lite' ) );
			}
			$input['immediate'] = 'now' === $timing;
		}
		$drafts = [];
		$skipped = [];
		$reviews = [];
		$totals = [];
		$notice_required = false;
		foreach ( $ids as $id ) {
			try {
				$contract = self::contract( $id );
				if ( ! $contract || $contract->get_lock_state() || ! in_array( $action, SubscriptionControls::actions( $contract, true ), true ) ) {
					throw new \DomainException( __( 'This action is unavailable or another change is in progress.', 'woocommerce-subscriptions-lite' ) );
				}
				$draft = SubscriptionReview::prepare( $contract, $action, $input, true );
				$drafts[ $id ] = $draft;
				$args = $draft['data'][ $id ];
				$notice_required = $notice_required || 'edit' === $action;
				$reviews[] = [ 'id' => $id, 'summary' => $draft['summary'], 'quote' => $args['quote'] ?? null, 'choose_rate' => ! empty( $args['choose_rate'] ) ];
				if ( in_array( $action, [ 'reactivate', 'renew' ], true ) || ( 'resume' === $action && empty( $args['resume_gmt'] ) ) ) {
					$currency = $args['payment']['currency'] ?? $contract->get_currency();
					$totals[ $currency ] = ( $totals[ $currency ] ?? 0 ) + (float) ( $args['payment']['total'] ?? $contract->get_billing_total() );
				}
			} catch ( \DomainException $error ) {
				$skipped[] = [ 'id' => $id, 'message' => $error->getMessage() ];
			}
		}
		if ( ! $drafts ) {
			return self::error( implode( ' ', array_column( $skipped, 'message' ) ), 409 );
		}
		$token = bin2hex( random_bytes( 32 ) );
		$expires = time() + self::REVIEW_TTL;
		$stored = [ 'user_id' => get_current_user_id(), 'session' => wp_get_session_token(), 'expires' => $expires, 'action' => $action, 'reviews' => $drafts, 'skipped' => $skipped ];
		if ( ! set_transient( self::review_key( $token ), $stored, self::REVIEW_TTL ) ) {
			return self::error( __( 'The review could not be saved. Try again.', 'woocommerce-subscriptions-lite' ), 500 );
		}
		return [
			'token' => $token, 'expires_at' => gmdate( 'c', $expires ), 'action' => $action,
			'reviews' => $reviews, 'skipped' => $skipped, 'totals' => (object) $totals,
			'eligible_count' => count( $drafts ),
			'notice_required' => $notice_required,
			'notification_count' => in_array( $action, [ 'pause', 'resume', 'suspend', 'cancel', 'reactivate' ], true ) ? count( $drafts ) : 0,
		];
	}

	private static function review_key( string $token ): string {
		return 'wcsl_manage_' . get_current_user_id() . '_' . $token;
	}

	/** Claim a review before reading it so simultaneous confirmations cannot both apply it. */
	public static function confirm( WP_REST_Request $request ) {
		$key = self::review_key( $request['token'] );
		$claim = $key . '_claim';
		if ( ! add_option( $claim, time(), '', false ) ) {
			return self::error( __( 'This confirmation is already being processed.', 'woocommerce-subscriptions-lite' ), 409 );
		}
		try {
			$draft = get_transient( $key );
			if ( ! $draft || $draft['expires'] <= time() || $draft['user_id'] !== get_current_user_id() || ! hash_equals( $draft['session'], wp_get_session_token() ) ) {
				return self::error( __( 'This review expired. Review the change again.', 'woocommerce-subscriptions-lite' ), 409 );
			}
			foreach ( $draft['reviews'] as $review ) {
				foreach ( $review['data'] as $args ) {
					if ( ! empty( $args['choose_rate'] ) ) {
						return self::error( __( 'Choose a shipping option and review the updated total.', 'woocommerce-subscriptions-lite' ), 409 );
					}
				}
			}
			if ( ! delete_transient( $key ) ) {
				return self::error( __( 'This review was already processed. Review the change again.', 'woocommerce-subscriptions-lite' ), 409 );
			}
			$changed = [];
			$results = [];
			foreach ( $draft['reviews'] as $id => $review ) {
				try {
					$contract = self::contract( $id );
					if ( ! $contract ) {
						throw new \DomainException( __( 'This subscription was removed.', 'woocommerce-subscriptions-lite' ) );
					}
					$result = SubscriptionReview::apply( $contract, $review, false );
					$changed = array_merge( $changed, $result['changed'] );
					$did_change = in_array( $id, $result['changed'], true );
					$results[] = [ 'id' => $id, 'message' => $result['message'], 'changed' => $did_change ];
					if ( count( $draft['reviews'] ) > 1 && $did_change && 'delete' !== $draft['action'] ) {
						History::add_as_merchant( $id, 'bulk-action', [ 'payload' => [ 'action' => $draft['action'] ] ] );
					}
				} catch ( \Throwable $error ) {
					$results[] = [ 'id' => $id, 'message' => $error->getMessage(), 'changed' => false ];
				}
			}
			SubscriptionList::clear_cache();
			return [ 'changed' => array_values( array_unique( $changed ) ), 'results' => $results, 'skipped' => $draft['skipped'] ];
		} finally {
			delete_option( $claim );
		}
	}

	public static function add_note( WP_REST_Request $request ) {
		$result = ( new NoteController() )->handle_add_note( [
			'contract_id' => (int) $request['id'], 'text' => $request['text'], 'visibility' => $request['visibility'],
		] );
		if ( ! $result->is_success() ) {
			return self::error( $result->message(), $result->is_not_found() ? 404 : 400 );
		}
		return [ 'message' => $result->message(), 'history' => self::history( (int) $request['id'] ) ];
	}

	public static function amend_note( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! self::contract( $id ) ) {
			return self::error( __( 'Subscription not found.', 'woocommerce-subscriptions-lite' ), 404 );
		}
		$lock = HeldLocks::acquire( $id, 'note-edit' );
		if ( ! $lock ) {
			return self::error( __( 'Another change is in progress. Try again.', 'woocommerce-subscriptions-lite' ), 409 );
		}
		try {
			$found = null;
			foreach ( self::history( $id ) as $entry ) {
				if ( $entry['id'] === (int) $request['entry'] ) {
					$found = $entry;
					break;
				}
			}
			if ( ! $found || ! $found['editable'] ) {
				return self::error( __( 'Only your own notes can be changed.', 'woocommerce-subscriptions-lite' ), 403 );
			}
			$payload = null;
			if ( 'DELETE' !== $request->get_method() ) {
				$text = $request['text'];
				if ( ! is_string( $text ) || 1 !== preg_match( '//u', $text ) ) {
					return self::error( __( 'Enter a plain-text note.', 'woocommerce-subscriptions-lite' ) );
				}
				$text = trim( str_replace( [ "\r\n", "\r" ], "\n", $text ) );
				if ( '' === $text || mb_strlen( $text ) > NoteController::MAX_LENGTH ) {
					return self::error( __( 'Enter a note of 2,000 characters or fewer.', 'woocommerce-subscriptions-lite' ) );
				}
				$payload = $found['payload'];
				$payload['text'] = $text;
			}
			if ( ! Contracts::amend_history_entry( $id, Package::EXTENSION_SLUG, (int) $request['entry'], 'note', $payload, $lock ) ) {
				return self::error( __( 'The note could not be saved. Try again.', 'woocommerce-subscriptions-lite' ), 500 );
			}
			return [ 'message' => __( 'Note updated.', 'woocommerce-subscriptions-lite' ), 'history' => self::history( $id ) ];
		} finally {
			HeldLocks::release( $lock );
		}
	}

	public static function products( WP_REST_Request $request ): array {
		$query = new \WP_Query( [
			'post_type' => [ 'product', 'product_variation' ], 'post_status' => 'publish',
			's' => $request['search'], 'posts_per_page' => 20, 'paged' => (int) $request['page'],
			'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids',
		] );
		$items = [];
		foreach ( $query->posts as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || $product->is_type( [ 'variable', 'grouped', 'external' ] ) ) {
				continue;
			}
			$items[] = [
				'id' => $product->get_id(), 'label' => self::plain( $product->get_formatted_name() ),
				'price' => $product->get_price(), 'currency' => get_woocommerce_currency(), 'type' => $product->get_type(),
			];
		}
		return [ 'items' => $items, 'total' => $query->found_posts, 'total_pages' => $query->max_num_pages ];
	}
}
