<?php
/**
 * ProductPlansPanel - the "Subscriptions" tab on the product edit screen.
 *
 * Lets the merchant choose per product whether it sells one-time only (the
 * default) or on the storewide selling plans - all of them, or a selected
 * subset - with one-time purchase optionally allowed alongside. The panel is
 * PHP-rendered in the standard WooCommerce product-data metabox; a small
 * vanilla script (client/admin-php/product-plans-panel.js) toggles section
 * visibility and keeps the select-all header checkbox and the
 * empty-selection warning in sync with the row checkboxes.
 *
 * Applicability is Lite-owned: reads and writes go through Lite's
 * {@see \Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore},
 * and the plans list comes from the engine's public
 * {@see \Automattic\WooCommerce\SubscriptionsEngine\Api\Plans} plan
 * read. The store validates writes (product type, plan ownership) and its
 * rejection surfaces as a product-screen admin error via
 * WC_Admin_Meta_Boxes::add_error().
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use InvalidArgumentException;
use RuntimeException;
use WC_Admin_Meta_Boxes;
use WC_Product;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanOrder;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;

defined( 'ABSPATH' ) || exit;

/**
 * Product-data tab, panel render, and save for per-product plan applicability.
 */
final class ProductPlansPanel {

	/**
	 * Capability required to change a product's plan applicability.
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Product-data tab id.
	 */
	const TAB_ID = 'woocommerce_subscriptions_lite';

	/**
	 * Panel `<div>` id; the tab's `target` so WooCommerce's product-data JS
	 * shows and hides the right panel.
	 */
	const PANEL_ID = 'woocommerce_subscriptions_lite_product_data';

	/**
	 * Nonce action + field for the panel save.
	 */
	const NONCE_ACTION = 'woocommerce_subscriptions_lite_save_product_plans';
	const NONCE_FIELD  = '_wcsl_product_plans_nonce';

	/**
	 * POST key for the purchase-mode select. Values: MODE_ONE_TIME | MODE_PLANS.
	 */
	const POST_PURCHASE_MODE = '_wcsl_purchase_mode';

	/**
	 * POST key for the plan-scope radios. Values: SCOPE_ALL | SCOPE_SELECT.
	 */
	const POST_PLANS_SCOPE = '_wcsl_plans_scope';

	/**
	 * POST key for the per-plan checkboxes, submitted as `[]` of plan ids.
	 */
	const POST_PLAN_IDS = '_wcsl_plan_ids';

	/**
	 * POST key for the allow-one-time checkbox.
	 */
	const POST_ALLOW_ONE_TIME = '_wcsl_allow_one_time';

	/**
	 * Lite-internal purchase-mode values. The save handler maps them onto the
	 * applicability VO's modes; the storage vocabulary never reaches the form.
	 */
	const MODE_ONE_TIME = 'one_time';
	const MODE_PLANS    = 'plans';

	/**
	 * Plan-scope values within MODE_PLANS.
	 */
	const SCOPE_ALL    = 'all';
	const SCOPE_SELECT = 'select';

	/**
	 * Wire the tab, panel, save, and asset hooks. Called once from the
	 * bootstrap in an admin context.
	 *
	 * The tab filter runs at 65 so the tab lands between Attributes (60) and
	 * Advanced (70); the save runs at 20, after WooCommerce's own product
	 * save callbacks at the default 10.
	 */
	public static function register(): void {
		$instance = new self();
		add_filter( 'woocommerce_product_data_tabs', [ $instance, 'add_tab' ], 65 );
		add_action( 'woocommerce_product_data_panels', [ $instance, 'render_panel' ] );
		add_action( 'woocommerce_admin_process_product_object', [ $instance, 'save' ], 20 );
		add_action( 'admin_enqueue_scripts', [ $instance, 'enqueue_assets' ] );
	}

