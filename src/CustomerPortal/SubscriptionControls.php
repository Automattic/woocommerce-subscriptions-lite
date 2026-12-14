<?php
/** Subscriber and merchant controls for one Lite subscription. */
namespace Automattic\WooCommerce\SubscriptionsLite\CustomerPortal;

use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Admin\PageController;
use Automattic\WooCommerce\SubscriptionsLite\Admin\Formatting;
use Automattic\WooCommerce\SubscriptionsLite\Admin\SubscriptionList;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;

defined( 'ABSPATH' ) || exit;

final class SubscriptionControls {
	const POST = 'woocommerce_subscriptions_lite_manage';
	const LABELS = [
		'pause' => 'Pause', 'suspend' => 'Suspend', 'resume' => 'Resume', 'cancel' => 'Cancel subscription',
		'undo-pause' => 'Undo pause', 'undo-cancel' => 'Undo cancellation', 'skip' => 'Skip next renewal',
		'reactivate' => 'Reactivate', 'payment' => 'Change payment method', 'address' => 'Change address',
		'reissue' => 'Create pending renewal order', 'edit' => 'Edit subscription', 'renew' => 'Renew now', 'subscribe-again' => 'Subscribe again',
		'trash' => 'Move to Trash', 'restore' => 'Restore', 'delete' => 'Delete permanently',
	];

	public static function register(): void {
		\Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\StatusRegistry::register( \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\StatusRegistry::KIND_CONTRACT, 'trash' );
		add_action( 'admin_post_' . self::POST, [ self::class, 'handle_admin' ] );
		add_action( 'template_redirect', [ self::class, 'handle_account' ] );
		add_filter( 'wcsl_can_subscribe_again', static function( $allowed, $c ) { return (bool) AccountPurchase::plans( $c ); }, 10, 2 );
		add_action( 'woocommerce_order_status_changed', [ AccountPurchase::class, 'link_orders' ], 99, 1 );
		add_action( 'wp', [ self::class, 'protect_payment_method' ], 10 );
		add_action( 'wp', [ self::class, 'method_return' ], 12 );
		add_filter( 'woocommerce_my_account_my_address_description', static function( $text ) {
			if ( ! self::for_customer( get_current_user_id() ) ) { return $text; }
			return $text . ' Your subscriptions keep their own addresses. <a href="' . esc_url( wc_get_account_endpoint_url( Endpoints::LIST_ENDPOINT ) ) . '">Manage subscription addresses</a>.';
		} );
	}

	public static function url( int $id, bool $merchant ): string {
		return $merchant ? PageController::page_url( [ 'action' => 'view', 'id' => $id ] ) : ( new Endpoints() )->detail_url( $id );
	}

	public static function actions( ContractView $c, bool $merchant ): array {
		if ( Package::EXTENSION_SLUG !== $c->get_extension_slug() || 'draft' === $c->get_status() ) {
			return [];
		}
		if ( 'trash' === $c->get_status() ) {
			return $merchant ? [ 'restore', 'delete' ] : [];
		}
		$actions = SubscriptionLifecycle::available( $c, $merchant );
		$status  = $c->get_status();
		if ( $merchant ) {
			if ( in_array( $status, [ 'cancelled', 'expired' ], true ) ) {
				$actions[] = 'trash';
			} else {
				$actions[] = 'edit';
				if ( RenewalProcessor::can_renew_now( $c ) && empty( SubscriptionLifecycle::state( $c->get_id() )['pause_at'] ) ) {
					$actions[] = 'renew';
				}
			}
		} else {
			if ( in_array( $status, [ 'active', 'pauses-soon', 'pending-cancellation', 'paused', 'suspended' ], true ) ) {
				$actions[] = 'payment';
			}
			if ( in_array( $status, [ 'active', 'pauses-soon', 'paused', 'suspended', 'past-due' ], true ) ) {
				$actions[] = 'address';
			}
			if ( 'expired' === $status && AccountPurchase::plans( $c ) ) {
				$actions[] = 'subscribe-again';
			}
		}
		return array_intersect( array_unique( $actions ), array_keys( self::LABELS ) );
	}

	public static function links( ContractView $c, bool $merchant ): array {
		$links = [];
		foreach ( self::actions( $c, $merchant ) as $action ) {
			$label = 'payment' === $action && ! $c->get_payment_token_id() ? 'Add payment method' : self::LABELS[ $action ];
			$links[ $action ] = sprintf( '<a href="%s">%s</a>', esc_url( add_query_arg( 'manage', $action, self::url( $c->get_id(), $merchant ) ) . '#manage-subscription' ), esc_html( $label ) );
		}
		return $links;
	}

