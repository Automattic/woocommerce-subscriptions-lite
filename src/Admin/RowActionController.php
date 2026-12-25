<?php
/**
 * RowActionController - the admin-post handlers behind the Renew now, Suspend and
 * Cancel actions on the subscriptions list and detail page.
 *
 * Each action POSTs to `admin-post.php`; the request entry point authenticates
 * the request (capability and a POST nonce verified with `check_admin_referer()`),
 * runs Lite's renewal ({@see RenewalProcessor::renew_now()}), suspension
 * ({@see Suspension}) or cancel ({@see Cancellation}), queues a flash notice, and
 * redirects back to the page the action was triggered from (the detail page or the
 * list), not a fixed destination. An action refused because another operation holds the
 * subscription's lock gets an "operation in progress" notice.
 *
 * The decision logic (the `handle_*` methods) is separated from the request plumbing
 * (the `*_request` methods) so its branches are testable without a request: the
 * `handle_*` methods take a plain params array and return a {@see RowActionResult}; the
 * `*_request` methods read `$_POST`, verify the nonce, run the decision, flash, and
 * redirect. The nonce is enforced at the request boundary (a hard
 * `check_admin_referer()` gate) rather than in the decision method, so it never rides
 * in a URL.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Throwable;
use WC_Order;
use WP_Error;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cancellation;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\LifecycleNotAllowedException;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post handlers for the state-mutating subscription actions.
 */
final class RowActionController {

	/**
	 * Bind the admin-post handlers. Called once from the bootstrap in an admin
	 * context.
	 */
	public static function register(): void {
		$instance = new self();
		add_action( 'admin_post_' . PageController::ACTION_RENEW_NOW, [ $instance, 'renew_now_request' ] );
		add_action( 'admin_post_' . PageController::ACTION_SUSPEND, [ $instance, 'suspend_request' ] );
		add_action( 'admin_post_' . PageController::ACTION_CANCEL, [ $instance, 'cancel_request' ] );
	}

	/**
	 * Request entry point for "Renew now": read POST, verify the nonce, run,
	 * flash, redirect.
	 */
	public function renew_now_request(): void {
		$params = [
			'contract_id'           => $this->get_posted_id( 'contract_id' ),
			'expected_status'       => $this->get_posted_status( 'expected_status' ),
			'expected_cycle_id'     => $this->get_posted_id( 'expected_cycle_id' ),
			'expected_cycle_status' => $this->get_posted_status( 'expected_cycle_status' ),
			'expected_attempt'      => $this->get_posted_id( 'expected_attempt' ),
		];
		check_admin_referer( PageController::get_renewal_nonce_action( $params ) );

		$result = $this->handle_renew_now( $params );

		$this->guard_or_flash( $result );

		wp_safe_redirect( $this->redirect_target( wp_get_referer() ) );
		exit;
	}

	/**
	 * Request entry point for "Suspend": read POST, verify the nonce, run, flash,
	 * redirect.
	 */
	public function suspend_request(): void {
		$contract_id = $this->get_posted_id( 'contract_id' );
		check_admin_referer( PageController::ACTION_SUSPEND . '_' . $contract_id );

		$result = $this->handle_suspend( [ 'contract_id' => $contract_id ] );

		$this->guard_or_flash( $result );

		wp_safe_redirect( $this->redirect_target( wp_get_referer() ) );
		exit;
	}

	/**
	 * Request entry point for "Cancel": read POST, verify the nonce, run, flash,
	 * redirect.
	 */
	public function cancel_request(): void {
		$contract_id = $this->get_posted_id( 'contract_id' );
		check_admin_referer( PageController::ACTION_CANCEL . '_' . $contract_id );

		$result = $this->handle_cancel( [ 'contract_id' => $contract_id ] );

		$this->guard_or_flash( $result );

		wp_safe_redirect( $this->redirect_target( wp_get_referer() ) );
		exit;
	}

	/**
	 * Accept only a positive decimal id that round-trips without truncation.
	 *
	 * @param string $field POST field name.
	 */
	private function get_posted_id( string $field ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- exact integer check below, then nonce verification.
		$value = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';

		return is_string( $value ) && (int) $value > 0 && (string) (int) $value === $value ? (int) $value : 0;
	}

