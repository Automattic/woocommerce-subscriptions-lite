<?php
/**
 * CustomerActions - the customer's lifecycle actions on the engine's contract action endpoint.
 *
 * Registers Lite lifecycle commands for contracts managed through
 * `wc/v3/subscriptions-engine/contracts/{id}/action`. The engine's `manage_subscription_contract`
 * capability lets the contract's customer and store managers run them; drafts stay hidden from
 * customers, for reads (`read_subscription_contract`) too. Availability follows {@see CustomerActionRules}.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Lifecycle
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractActions;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionControls;
use Automattic\WooCommerce\SubscriptionsLite\CustomerPortal\SubscriptionReview;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\CustomerVisibility;
use Automattic\WooCommerce\SubscriptionsLite\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the customer contract actions.
 */
final class CustomerActions {

	/**
	 * The engine capability for acting on one contract.
	 */
	private const MANAGE_CAPABILITY = 'manage_subscription_contract';

	/**
	 * The engine capability for reading one contract.
	 */
	private const READ_CAPABILITY = 'read_subscription_contract';

	/** Keep the reviewed terms, payment and agreement under one contract lock. */
	private static function apply_customer_payment( ContractView $contract, string $action, array $input ) {
		$id   = $contract->get_id();
		$lock = null;
		try {
			$token  = $input['payment_token_id'] ?? $contract->get_payment_token_id();
			$review = SubscriptionReview::prepare( $contract, $action, [ 'token' => $token ], false );
			$lock   = HeldLocks::acquire( $id, 'lifecycle-action' );
			if ( ! $lock ) {
				return HeldLocks::get_conflict( $id ) ?? SubscriptionLifecycle::error();
			}

			$current = Contracts::get_for_customer( $id, get_current_user_id() );
			if ( ! $current || ! SubscriptionReview::matches( $current, $review ) ) {
				return SubscriptionLifecycle::error( __( 'This subscription changed. Review it again.', 'woocommerce-subscriptions-lite' ) );
			}

			$total = $current->get_billing_total();
			$terms = Agreement::change_record( $action, $review['summary'], SubscriptionControls::LABELS[ $action ], ! empty( $input['checked'] ), $total, $total );
			$terms['surface'] = 'rest';
			$args = $review['data'][ $id ];
			$args['consent_record'] = $terms;
			$args['agreement'] = $review['summary'];
			$result = SubscriptionLifecycle::act( $id, $action, $args, false );
			if ( ! is_wp_error( $result ) && 'resume' === $action ) {
				History::add( $result, 'agreement', [ 'payload' => [ 'agreement' => $terms ] ] );
			}
			return $result;
		} catch ( \DomainException $error ) {
			return SubscriptionLifecycle::error( $error->getMessage() );
		} finally {
			if ( $lock ) {
				HeldLocks::release( $lock );
			}
		}
	}

	/**
	 * Register the actions on `init` and the draft rule. Called once from the bootstrap.
	 */
	public static function register(): void {
		add_action( 'init', [ self::class, 'register_actions' ] );
		add_filter( 'map_meta_cap', [ self::class, 'hide_drafts_from_customers' ], 20, 4 );
	}

	/**
	 * Register status-specific lifecycle actions with the engine.
	 */
	public static function register_actions(): void {
		foreach ( [ 'pause', 'undo-pause', 'skip', 'suspend', 'resume', 'cancel', 'undo-cancel', 'reactivate', 'reissue' ] as $action ) {
			ContractActions::register(
				Package::EXTENSION_SLUG,
				$action,
				[
					'description' => sprintf( __( 'Apply the %s action to this subscription.', 'woocommerce-subscriptions-lite' ), $action ),
					'permission' => self::MANAGE_CAPABILITY,
					'args' => [
						'cycles' => [ 'type' => 'integer', 'minimum' => 1 ],
						'immediate' => [ 'type' => 'boolean' ],
						'resume_gmt' => [ 'type' => 'string' ],
						'payment_token_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'checked' => [ 'type' => 'boolean' ],
						'confirmed' => [ 'type' => 'boolean' ],
					],
					'is_available' => static function ( ContractView $c ) use ( $action ): bool {
						return in_array( $action, SubscriptionLifecycle::available( $c, current_user_can( 'manage_woocommerce' ) ), true );
					},
					'callback' => static function ( ContractView $c, array $args ) use ( $action ) {
						if ( in_array( $action, [ 'cancel', 'reactivate', 'suspend', 'resume', 'reissue' ], true ) && empty( $args['confirmed'] ) ) {
							return SubscriptionLifecycle::error( __( 'Confirm this change first.', 'woocommerce-subscriptions-lite' ) );
						}
						$merchant = current_user_can( 'manage_woocommerce' );
						if ( $merchant && 'resume' === $action && empty( $args['immediate'] ) && empty( $args['resume_gmt'] ) ) {
							return SubscriptionLifecycle::error( __( 'Choose whether to resume now or on a date.', 'woocommerce-subscriptions-lite' ) );
						}
						if ( ! $merchant && in_array( $action, [ 'resume', 'reactivate' ], true ) ) {
							$result = self::apply_customer_payment( $c, $action, $args );
						} else {
							$result = SubscriptionLifecycle::act( $c->get_id(), $action, $args, $merchant );
						}
						if ( is_wp_error( $result ) ) {
							return new \WP_Error( $result->get_error_code(), $result->get_error_message(), [ 'status' => 409 ] );
						}
						return $result;
					},
				]
			);
		}
	}

	/**
	 * Keep Lite drafts from customers: reading or managing one needs `manage_woocommerce`, even for
	 * its customer.
	 *
	 * @param mixed $caps    Primitive capabilities so far.
	 * @param mixed $cap     Capability being checked.
	 * @param mixed $user_id User id.
	 * @param mixed $args    Extra `current_user_can()` arguments; the first is the contract.
	 * @return mixed
	 */
	public static function hide_drafts_from_customers( $caps, $cap, $user_id, $args ) {
		$contract = in_array( $cap, [ self::READ_CAPABILITY, self::MANAGE_CAPABILITY ], true ) && is_array( $args ) ? ( $args[0] ?? null ) : null;
		// The slug guard is load-bearing: `is_visible()` is false for every other extension's
		// contract, so without it those contracts would be locked away from their customers.
		if ( ! $contract instanceof ContractView
			|| Package::EXTENSION_SLUG !== $contract->get_extension_slug()
			|| CustomerVisibility::is_visible( $contract ) ) {
			return $caps;
		}

		return [ 'manage_woocommerce' ];
	}

}
