<?php
/**
 * PageController - the WooCommerce > Subscriptions admin page.
 *
 * Registers the submenu under WooCommerce, enqueues the page's script and
 * stylesheet, and dispatches between the list view and the contract detail view.
 * It also owns the per-user flash-notice plumbing the row-action handlers post
 * their outcomes through, the action forms both views offer, and the
 * URL/action-name constants shared with those handlers.
 *
 * Reads go through the engine's public API; this class touches no engine internals.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsLite\Contracts\SubscriptionStatuses;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cancellation;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Admin page controller for the subscriptions list + detail views.
 *
 * Static, no instance state. Render path:
 *
 *   admin_menu        -> register_menu()
 *   admin_print_styles-<hook> -> enqueue_assets()
 *   render            -> render_page() -> list view | DetailRenderer::render()
 */
final class PageController {

	/**
	 * Capability required to view and act on subscriptions.
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Page slug for `?page=...` and the submenu id.
	 */
	const PAGE_SLUG = 'wc-subscriptions-lite';

	/**
	 * `admin-post.php` action for the "Renew now" row action.
	 */
	const ACTION_RENEW_NOW = 'woocommerce_subscriptions_lite_renew_now';

	/**
	 * `admin-post.php` action for the "Suspend" row action.
	 */
	const ACTION_SUSPEND = 'woocommerce_subscriptions_lite_suspend_admin';

	/**
	 * `admin-post.php` action for the "Cancel" row action.
	 */
	const ACTION_CANCEL = 'woocommerce_subscriptions_lite_cancel_admin';

	/**
	 * `admin-post.php` action for the "Add note" form in the History box.
	 */
	const ACTION_ADD_NOTE = 'woocommerce_subscriptions_lite_add_note';

	/**
	 * Default number of subscriptions shown on the list view.
	 */
	const PER_PAGE = 20;