	/**
	 * Reject a malformed status instead of changing the value bound to the nonce.
	 *
	 * @param string $field POST field name.
	 */
	private function get_posted_status( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- exact key check below, then nonce verification.
		$value = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';

		return is_string( $value ) && sanitize_key( $value ) === $value ? $value : '';
	}

	/**
	 * Decide and perform a "Renew now".
	 *
	 * Guard order: capability, then a valid contract id, then Lite's renewal. A null
	 * return means the renewal was not processable - the contract is awaiting a payment
	 * confirmation, inactive, or has no billing chain - surfaced as an info outcome, not
	 * an error. A throwable is logged in full and surfaced as a generic error outcome
	 * rather than a fatal or a leaked internal message.
	 *
	 * @param array<string, mixed> $params Contract id, expected status, cycle id, cycle status and manual attempt.
	 * @return RowActionResult The outcome.
	 */
	public function handle_renew_now( array $params ): RowActionResult {
		$contract_id = is_int( $params['contract_id'] ?? null ) ? $params['contract_id'] : 0;

		$denied = $this->authorize( $contract_id );
		if ( null !== $denied ) {
			return $denied;
		}

		$status       = $params['expected_status'] ?? null;
		$cycle_id     = $params['expected_cycle_id'] ?? null;
		$cycle_status = $params['expected_cycle_status'] ?? null;
		$attempt      = $params['expected_attempt'] ?? null;
		if ( ! is_string( $status ) || ! isset( SubscriptionStatuses::get_labels()[ $status ] )
			|| ! is_int( $attempt ) || $attempt <= 0
			|| ! is_int( $cycle_id ) || $cycle_id <= 0
			|| ! is_string( $cycle_status ) || ! CycleStatus::is_registered( $cycle_status ) ) {
			return RowActionResult::invalid_input( __( 'Invalid renewal details. Reload the subscription and try again.', 'woocommerce-subscriptions-lite' ) );
		}

		try {
			$order = ( new RenewalProcessor() )->renew_now( $contract_id, $status, $cycle_id, $cycle_status, $attempt );
		} catch ( ContractLockedException $e ) {
			$order = HeldLocks::get_refused_conflict( $e );
		} catch ( Throwable $e ) {
			$this->log_failure( 'renew', $contract_id, $e );
			return RowActionResult::failed(
				__( 'Renewal could not be processed. Check the WooCommerce logs for details.', 'woocommerce-subscriptions-lite' )
			);
		}

		if ( $order instanceof WP_Error ) {
			return self::get_lock_conflict_result( $order );
		}

		if ( null === $order && self::renewal_order_build_failed( $contract_id ) ) {
			return RowActionResult::failed(
				sprintf(
					/* translators: %d: subscription number. */
					__( 'The renewal order for subscription #%d could not be built. The subscription is past due. Check the WooCommerce logs, fix the cause and renew it again.', 'woocommerce-subscriptions-lite' ),
					$contract_id
				)
			);
		}

		if ( null === $order ) {
			return RowActionResult::info(
				sprintf(
					/* translators: %d: subscription number. */
					__( 'Renewal skipped for subscription #%d. Reload the subscription to check its current status.', 'woocommerce-subscriptions-lite' ),
					$contract_id
				)
			);
		}

		return $this->renewal_outcome( $order, $contract_id );
	}

	/**
	 * Whether the contract's newest renewal failed because its order could not be built.
	 *
	 * @param int $contract_id Contract id.
	 */
	private static function renewal_order_build_failed( int $contract_id ): bool {
		$head = Cycles::get_latest( $contract_id );

		return null !== $head && CycleStatus::FAILED === $head->get_status() && RenewalProcessor::REASON_ORDER_BUILD_FAILED === $head->get_reason();
	}