	public static function render( ContractView $c, bool $merchant ): void {
		$id = $c->get_id();
		$links = self::links( $c, $merchant );
		$selected = sanitize_key( $_GET['manage'] ?? '' );
		echo '<section id="manage-subscription"><h3>' . esc_html__( 'Manage subscription', 'woocommerce-subscriptions-lite' ) . '</h3>';
		$state = SubscriptionLifecycle::state( $id );
		foreach ( [ 'pause_at' => 'Pause starts', 'resume_at' => 'Resumes', 'skip_until' => 'Skipped until', 'stock_due' => 'Waiting for stock since' ] as $key => $label ) {
			if ( ! empty( $state[ $key ] ) ) {
				echo '<p>' . esc_html( $label . ': ' . Formatting::date( $state[ $key ] ) ) . '</p>';
			}
		}
		$coupon = \Automattic\WooCommerce\SubscriptionsLite\Checkout\CouponTerms::summary( $c );
		if ( '' !== $coupon ) { echo '<p>' . esc_html( $coupon ) . '</p>'; }
		$terms = ContractTerms::get_billing_terms_for( $c );
		if ( $terms && $terms->get_max_cycles() ) {
			$paid = SubscriptionLifecycle::payments_in_current_term( $id );
			echo '<p>' . esc_html( sprintf( 'Fixed term: %d of %d payments made.', $paid, $terms->get_max_cycles() ) ) . '</p>';
		}
		if ( ! empty( $state['expire_at'] ) ) { echo '<p>Expires on ' . esc_html( Formatting::date( $state['expire_at'] ) ) . '.</p>'; }
		if ( ! empty( $state['stock_products'] ) ) {
			$names = array_map( 'get_the_title', $state['stock_products'] );
			echo '<p>Waiting for stock: ' . esc_html( implode( ', ', $names ) ) . '.</p>';
		}
		if ( ! $c->get_payment_token_id() && ! in_array( $c->get_status(), [ 'expired', 'cancelled' ], true ) ) {
			echo '<p><strong>No saved payment method.</strong> Add a payment method before the next renewal.</p>';
		}
		if ( isset( $links[ $selected ] ) ) {
			self::form( $c, $merchant, $selected );
		} else {
			echo '<ul><li>' . implode( '</li><li>', $links ) . '</li></ul>';
		}
		if ( ! $merchant ) {
			self::public_notes( $id );
		}
		echo '</section>';
	}

	private static function public_notes( int $id ): void {
		$notes = [];
		for ( $offset = 0; ; $offset += 100 ) {
			$entries = Contracts::get_history( $id, [ 'limit' => 100, 'offset' => $offset ] );
			foreach ( $entries as $entry ) {
				$p = $entry->get_payload();
				if ( 'note' === $entry->get_type() && 'public' === ( $p['visibility'] ?? '' ) ) {
					$notes[] = '<p><strong>' . esc_html( Formatting::date( $entry->get_date_created_gmt() ) ) . '</strong><br>' . nl2br( esc_html( $p['text'] ) ) . '</p>';
				}
			}
			if ( count( $entries ) < 100 ) { break; }
		}
		if ( $notes ) { echo '<h3>Notes from the store</h3>' . implode( '', $notes ); }
	}