	/**
	 * Bind the admin page to WordPress. Called once from the bootstrap in an
	 * admin context. Idempotent at the registration level.
	 */
	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'register_menu' ] );
	}

	/**
	 * Register the submenu under the WooCommerce top-level menu.
	 *
	 * Hooked on `admin_menu` so it runs after WooCommerce has set up its menu
	 * root. Enqueues assets via the page-specific `admin_print_styles-<hook>`,
	 * so other admin screens do not load them; the product edit screens
	 * enqueue them on their own.
	 */
	public static function register_menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Subscriptions', 'woocommerce-subscriptions-lite' ),
			__( 'Subscriptions', 'woocommerce-subscriptions-lite' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			[ self::class, 'render_page' ]
		);

		if ( false !== $hook ) {
			add_action( 'admin_print_styles-' . $hook, [ self::class, 'enqueue_assets' ] );
			add_action( 'load-' . $hook, [ self::class, 'on_load' ] );
		}
	}

	/**
	 * Page-load setup. For the detail view, hands off to {@see DetailRenderer}
	 * to register meta boxes, the columns screen option, and the postbox script
	 * before the screen renders. The list view needs no load-time setup.
	 */
	public static function on_load(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view routing.
		$view_action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : '';
		if ( 'view' !== $view_action ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view routing.
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		DetailRenderer::setup( $id );
	}

	/**
	 * Enqueue the admin script and stylesheet. Runs only on this page's screen and, through
	 * {@see ProductPlansPanel::enqueue_assets()}, on the product edit screens.
	 *
	 * Loads the compiled assets from `build/` (built by wp-scripts) and versions
	 * them from the generated asset manifest. The script drives the confirmation
	 * dialog ({@see self::render_confirm_dialog()}). The stylesheet's
	 * `woocommerce_admin_styles` dependency pulls in WooCommerce's order-status
	 * badge chrome - WooCommerce registers that handle on every admin page but
	 * only enqueues it on its own screens, so naming it here loads it on this
	 * screen too, with our overrides layered on top.
	 */
	public static function enqueue_assets(): void {
		$asset_path = Package::get_path() . '/build/scripts/admin-php.asset.php';
		$asset      = is_readable( $asset_path ) ? (array) include $asset_path : [];
		$version    = isset( $asset['version'] ) ? (string) $asset['version'] : Package::get_version();

		wp_enqueue_script(
			'wc-subscriptions-lite-admin-php',
			Package::get_url() . '/build/scripts/admin-php.js',
			isset( $asset['dependencies'] ) ? (array) $asset['dependencies'] : [],
			$version,
			true
		);

		// @wordpress/scripts extracts the SCSS imported from the admin entry to
		// `style-admin-php.css` (the `style-` prefix is its convention for an entry's
		// stylesheet); the matching `style-admin-php-rtl.css` is picked up via the
		// `rtl` style data below.
		wp_enqueue_style(
			'wc-subscriptions-lite-admin-php',
			Package::get_url() . '/build/scripts/style-admin-php.css',
			[ 'woocommerce_admin_styles' ],
			$version
		);
		wp_style_add_data( 'wc-subscriptions-lite-admin-php', 'rtl', 'replace' );
	}

	/**
	 * Build a URL to this page, optionally merging query args.
	 *
	 * @param array<string, scalar> $args Extra `?key=value` pairs.
	 */
	public static function page_url( array $args = [] ): string {
		$args = array_merge( [ 'page' => self::PAGE_SLUG ], $args );
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Offer renewal only for the cycle used to check eligibility.
	 *
	 * @param ContractView $contract Subscription on the list or detail screen.
	 */
	public static function get_renewal_form( ContractView $contract ): string {
		if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug()
			|| ! in_array( $contract->get_status(), [ ContractStatus::ACTIVE, ContractStatus::PAST_DUE ], true ) ) {
			return '';
		}

		try {
			$head = Cycles::get_latest( $contract->get_id() );
			if ( ! RenewalProcessor::can_renew_now( $contract, $head ) ) {
				return '';
			}

			return self::action_form( self::ACTION_RENEW_NOW, $contract, __( 'Renew now', 'woocommerce-subscriptions-lite' ), 'button-link', '', '', $head );
		} catch ( Throwable $e ) {
			wc_get_logger()->error(
				'Admin renewal form could not be loaded for #' . $contract->get_id() . ': ' . $e->getMessage(),
				[
					'source'    => Package::EXTENSION_SLUG,
					'exception' => $e,
				]
			);
			return '';
		}
	}

	/**
	 * Offer an immediate suspension of an active subscription.
	 *
	 * @param ContractView $contract Subscription on the list or detail screen.
	 */
	public static function get_suspend_form( ContractView $contract ): string {
		if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug() || ! Suspension::can_suspend( $contract->get_status() ) ) {
			return '';
		}

		return self::action_form(
			self::ACTION_SUSPEND,
			$contract,
			__( 'Suspend', 'woocommerce-subscriptions-lite' ),
			'button-link',
			/* translators: %d: subscription number. */
			sprintf( __( 'This suspends subscription #%d immediately. It will not renew while it is suspended.', 'woocommerce-subscriptions-lite' ), $contract->get_id() ),
			__( 'Suspend subscription', 'woocommerce-subscriptions-lite' )
		);
	}

	/**
	 * Offer an immediate cancellation where the status allows. A subscription whose
	 * status is hidden from the screens (a draft) gets no form.
	 *
	 * @param ContractView $contract Subscription on the list or detail screen.
	 */
	public static function get_cancel_form( ContractView $contract ): string {
		$status = $contract->get_status();
		if ( Package::EXTENSION_SLUG !== $contract->get_extension_slug()
			|| ! isset( SubscriptionStatuses::get_labels()[ $status ] )
			|| ! Cancellation::can_cancel( $status ) ) {
			return '';
		}

		return self::action_form(
			self::ACTION_CANCEL,
			$contract,
			__( 'Cancel', 'woocommerce-subscriptions-lite' ),
			'button-link wc-subs-lite-cancel-link',
			/* translators: %d: subscription number. */
			sprintf( __( 'Cancel subscription #%d immediately? This cannot be undone.', 'woocommerce-subscriptions-lite' ), $contract->get_id() ),
			__( 'Cancel subscription', 'woocommerce-subscriptions-lite' )
		);
	}

	/**
	 * Bind the request to the exact subscription and billing cycle the merchant saw.
	 *
	 * @param array{contract_id: int, expected_status: string, expected_cycle_id: int, expected_cycle_status: string, expected_attempt: int} $params Renewal form fields.
	 */
	public static function get_renewal_nonce_action( array $params ): string {
		return sprintf(
			'%s_%d:%s:%d:%s:%d',
			self::ACTION_RENEW_NOW,
			$params['contract_id'],
			$params['expected_status'],
			$params['expected_cycle_id'],
			$params['expected_cycle_status'],
			$params['expected_attempt']
		);
	}

	/**
	 * Self-contained POST form for a state change on the list or detail screen. The button's
	 * accessible name adds the subscription number, since every list row repeats the label.
	 *
	 * @param string         $action         One of the ACTION_* constants.
	 * @param ContractView   $contract       Target subscription.
	 * @param string         $label          Translated button label.
	 * @param string         $button_class   CSS classes for the button.
	 * @param string         $confirm        Confirmation prompt, or '' for none.
	 * @param string         $confirm_button Label of the prompt's confirm button; required with a prompt.
	 * @param CycleView|null $renewal_cycle  Displayed billing cycle, for Renew now only.
	 */
	private static function action_form( string $action, ContractView $contract, string $label, string $button_class, string $confirm, string $confirm_button, ?CycleView $renewal_cycle = null ): string {
		$fields       = [ 'contract_id' => $contract->get_id() ];
		$nonce_action = $action . '_' . $contract->get_id();
		if ( null !== $renewal_cycle ) {
			$fields['expected_status']       = $contract->get_status();
			$fields['expected_cycle_id']     = $renewal_cycle->get_id();
			$fields['expected_cycle_status'] = $renewal_cycle->get_status();
			$fields['expected_attempt']      = RenewalProcessor::get_next_manual_attempt( $contract->get_id() );
			$nonce_action                    = self::get_renewal_nonce_action( $fields );
		}

		$inputs = wp_nonce_field( $nonce_action, '_wpnonce', true, false );
		foreach ( [ 'action' => $action ] + $fields as $name => $value ) {
			$inputs .= sprintf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $name ), esc_attr( (string) $value ) );
		}

		/* translators: 1: action, such as "Suspend", 2: subscription number. */
		$accessible_name = sprintf( __( '%1$s: subscription #%2$d', 'woocommerce-subscriptions-lite' ), $label, $contract->get_id() );

		return sprintf(
			'<form class="wc-subs-lite-action-form" method="post" action="%1$s"%2$s>%3$s<button type="submit" class="%4$s" aria-label="%5$s">%6$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			'' !== $confirm ? sprintf( ' data-wcsl-confirm="%1$s" data-wcsl-confirm-button="%2$s"', esc_attr( $confirm ), esc_attr( $confirm_button ) ) : '',
			$inputs,
			esc_attr( $button_class ),
			esc_attr( $accessible_name ),
			esc_html( $label )
		);
	}

	/**
	 * Top-level page dispatcher. Renders the detail view for
	 * `?action=view&id=N`, the list view otherwise.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view subscriptions.', 'woocommerce-subscriptions-lite' ),
				'',
				[ 'response' => 403 ]
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view routing.
		$view_action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( (string) $_GET['action'] ) ) : '';

		if ( 'view' === $view_action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view routing.
			$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
			DetailRenderer::render( $id );
		} else {
			self::render_list_view();
		}

		// One dialog serves the Suspend and Cancel links on both views.
		self::render_confirm_dialog();
	}

	/**
	 * Render the list view: heading, flash notice, then the list table.
	 */
	private static function render_list_view(): void {
		$table = new SubscriptionsListTable();
		$table->prepare_items();

		?>
		<div class="wrap wc-subs-lite-admin wc-subs-lite-subscriptions-list">
			<h1 class="wp-heading-inline">
				<?php esc_html_e( 'Subscriptions', 'woocommerce-subscriptions-lite' ); ?>
			</h1>
			<hr class="wp-header-end" />

			<?php self::render_flash_notice(); ?>

			<?php if ( $table->has_load_error() ) : ?>
				<div class="notice notice-error">
					<p><?php esc_html_e( 'Subscriptions could not be loaded. Check the WooCommerce logs for details.', 'woocommerce-subscriptions-lite' ); ?></p>
				</div>
			<?php endif; ?>

			<?php $table->views(); ?>

			<?php
			// The search box is its own GET form ABOVE the table, carrying the page
			// slug and the active status view. The table is left unwrapped so the
			// per-row action POST forms are never nested inside a GET form
			// (invalid HTML). Sort, pagination and view links are query-arg links, so
			// they carry the search/status state without a wrapping form.
			//
			// WP_List_Table::search_box() renders nothing when the current view has no
			// rows and no active search, so the form is emitted only when it will hold
			// a visible field - a genuinely empty view (e.g. Expired with zero rows and
			// no search) shows no search box, matching the orders screen. The merchant
			// searches from a non-empty view (All).
			$status     = $table->current_status();
			$has_search = '' !== self::current_search_term();
			if ( $table->has_items() || $has_search ) :
				?>
				<form method="get" class="wc-subs-lite-search-form">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
					<?php if ( '' !== $status ) : ?>
						<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>" />
					<?php endif; ?>
					<?php $table->search_box( __( 'Search subscriptions', 'woocommerce-subscriptions-lite' ), 'subscription' ); ?>
				</form>
				<?php
			endif;
			?>

			<?php $table->display(); ?>
		</div>
		<?php
	}

	/**
	 * Render any pending flash notice for the current user, then clear it.
	 *
	 * Public so {@see DetailRenderer} can surface notices from its own render
	 * path without duplicating the transient read.
	 */
	public static function render_flash_notice(): void {
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return;
		}

		$notice = get_transient( self::notice_key( $user_id ) );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( self::notice_key( $user_id ) );

		$type  = isset( $notice['type'] ) ? (string) $notice['type'] : 'info';
		$class = 'error' === $type ? 'notice notice-error' : ( 'success' === $type ? 'notice notice-success' : 'notice notice-info' );

		printf(
			'<div class="%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( (string) $notice['message'] )
		);
	}

	/**
	 * Stash a one-shot notice for the current user, read on the next render.
	 *
	 * @param string $type    `success`, `error`, or `info`.
	 * @param string $message Translated message text.
	 */
	public static function set_flash_notice( string $type, string $message ): void {
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return;
		}
		set_transient(
			self::notice_key( $user_id ),
			[
				'type'    => $type,
				'message' => $message,
			],
			60
		);
	}

	/**
	 * Transient key for a user's pending flash notice.
	 *
	 * @param int $user_id User id.
	 */
	private static function notice_key( int $user_id ): string {
		return 'woocommerce_subscriptions_lite_admin_notice_' . $user_id;
	}

	/**
	 * The trimmed list search term from the request, or '' - used to decide whether
	 * the search form has anything to render on an otherwise empty view.
	 */
	private static function current_search_term(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list search.
		return isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) ) : '';
	}

	/**
	 * The confirmation dialog of the action forms that carry a prompt.
	 *
	 * `client/admin-php/confirm-dialog.js` fills it from the submitted form's
	 * `data-wcsl-confirm` and `data-wcsl-confirm-button`, and submits the form once
	 * the merchant confirms. "Go back" comes first, so the dialog opens with the
	 * safe choice focused. Without JavaScript the forms submit directly.
	 */
	private static function render_confirm_dialog(): void {
		?>
		<dialog class="wc-subs-lite-confirm-dialog" aria-labelledby="woocommerce_subscriptions_lite_confirm_message">
			<p id="woocommerce_subscriptions_lite_confirm_message" data-wcsl-confirm-message></p>
			<div class="wc-subs-lite-confirm-dialog-actions">
				<button type="button" class="button" data-wcsl-confirm-back><?php esc_html_e( 'Go back', 'woocommerce-subscriptions-lite' ); ?></button>
				<button type="button" class="button button-primary" data-wcsl-confirm-submit></button>
			</div>
		</dialog>
		<?php
	}
}