	/**
	 * Add the Subscriptions tab to the product-data metabox, shown only for the
	 * product types that may carry applicability. Every other registered type
	 * gets a `hide_if_*` class: container plugins (Product Bundles, Composite
	 * Products, Mix and Match) copy `show_if_simple` to their own type unless
	 * the element already hides for it, and WooCommerce applies `hide_if_*` last.
	 *
	 * @param array<string, array<string, mixed>> $tabs Existing tab definitions.
	 * @return array<string, array<string, mixed>> Tabs with the Subscriptions entry.
	 */
	public function add_tab( array $tabs ): array {
		$unsupported = array_diff( array_keys( wc_get_product_types() ), ApplicabilityStore::SUPPORTED_PRODUCT_TYPES );
		$classes     = array_merge(
			array_map(
				static function ( string $type ): string {
					return 'show_if_' . $type;
				},
				ApplicabilityStore::SUPPORTED_PRODUCT_TYPES
			),
			array_map(
				static function ( $type ): string {
					return 'hide_if_' . $type;
				},
				$unsupported
			)
		);

		$tabs[ self::TAB_ID ] = [
			'label'    => __( 'Subscriptions', 'woocommerce-subscriptions-lite' ),
			'target'   => self::PANEL_ID,
			'class'    => $classes,
			'priority' => 65,
		];

		return $tabs;
	}