	public static function form_open( ContractView $c, bool $merchant, string $action ): void {
		echo '<form method="post" action="' . esc_url( $merchant ? admin_url( 'admin-post.php' ) : self::url( $c->get_id(), false ) ) . '">';
		wp_nonce_field( self::POST . $action . $c->get_id(), 'wcsl_nonce' );
		if ( $merchant && isset( $_GET['row'] ) ) {
			echo '<input type="hidden" name="return_list" value="1">';
			foreach ( SubscriptionList::filters( wp_unslash( $_GET ) ) as $name => $value ) { echo '<input type="hidden" name="list[' . esc_attr( $name ) . ']" value="' . esc_attr( $value ) . '">'; }
		}
		foreach ( [ 'action' => self::POST, 'contract_id' => $c->get_id(), 'command' => $action ] as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
	}

	private static function form( ContractView $c, bool $merchant, string $action ): void {
		$id = $c->get_id();
		$url = self::url( $id, $merchant );
		if ( $merchant && isset( $_GET['row'] ) ) { $url = PageController::page_url( SubscriptionList::filters( wp_unslash( $_GET ) ) ); }
		$key = sanitize_key( $_GET['review'] ?? '' );
		$draft = $key ? get_transient( self::draft_key( $key ) ) : false;
		if ( ! $draft && ! $merchant && in_array( $action, [ 'cancel', 'undo-cancel', 'skip', 'undo-pause', 'resume' ], true ) ) {
			$draft = SubscriptionReview::prepare( $c, $action, [], false );
			$key = strtolower( wp_generate_password( 24, false, false ) );
			set_transient( self::draft_key( $key ), $draft, 15 * MINUTE_IN_SECONDS );
		}
		self::form_open( $c, $merchant, $action );
		echo '<h4>' . esc_html( self::LABELS[ $action ] ) . '</h4>';
		if ( $merchant && 'skip' === $action && \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\RenewalPolicy::has_digital_item( $c ) ) {
			echo '<p>This subscription includes a digital product. Skipping gives the subscriber a cycle of free access. Pausing for one cycle also stops billing and blocks access during the pause. <a href="' . esc_url( add_query_arg( 'manage', 'pause', $url ) ) . '">Pause for one cycle instead</a></p>';
		}
		if ( is_array( $draft ) && $draft['id'] === $id && $draft['action'] === $action && $draft['merchant'] === $merchant ) {
			echo '<p>' . nl2br( esc_html( $draft['summary'] ) ) . '</p>';
			foreach ( $draft['data'] as $tid => $args ) {
				$options = $args['quote']['shipping_options'] ?? [];
				if ( count( $options ) < 2 ) { continue; }
				echo '<p><label>Shipping for #' . absint( $tid ) . ' <select required name="rates[' . absint( $tid ) . ']">';
				if ( ! empty( $args['choose_rate'] ) ) { echo '<option selected value="">Choose a shipping option</option>'; }
				foreach ( $options as $rate => $label ) { echo '<option value="' . esc_attr( $rate ) . '" ' . selected( $rate, empty( $args['choose_rate'] ) ? ( $args['quote']['shipping_lines'][0]['rate_id'] ?? '' ) : '', false ) . '>' . esc_html( html_entity_decode( $label ) ) . '</option>'; }
				echo '</select></label></p>';
			}
			if ( ! $merchant && $draft['agreement'] && Agreement::checkbox_required() ) {
				echo '<p><label><input required type="checkbox" name="checked" value="1"> ' . esc_html( Agreement::wording( 'checkbox' ) ) . '</label></p>';
			}
			echo '<input type="hidden" name="review" value="' . esc_attr( $key ) . '"><button class="button button-primary">' . esc_html( self::LABELS[ $action ] ) . '</button>';
		} else {
			if ( 'pause' === $action ) {
				echo '<label>Billing cycles to pause <input type="number" min="1" required name="cycles" value="1"></label>';
				if ( $merchant ) { echo '<p><label><input type="checkbox" name="immediate" value="1"> Start immediately</label></p>'; }
			}
			if ( $merchant && 'resume' === $action ) {
				echo '<p><label>When to resume <select required name="resume_timing"><option value="">Choose a time</option><option value="now">Now, charge today</option><option value="date">On a date</option></select></label></p>';
			}
			if ( $merchant && in_array( $action, [ 'resume', 'pause' ], true ) ) {
				echo '<p><label>Resume date (store time, optional) <input type="date" name="resume_date"></label></p>';
			}
			if ( $merchant && 'cancel' === $action ) {
				echo '<label>Effective <select name="immediate"><option value="0">End of the paid period</option><option value="1">Immediately</option></select></label>';
			}
			if ( in_array( $action, [ 'address', 'edit', 'subscribe-again' ], true ) ) {
				SubscriptionEdits::fields( $c, $action );
			}
			if ( ! $merchant && in_array( $action, [ 'payment', 'reactivate', 'subscribe-again' ], true ) ) {
				self::token_field( $c, $action );
			}
			if ( 'subscribe-again' === $action ) { AccountPurchase::fields( $c ); }
			if ( ! $merchant && in_array( $action, [ 'payment', 'address' ], true ) && count( self::for_customer( $c->get_customer_id() ) ) > 1 ) {
				echo '<p><label><input type="checkbox" name="all" value="1" ' . checked( 'payment' === $action, true, false ) . '> Apply to my other eligible subscriptions</label></p>';
			}
			echo '<p><button class="button">' . esc_html( 'address' === $action ? 'Save address' : 'Review ' . strtolower( self::LABELS[ $action ] ) ) . '</button></p>';
		}
		echo ' <a href="' . esc_url( $url ) . '">' . esc_html( 'cancel' === $action ? 'Keep subscription' : 'Go back' ) . '</a></form>';
	}

	public static function tokens( int $user ): array {
		return array_filter( \WC_Payment_Tokens::get_customer_tokens( $user ), static function( $token ) {
			return RenewalGateways::can_charge_renewals( $token->get_gateway_id() );
		} );
	}

	private static function token_field( ContractView $c, string $action ): void {
		$selected = absint( $_GET['new_method'] ?? $c->get_payment_token_id() );
		echo '<p><label>Saved payment method <select name="token" required><option value="">Choose a payment method</option>';
		foreach ( self::tokens( $c->get_customer_id() ) as $t ) {
			echo '<option value="' . absint( $t->get_id() ) . '" ' . selected( $t->get_id(), $selected, false ) . '>' . esc_html( $t->get_display_name() ) . '</option>';
		}
		echo '</select></label> <a href="' . esc_url( add_query_arg( [ 'wcsl_return' => $c->get_id(), 'manage' => $action ], wc_get_account_endpoint_url( 'add-payment-method' ) ) ) . '">Add a new payment method</a></p>';
	}

	/** Return from a successful in-account gateway setup to the same reviewed action. */
	public static function method_return(): void {
		if ( ! is_add_payment_method_page() || ! get_current_user_id() || ! WC()->session ) { return; }
		if ( isset( $_GET['wcsl_return'] ) ) {
			$id = absint( $_GET['wcsl_return'] );
			$action = sanitize_key( $_GET['manage'] ?? '' );
			$c = Contracts::get_for_customer( $id, get_current_user_id() );
			if ( $c && in_array( $action, [ 'payment', 'reactivate', 'subscribe-again' ], true ) && in_array( $action, self::actions( $c, false ), true ) ) {
				WC()->session->set( 'wcsl_method_return', [ $id, $action, get_current_user_id() ] );
			}
		} elseif ( 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			WC()->session->__unset( 'wcsl_method_return' );
		}
		$target = WC()->session->get( 'wcsl_method_return' );
		if ( ! $target || $target[2] !== get_current_user_id() || empty( $_POST['woocommerce_add_payment_method'] ) ) { return; }
		add_action( 'woocommerce_new_payment_token', static function( $token_id, $token ) use ( $target ) {
			if ( $token->get_user_id() !== $target[2] || ! RenewalGateways::can_charge_renewals( $token->get_gateway_id() ) ) { return; }
			add_filter( 'wp_redirect', static function( $location ) use ( $target, $token_id ) {
				if ( untrailingslashit( $location ) !== untrailingslashit( wc_get_account_endpoint_url( 'payment-methods' ) ) ) { return $location; }
				WC()->session->__unset( 'wcsl_method_return' );
				return add_query_arg( [ 'manage' => $target[1], 'new_method' => $token_id ], self::url( $target[0], false ) );
			} );
		}, 10, 2 );
	}

	public static function for_customer( int $customer ): array {
		$result = [];
		for ( $offset = 0; ; $offset += 100 ) {
			$rows = Contracts::list_for_customer( $customer, 100, $offset, [ 'extension_slug' => Package::EXTENSION_SLUG ] );
			foreach ( $rows as $row ) {
				if ( ! in_array( $row->get_status(), [ 'draft', 'expired', 'cancelled', 'trash' ], true ) ) { $result[ $row->get_id() ] = $row; }
			}
			if ( count( $rows ) < 100 ) { return $result; }
		}
	}

	public static function protect_payment_method(): void {
		global $wp;
		$id = absint( $wp->query_vars['delete-payment-method'] ?? 0 );
		if ( ! $id || ! get_current_user_id() || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'delete-payment-method-' . $id ) ) { return; }
		$links = [];
		foreach ( self::for_customer( get_current_user_id() ) as $c ) {
			if ( $id === $c->get_payment_token_id() ) {
				$links[] = '<a href="' . esc_url( self::url( $c->get_id(), false ) ) . '">#' . $c->get_id() . '</a>';
			}
		}
		if ( $links ) {
			wc_add_notice( 'Change the payment method on these subscriptions before removing it: ' . implode( ', ', $links ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}
	}

	public static function handle_admin(): void { self::handle( true ); }
	public static function handle_account(): void {
		if ( is_account_page() && isset( $_POST['action'] ) && self::POST === $_POST['action'] ) { self::handle( false ); }
	}

	private static function draft_key( string $key ): string {
		return 'wcsl_review_' . get_current_user_id() . '_' . $key;
	}

	private static function handle( bool $merchant ): void {
		$data = wc_clean( wp_unslash( $_POST ) );
		$id = absint( $data['contract_id'] ?? 0 );
		$action = sanitize_key( $data['command'] ?? '' );
		$c = $merchant ? Contracts::get( $id ) : Contracts::get_for_customer( $id, get_current_user_id() );
		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ! get_current_user_id() || ( $merchant && ! current_user_can( PageController::CAPABILITY ) ) || ! $c || ! wp_verify_nonce( $data['wcsl_nonce'] ?? '', self::POST . $action . $id ) ) {
			wp_die( 'This request cannot be completed.', '', [ 'response' => 403 ] );
		}
		$row = $merchant && ! empty( $data['return_list'] );
		$url = $row ? PageController::page_url( SubscriptionList::filters( (array) ( $data['list'] ?? [] ) ) ) : self::url( $id, $merchant );
		$review_url = $row ? add_query_arg( 'row', $id, $url ) : $url;
		try {
			if ( ! in_array( $action, self::actions( $c, $merchant ), true ) ) { throw new \DomainException( 'This action is unavailable for the current subscription status.' ); }
			if ( empty( $data['review'] ) ) {
				$draft = SubscriptionReview::prepare( $c, $action, $data, $merchant );
				if ( 'address' === $action && ! $merchant && ! $draft['needs_review'] ) {
					$result = SubscriptionReview::apply( $c, $draft, false );
					wc_add_notice( $result['message'], $result['changed'] ? 'success' : 'error' );
					wp_safe_redirect( $url ); exit;
				}
				$key = wp_generate_password( 24, false, false );
				$key = strtolower( $key );
				set_transient( self::draft_key( $key ), $draft, 15 * MINUTE_IN_SECONDS );
				$url = add_query_arg( [ 'manage' => $action, 'review' => $key ], $review_url );
			} else {
				$key = self::draft_key( sanitize_key( $data['review'] ) );
				$draft = get_transient( $key );
				if ( ! $draft || $id !== $draft['id'] || $action !== $draft['action'] || $merchant !== $draft['merchant'] ) { throw new \DomainException( 'This review expired. Please review the change again.' ); }
				$changed_rate = false;
				foreach ( $draft['data'] as $tid => $args ) {
					if ( ! empty( $args['choose_rate'] ) && ! isset( $args['quote']['shipping_options'][ $data['rates'][ $tid ] ?? '' ] ) ) { throw new \DomainException( 'Choose a shipping option for each delivery.' ); }
				}
				foreach ( (array) ( $data['rates'] ?? [] ) as $tid => $rate ) {
					$q = $draft['data'][ $tid ]['quote'] ?? [];
					if ( isset( $q['shipping_options'][ $rate ] ) && $rate !== ( $q['shipping_lines'][0]['rate_id'] ?? '' ) ) { $changed_rate = true; }
				}
				if ( $changed_rate ) {
					$input = $draft['input'];
					$input['rates'] = $data['rates'];
					$revised = SubscriptionReview::prepare( $c, $action, $input, $merchant );
					set_transient( $key, $revised, 15 * MINUTE_IN_SECONDS );
					wp_safe_redirect( add_query_arg( [ 'manage'=>$action, 'review'=>sanitize_key( $data['review'] ) ], $review_url ) ); exit;
				}
				if ( ! $merchant && $draft['agreement'] && Agreement::checkbox_required() && empty( $data['checked'] ) ) { throw new \DomainException( 'Please agree to the terms to continue.' ); }
				if ( ! delete_transient( $key ) ) { throw new \DomainException( 'This request was already processed.' ); }
				$result = SubscriptionReview::apply( $c, $draft, ! empty( $data['checked'] ) );
				if ( ! empty( $result['url'] ) ) { $url = $result['url']; }
				$message = $result['message'];
				$severity = $result['changed'] ? 'success' : 'error';
				if ( $merchant ) { PageController::set_flash_notice( $severity, $message ); }
				else { wc_add_notice( $message, $severity ); }
			}
		} catch ( \Throwable $e ) {
			if ( $merchant ) { PageController::set_flash_notice( 'error', $e->getMessage() ); }
			else { wc_add_notice( $e->getMessage(), 'error' ); }
		}
		wp_safe_redirect( $url );
		exit;
	}
}