	/**
	 * Report what a Renew now actually did, read off the renewal order's status.
	 *
	 * @param WC_Order $order       The renewal order.
	 * @param int      $contract_id Subscription number.
	 */
	private function renewal_outcome( WC_Order $order, int $contract_id ): RowActionResult {
		$fresh    = wc_get_order( $order->get_id() );
		$order    = $fresh instanceof WC_Order ? $fresh : $order;
		$order_id = (int) $order->get_id();

		if ( $order->is_paid() ) {
			return RowActionResult::success(
				/* translators: 1: renewal order number, 2: subscription number. */
				sprintf( __( 'Renewal order #%1$d for subscription #%2$d was paid.', 'woocommerce-subscriptions-lite' ), $order_id, $contract_id )
			);
		}

		if ( $order->has_status( OrderStatus::FAILED ) ) {
			return RowActionResult::failed(
				/* translators: 1: renewal order number, 2: subscription number. */
				sprintf( __( 'Renewal order #%1$d for subscription #%2$d could not be charged. The subscription is past due.', 'woocommerce-subscriptions-lite' ), $order_id, $contract_id )
			);
		}

		if ( $order->has_status( OrderStatus::ON_HOLD ) ) {
			return RowActionResult::info(
				/* translators: 1: renewal order number, 2: subscription number. */
				sprintf( __( 'Renewal order #%1$d for subscription #%2$d awaits the payment gateway\'s confirmation.', 'woocommerce-subscriptions-lite' ), $order_id, $contract_id )
			);
		}

		return RowActionResult::info(
			/* translators: 1: renewal order number, 2: subscription number. */
			sprintf( __( 'Renewal order #%1$d for subscription #%2$d awaits the customer\'s payment.', 'woocommerce-subscriptions-lite' ), $order_id, $contract_id )
		);
	}

	/**
	 * Decide and perform an immediate "Suspend".
	 *
	 * Guard order: capability, then a valid contract id, then the suspension. A status
	 * it does not allow (the subscription changed since the page was loaded) is a notice,
	 * not a logged failure. Any other throwable is logged in full and surfaced as a
	 * generic error outcome.
	 *
	 * @param array<string, mixed> $params Request params: `contract_id`.
	 * @return RowActionResult The outcome.
	 */
	public function handle_suspend( array $params ): RowActionResult {
		$contract_id = is_int( $params['contract_id'] ?? null ) ? $params['contract_id'] : 0;

		$denied = $this->authorize( $contract_id );
		if ( null !== $denied ) {
			return $denied;
		}

		try {
			$suspended = ( new Suspension() )->suspend( $contract_id );
		} catch ( LifecycleNotAllowedException $e ) {
			return RowActionResult::failed( __( 'Only an active subscription can be suspended.', 'woocommerce-subscriptions-lite' ) );
		} catch ( ContractLockedException $e ) {
			$suspended = HeldLocks::get_refused_conflict( $e );
		} catch ( Throwable $e ) {
			$this->log_failure( 'suspend', $contract_id, $e );
			return RowActionResult::failed(
				__( 'The subscription could not be suspended. Check the WooCommerce logs for details.', 'woocommerce-subscriptions-lite' )
			);
		}

		if ( $suspended instanceof WP_Error ) {
			return self::get_lock_conflict_result( $suspended );
		}

		if ( null === $suspended ) {
			return RowActionResult::failed( __( 'Subscription not found.', 'woocommerce-subscriptions-lite' ) );
		}

		return RowActionResult::success(
			sprintf(
				/* translators: %d: subscription number. */
				__( 'Subscription #%d suspended.', 'woocommerce-subscriptions-lite' ),
				$contract_id
			)
		);
	}