	/**
	 * Render the panel. The server paints the state matching the saved
	 * applicability (plans section hidden in one-time mode, the checkbox
	 * column hidden in all-scope); the toggle script only mirrors these
	 * rules on input changes. When the plans cannot be read, an inline error
	 * replaces the plan list and the failure is logged.
	 */
	public function render_panel(): void {
		global $post;

		$product_id    = isset( $post->ID ) ? (int) $post->ID : 0;
		$applicability = ( new ApplicabilityStore() )->get( $product_id );
		$plans         = [];
		$plans_failed  = false;
		try {
			$lite_plans = Plans::list( [ 'extension_slug' => Package::EXTENSION_SLUG ] );
			$plans      = ( new PlanOrder() )->sort( $lite_plans );
		} catch ( RuntimeException $e ) {
			$plans_failed = true;
			self::log_read_failure( sprintf( 'failed to read the plans for the panel of product %d', $product_id ), $e );
		}

		$is_plans_mode = ProductApplicability::MODE_DISABLE !== $applicability->get_mode();
		$is_select     = ProductApplicability::MODE_INHERIT_SELECT === $applicability->get_mode();
		$selected_ids  = $applicability->get_plan_ids();
		$current_mode  = $is_plans_mode ? self::MODE_PLANS : self::MODE_ONE_TIME;
		$mode_options  = self::mode_options();

		?>
		<div id="<?php echo esc_attr( self::PANEL_ID ); ?>" class="panel woocommerce_options_panel hidden">
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>

			<div class="wc-subscriptions-lite-product-plans" data-wcsl-product-plans-panel>
				<div class="wc-subscriptions-lite-purchase-mode">
					<label class="wc-subscriptions-lite-section-label" for="<?php echo esc_attr( self::POST_PURCHASE_MODE ); ?>">
						<?php esc_html_e( 'Purchase options', 'woocommerce-subscriptions-lite' ); ?>
					</label>
					<select
						id="<?php echo esc_attr( self::POST_PURCHASE_MODE ); ?>"
						name="<?php echo esc_attr( self::POST_PURCHASE_MODE ); ?>"
						aria-describedby="<?php echo esc_attr( self::POST_PURCHASE_MODE . '-help' ); ?>"
						data-wcsl-mode-select
					>
						<?php foreach ( $mode_options as $value => $option ) : ?>
							<option
								value="<?php echo esc_attr( $value ); ?>"
								data-wcsl-help="<?php echo esc_attr( $option['help'] ); ?>"
								<?php selected( $current_mode, $value ); ?>
							>
								<?php echo esc_html( $option['label'] ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p
						id="<?php echo esc_attr( self::POST_PURCHASE_MODE . '-help' ); ?>"
						class="wc-subscriptions-lite-purchase-mode-help"
						data-wcsl-mode-help
					>
						<?php echo esc_html( $mode_options[ $current_mode ]['help'] ); ?>
					</p>
				</div>

				<div class="wc-subscriptions-lite-plans-section" data-wcsl-plans-section<?php echo $is_plans_mode ? '' : ' hidden'; ?>>
					<fieldset class="wc-subscriptions-lite-plans-scope">
						<legend class="wc-subscriptions-lite-section-label"><?php esc_html_e( 'Subscription plan selection', 'woocommerce-subscriptions-lite' ); ?></legend>
						<label>
							<input
								type="radio"
								name="<?php echo esc_attr( self::POST_PLANS_SCOPE ); ?>"
								value="<?php echo esc_attr( self::SCOPE_ALL ); ?>"
								aria-describedby="<?php echo esc_attr( self::POST_PLANS_SCOPE . '-all-help' ); ?>"
								<?php checked( ! $is_select ); ?>
								data-wcsl-scope-radio
							/>
							<?php esc_html_e( 'Use all storewide subscription plans', 'woocommerce-subscriptions-lite' ); ?>
							<span
								id="<?php echo esc_attr( self::POST_PLANS_SCOPE . '-all-help' ); ?>"
								class="wc-subscriptions-lite-plans-scope-help"
							>
								<?php esc_html_e( 'New storewide subscription plans will be included automatically.', 'woocommerce-subscriptions-lite' ); ?>
							</span>
						</label>
						<label>
							<input
								type="radio"
								name="<?php echo esc_attr( self::POST_PLANS_SCOPE ); ?>"
								value="<?php echo esc_attr( self::SCOPE_SELECT ); ?>"
								<?php checked( $is_select ); ?>
								data-wcsl-scope-radio
							/>
							<?php esc_html_e( 'Select storewide subscription plans', 'woocommerce-subscriptions-lite' ); ?>
						</label>
					</fieldset>

					<?php if ( $plans_failed ) : ?>
						<div class="notice notice-error inline wc-subscriptions-lite-plans-read-error">
							<p><?php esc_html_e( 'The subscription plans could not be loaded. Please reload the page to try again.', 'woocommerce-subscriptions-lite' ); ?></p>
						</div>
					<?php elseif ( empty( $plans ) ) : ?>
						<p class="wc-subscriptions-lite-plans-empty">
							<?php esc_html_e( 'No storewide subscription plans yet.', 'woocommerce-subscriptions-lite' ); ?>
						</p>
					<?php else : ?>
						<?php
						// In all-scope the checkbox column stays in the markup for the
						// live scope toggle but is hidden: every plan applies, so there
						// is nothing to pick.
						$table_classes = 'widefat wc-subscriptions-lite-plans-table' . ( $is_select ? '' : ' is-scope-all' );

						// Header select-all state: checked when every row renders
						// checked (all-scope checks everything; select-scope only when
						// the saved selection covers all plans). The partial
						// (indeterminate) state is a DOM property the script sets.
						$all_plan_ids = [];
						foreach ( $plans as $plan ) {
							$all_plan_ids[] = (int) $plan->get_id();
						}
						$all_checked = ! $is_select || [] === array_diff( $all_plan_ids, $selected_ids );
						?>
						<table class="<?php echo esc_attr( $table_classes ); ?>" data-wcsl-plans-table>
							<thead>
								<tr>
									<th scope="col" class="wc-subscriptions-lite-plans-table-check">
										<?php // No name attribute: the select-all control never posts; only the row checkboxes carry plan ids. ?>
										<input
											type="checkbox"
											aria-label="<?php esc_attr_e( 'Select all plans', 'woocommerce-subscriptions-lite' ); ?>"
											<?php checked( $all_checked ); ?>
											<?php disabled( ! $is_select ); ?>
											data-wcsl-select-all
										/>
									</th>
									<th scope="col"><?php esc_html_e( 'Plan', 'woocommerce-subscriptions-lite' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Frequency', 'woocommerce-subscriptions-lite' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Discount', 'woocommerce-subscriptions-lite' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $plans as $plan ) : ?>
									<?php
									$plan_id     = (int) $plan->get_id();
									$checkbox_id = self::POST_PLAN_IDS . '-' . (string) $plan_id;
									?>
									<tr>
										<td class="wc-subscriptions-lite-plans-table-check">
											<input
												type="checkbox"
												id="<?php echo esc_attr( $checkbox_id ); ?>"
												name="<?php echo esc_attr( self::POST_PLAN_IDS ); ?>[]"
												value="<?php echo esc_attr( (string) $plan_id ); ?>"
												<?php checked( ! $is_select || in_array( $plan_id, $selected_ids, true ) ); ?>
												<?php disabled( ! $is_select ); ?>
												data-wcsl-plan-checkbox
											/>
										</td>
										<td class="wc-subscriptions-lite-plans-table-name">
											<label for="<?php echo esc_attr( $checkbox_id ); ?>">
												<?php echo esc_html( $plan->get_name() ); ?>
											</label>
										</td>
										<td><?php echo esc_html( PlanOptionFormatter::format_frequency( $plan ) ); ?></td>
										<td><?php echo wp_kses_post( PlanOptionFormatter::format_discount( $plan ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>

						<?php
						// Rendered whenever the table is, visible only for a saved
						// empty selection in select-scope; the script live-toggles the
						// hidden attribute as checkboxes change. role="alert" makes the
						// warning announce when it appears.
						?>
						<div
							class="notice notice-warning inline wc-subscriptions-lite-plans-empty-warning"
							role="alert"
							data-wcsl-empty-warning
							<?php echo ( $is_select && [] === $selected_ids ) ? '' : 'hidden'; ?>
						>
							<p><?php esc_html_e( 'Please select at least one plan, or switch to "Use all storewide subscription plans" mode.', 'woocommerce-subscriptions-lite' ); ?></p>
						</div>
					<?php endif; ?>

					<p class="wc-subscriptions-lite-manage-plans">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=' . SettingsPage::TAB_SLUG ) ); ?>">
							<?php esc_html_e( 'Manage plans', 'woocommerce-subscriptions-lite' ); ?>
						</a>
					</p>

					<div class="wc-subscriptions-lite-one-time">
						<h4 class="wc-subscriptions-lite-section-label"><?php esc_html_e( 'One-time purchases', 'woocommerce-subscriptions-lite' ); ?></h4>
						<label>
							<input
								type="checkbox"
								name="<?php echo esc_attr( self::POST_ALLOW_ONE_TIME ); ?>"
								value="yes"
								<?php checked( $applicability->allows_one_time() ); ?>
							/>
							<?php esc_html_e( 'Customers can buy this product without subscribing', 'woocommerce-subscriptions-lite' ); ?>
						</label>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Map the panel POST onto the applicability VO and write through the
	 * Lite store.
	 *
	 * Runs only for saves that rendered the panel (the nonce marks them);
	 * REST / CLI / programmatic saves skip, as do product types that cannot
	 * carry applicability (the panel markup renders for every type, so its
	 * fields post even when the tab is hidden). Mode and scope pass an
	 * allow-list with tampered values falling back to the defaults
	 * (one-time, all). An empty select-scope submission keeps the stored plans
	 * that still exist (mode and allow-one-time still save): clearing every
	 * checkbox is treated as "nothing chosen yet", not as detaching all
	 * plans. Never throws: core fires
	 * `woocommerce_admin_process_product_object` unwrapped, so an exception
	 * here would fatal the whole product save - a store rejection, or plans
	 * that cannot be read to validate the selection, report through the
	 * metabox error list instead.
	 *
	 * @param WC_Product $product The product being saved.
	 */
	public function save( WC_Product $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by wp_verify_nonce immediately below.
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		if ( ! in_array( $product->get_type(), ApplicabilityStore::SUPPORTED_PRODUCT_TYPES, true ) ) {
			return;
		}

		$mode_raw  = isset( $_POST[ self::POST_PURCHASE_MODE ] ) ? sanitize_key( wp_unslash( $_POST[ self::POST_PURCHASE_MODE ] ) ) : '';
		$scope_raw = isset( $_POST[ self::POST_PLANS_SCOPE ] ) ? sanitize_key( wp_unslash( $_POST[ self::POST_PLANS_SCOPE ] ) ) : '';

		$mode  = in_array( $mode_raw, [ self::MODE_ONE_TIME, self::MODE_PLANS ], true ) ? $mode_raw : self::MODE_ONE_TIME;
		$scope = in_array( $scope_raw, [ self::SCOPE_ALL, self::SCOPE_SELECT ], true ) ? $scope_raw : self::SCOPE_ALL;

		$plan_ids = [];
		if ( isset( $_POST[ self::POST_PLAN_IDS ] ) && is_array( $_POST[ self::POST_PLAN_IDS ] ) ) {
			// Non-numeric entries absint to 0 and are dropped; the store
			// validates the surviving ids exist and belong to Lite.
			$plan_ids = array_values( array_filter( array_map( 'absint', wp_unslash( $_POST[ self::POST_PLAN_IDS ] ) ) ) );
		}

		$allow_one_time = ! empty( $_POST[ self::POST_ALLOW_ONE_TIME ] );

		$store = new ApplicabilityStore();

		if ( self::MODE_ONE_TIME === $mode ) {
			$applicability_mode = ProductApplicability::MODE_DISABLE;
			$plan_ids           = [];
		} elseif ( self::SCOPE_ALL === $scope ) {
			$applicability_mode = ProductApplicability::MODE_INHERIT_ALL;
			$plan_ids           = [];
		} else {
			$applicability_mode = ProductApplicability::MODE_INHERIT_SELECT;
		}

		try {
			if ( ProductApplicability::MODE_INHERIT_SELECT === $applicability_mode && [] === $plan_ids ) {
				// Empty select submission: reuse the stored selection instead of
				// detaching every plan, minus deleted plans, whose ids stay in meta
				// and which the panel no longer lists. The store's set() contract
				// stays honest - the retain decision is this panel's save mapping.
				$stored_ids = $store->get( $product->get_id() )->get_plan_ids();
				$lite_plans = Plans::list( [ 'extension_slug' => Package::EXTENSION_SLUG ] );
				$lite_ids   = array_map(
					static function ( PlanView $plan ): int {
						return $plan->get_id();
					},
					$lite_plans
				);
				$plan_ids   = array_values( array_intersect( $stored_ids, $lite_ids ) );
			}

			$store->set(
				$product->get_id(),
				new ProductApplicability( $applicability_mode, $plan_ids, $allow_one_time )
			);
		} catch ( InvalidArgumentException $e ) {
			// The store refused the write. Report through the metabox error
			// list so the merchant sees a notice; the rest of the product save
			// proceeds untouched.
			WC_Admin_Meta_Boxes::add_error(
				sprintf(
					/* translators: %s: reason the subscription plan settings were rejected. */
					__( 'Subscription plan settings were not saved: %s', 'woocommerce-subscriptions-lite' ),
					$e->getMessage()
				)
			);
		} catch ( RuntimeException $e ) {
			// The plans could not be read to validate the selection: nothing is written, and the
			// rest of the product save proceeds, as for a refusal.
			self::log_read_failure( sprintf( 'failed to read the plans to save product %d', $product->get_id() ), $e );
			WC_Admin_Meta_Boxes::add_error( __( 'The subscription plans could not be saved right now. Please try again.', 'woocommerce-subscriptions-lite' ) );
		}
	}

	/**
	 * Log a failed plan read with the engine message.
	 *
	 * @param string           $context What failed, without the class prefix.
	 * @param RuntimeException $error   The read failure.
	 */
	private static function log_read_failure( string $context, RuntimeException $error ): void {
		wc_get_logger()->error( sprintf( 'ProductPlansPanel: %s: %s', $context, $error->getMessage() ), [ 'source' => Package::EXTENSION_SLUG ] );
	}

	/**
	 * Enqueue the admin-php bundle on the product edit screens only. Same
	 * handles as {@see PageController::enqueue_assets()} - one bundle, gated
	 * per surface; the script self-gates on the panel's DOM marker.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'product' !== $screen->post_type ) {
			return;
		}

		$asset_path = Package::get_path() . '/build/scripts/admin-php.asset.php';
		$asset      = is_readable( $asset_path ) ? (array) include $asset_path : [];
		$version    = isset( $asset['version'] ) ? (string) $asset['version'] : Package::get_version();

		if ( ! wp_script_is( 'wc-subscriptions-lite-admin-php', 'enqueued' ) ) {
			wp_enqueue_script(
				'wc-subscriptions-lite-admin-php',
				Package::get_url() . '/build/scripts/admin-php.js',
				isset( $asset['dependencies'] ) ? (array) $asset['dependencies'] : [],
				$version,
				true
			);
		}

		if ( ! wp_style_is( 'wc-subscriptions-lite-admin-php', 'enqueued' ) ) {
			wp_enqueue_style(
				'wc-subscriptions-lite-admin-php',
				Package::get_url() . '/build/scripts/style-admin-php.css',
				[ 'woocommerce_admin_styles' ],
				$version
			);
			wp_style_add_data( 'wc-subscriptions-lite-admin-php', 'rtl', 'replace' );
		}
	}

	/**
	 * Purchase-mode options: value => label + help. One table so the render
	 * and the save allow-list cannot drift.
	 *
	 * @return array<string, array{label: string, help: string}>
	 */
	private static function mode_options(): array {
		return [
			self::MODE_ONE_TIME => [
				'label' => __( 'Sell one-time only', 'woocommerce-subscriptions-lite' ),
				'help'  => __( 'This product will only be available as a one-time purchase.', 'woocommerce-subscriptions-lite' ),
			],
			self::MODE_PLANS    => [
				'label' => __( 'Use storewide subscription plans', 'woocommerce-subscriptions-lite' ),
				'help'  => __( 'This product will use the storewide subscription plans from your subscription settings.', 'woocommerce-subscriptions-lite' ),
			],
		];
	}
}