	/**
	 * Decide and perform an immediate "Cancel".
	 *
	 * Guard order: capability, then a valid contract id, then the cancel. A null
	 * return means no such contract - surfaced as an error. A throwable (including a
	 * status the cancel does not allow) is logged in full and surfaced as a generic
	 * error outcome rather than a fatal or a leaked internal message.
	 *
	 * @param array<string, mixed> $params Request params: `contract_id`.
	 * @return RowActionResult The outcome.
	 */
	public function handle_cancel( array $params ): RowActionResult {
		$contract_id = is_int( $params['contract_id'] ?? null ) ? $params['contract_id'] : 0;

		$denied = $this->authorize( $contract_id );
		if ( null !== $denied ) {
			return $denied;
		}

		try {
			$cancelled = ( new Cancellation() )->cancel( $contract_id );
		} catch ( ContractLockedException $e ) {
			$cancelled = HeldLocks::get_refused_conflict( $e );
		} catch ( Throwable $e ) {
			$this->log_failure( 'cancel', $contract_id, $e );
			return RowActionResult::failed(
				__( 'The subscription could not be cancelled. Check the WooCommerce logs for details.', 'woocommerce-subscriptions-lite' )
			);
		}

		if ( $cancelled instanceof WP_Error ) {
			return self::get_lock_conflict_result( $cancelled );
		}

		if ( null === $cancelled ) {
			return RowActionResult::failed( __( 'Subscription not found.', 'woocommerce-subscriptions-lite' ) );
		}

		return RowActionResult::success(
			sprintf(
				/* translators: %d: subscription number. */
				__( 'Subscription #%d cancelled.', 'woocommerce-subscriptions-lite' ),
				$contract_id
			)
		);
	}

	/**
	 * The notice for an action refused because another operation holds the contract's lock:
	 * a retry hint naming the operation, not an error.
	 *
	 * @param WP_Error $conflict The lock conflict.
	 */
	private static function get_lock_conflict_result( WP_Error $conflict ): RowActionResult {
		return RowActionResult::info( $conflict->get_error_message() . ' ' . __( 'Try again shortly.', 'woocommerce-subscriptions-lite' ) );
	}

	/**
	 * Shared capability + id guard. Returns a denied result, or null when the
	 * request may proceed. The nonce is enforced separately at the request
	 * boundary via `check_admin_referer()`.
	 *
	 * @param int $contract_id Target contract id.
	 * @return RowActionResult|null Denied outcome, or null to proceed.
	 */
	private function authorize( int $contract_id ): ?RowActionResult {
		if ( ! current_user_can( PageController::CAPABILITY ) ) {
			return RowActionResult::forbidden( __( 'You do not have permission to manage subscriptions.', 'woocommerce-subscriptions-lite' ) );
		}

		if ( $contract_id <= 0 ) {
			return RowActionResult::failed( __( 'Subscription not found.', 'woocommerce-subscriptions-lite' ) );
		}

		return null;
	}

	/**
	 * Log a failed action with its full exception for the merchant to inspect.
	 *
	 * @param string    $action      `renew`, `suspend` or `cancel`.
	 * @param int       $contract_id Target contract id.
	 * @param Throwable $e           The caught exception.
	 */
	private function log_failure( string $action, int $contract_id, Throwable $e ): void {
		wc_get_logger()->error(
			sprintf( 'Admin subscription %1$s failed for #%2$d: %3$s', $action, $contract_id, $e->getMessage() ),
			[
				'source'      => Package::EXTENSION_SLUG,
				'contract_id' => $contract_id,
				'exception'   => $e,
			]
		);
	}

	/**
	 * A forbidden outcome halts with a 403; anything else flashes for the next
	 * render. Keeps the capability refusal an explicit hard stop while other
	 * outcomes round-trip through the list page's notice.
	 *
	 * @param RowActionResult $result The decided outcome.
	 */
	private function guard_or_flash( RowActionResult $result ): void {
		if ( $result->is_forbidden() ) {
			wp_die( esc_html( $result->message() ), '', [ 'response' => 403 ] );
		}

		PageController::set_flash_notice( $result->type(), $result->message() );
	}

	/**
	 * Where to send the merchant back after an action: the page the action was
	 * triggered from - the detail page or the list - so an action on the
	 * detail page returns there instead of bouncing to the list. The origin is the
	 * `_wp_http_referer` the action form carries (added by `wp_nonce_field()`), read
	 * via `wp_get_referer()`; it falls back to the list when no local referer is
	 * available. The caller passes the result through `wp_safe_redirect()`, which
	 * enforces the same-host restriction.
	 *
	 * @param string|false $referer The submitted referer (from `wp_get_referer()`).
	 * @return string The redirect URL.
	 */
	private function redirect_target( $referer ): string {
		return is_string( $referer ) && '' !== $referer ? $referer : PageController::page_url();
	}
}
