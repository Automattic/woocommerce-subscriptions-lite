<?php
/**
 * Base test case for Lite integration tests.
 *
 * Schema is installed once in the bootstrap; WP_UnitTestCase wraps each test in
 * a transaction and rolls it back, so seeded rows do not leak between tests.
 *
 * Seeding philosophy: contracts are created through the REAL production path -
 * a WooCommerce order mapped by Lite's checkout handler onto the engine's
 * contracts facade - and moved to other statuses through Lite's lifecycle
 * flows, so the data under test is shaped exactly like production data.
 * Plans are created through the engine's plan write facade and read back as
 * views, as production code reads them. The engine's `Integration\` classes
 * used here (the schema installer for raw rows, the plan repository for deleted plans,
 * and the due dispatcher that tests drive with a fixed clock) are a documented test-only exemption from the
 * "consume the engine via the `Api\` facade only" rule.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Payments;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\HistoryEntryView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;
use Automattic\WooCommerce\SubscriptionsLite\Admin\RowActionController;
use Automattic\WooCommerce\SubscriptionsLite\Admin\RowActionResult;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanReadFailureLog;
use Automattic\WooCommerce\SubscriptionsLite\Checkout\ContractCreationHandler;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cancellation;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Cycles;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\History;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperation;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\PendingOperations;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Suspension;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Compatibility\ContainerProducts;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ApplicabilityStore;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductApplicability;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ProductPlanResolver;
use Automattic\WooCommerce\SubscriptionsLite\Payments\RenewalGateways;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalOrderBuilder;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\Renewal\RenewalProcessor;
use DateTimeImmutable;
use DateTimeZone;
use Error;
use RuntimeException;
use WC_Cache_Helper;
use WC_Order;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WC_Tax;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Lite integration test case: real-WordPress base class + seeding helpers.
 */
abstract class LiteIntegrationTestCase extends WP_UnitTestCase {

	/**
	 * Owner slug of the contracts {@see self::seed_foreign_contract()} seeds.
	 *
	 * @var string
	 */
	protected const FOREIGN_EXTENSION_SLUG = 'other-extension';

	/**
	 * Default billing address used when seeding contracts.
	 *
	 * @var array<string, string>
	 */
	protected const BILLING_ADDRESS = [
		'first_name' => 'Ada',
		'last_name'  => 'Lovelace',
		'address_1'  => '12 Analytical Row',
		'city'       => 'London',
		'postcode'   => 'N1 9GU',
		'country'    => 'GB',
		'email'      => 'ada@example.com',
		'phone'      => '020 7946 0018',
	];

	/**
	 * Default shipping address used when seeding contracts.
	 *
	 * @var array<string, string>
	 */
	protected const SHIPPING_ADDRESS = [
		'first_name' => 'Ada',
		'last_name'  => 'Lovelace',
		'address_1'  => '1 Engine Court',
		'city'       => 'London',
		'postcode'   => 'SW1A 1AA',
		'country'    => 'GB',
	];

	/**
	 * Messages the WooCommerce logger received since {@see self::capture_log()}.
	 *
	 * @var array<int, string>
	 */
	protected $logged_messages = [];

	/**
	 * Logger sources, one per entry of {@see self::$logged_messages}.
	 *
	 * @var array<int, string>
	 */
	protected $logged_sources = [];

	/**
	 * The priority at which a method of a class is hooked to a hook, or null when none is.
	 *
	 * @param string $hook  Hook name.
	 * @param string $class Class name of the callback's object or static class.
	 */
	protected function get_hook_priority( string $hook, string $class ): ?int {
		global $wp_filter;

		foreach ( $wp_filter[ $hook ]->callbacks ?? [] as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && is_a( $callback['function'][0], $class, true ) ) {
					return (int) $priority;
				}
			}
		}

		return null;
	}

	/**
	 * Record every message the WooCommerce logger receives from now on into
	 * {@see self::$logged_messages}, and its source into {@see self::$logged_sources}. The filter
	 * runs once per log handler, so only the first handler class's pass is recorded: one entry per log call.
	 */
	protected function capture_log(): void {
		$this->logged_messages = [];
		$this->logged_sources  = [];
		$first_handler         = null;
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message, $level = '', $context = [], $handler = null ) use ( &$first_handler ) {
				$handler_class = is_object( $handler ) ? get_class( $handler ) : '';
				if ( null === $first_handler ) {
					$first_handler = $handler_class;
				}
				if ( $handler_class !== $first_handler ) {
					return $message;
				}
				$this->logged_messages[] = (string) $message;
				$this->logged_sources[]  = is_array( $context ) ? (string) ( $context['source'] ?? '' ) : '';
				return $message;
			},
			10,
			4
		);
	}

	/**
	 * Logger sources of the captured messages that contain `$needle`.
	 *
	 * @param string $needle Text to look for.
	 * @return array<int, string>
	 */
	protected function logged_sources_of( string $needle ): array {
		$sources = [];
		foreach ( $this->logged_messages as $index => $message ) {
			if ( false !== strpos( $message, $needle ) ) {
				$sources[] = $this->logged_sources[ $index ];
			}
		}

		return $sources;
	}

	/**
	 * Whether a captured log message contains `$needle`.
	 *
	 * @param string $needle Text to look for.
	 */
	protected function has_logged( string $needle ): bool {
		foreach ( $this->logged_messages as $message ) {
			if ( false !== strpos( $message, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Pending Lite Action Scheduler actions for `$hook`, limited to `$args` when given.
	 *
	 * @param string                    $hook Action hook.
	 * @param array<string, mixed>|null $args Exact action arguments, or null for any.
	 * @return array<int, \ActionScheduler_Action> Actions by id.
	 */
	protected function get_pending_actions( string $hook, ?array $args = null ): array {
		$query = [
			'hook'     => $hook,
			'group'    => 'woocommerce-subscriptions-lite',
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		];
		if ( null !== $args ) {
			$query['args'] = $args;
		}

		return as_get_scheduled_actions( $query );
	}

	/**
	 * The order's notes containing `$needle`.
	 *
	 * @param int    $order_id Order id.
	 * @param string $needle   Text to look for.
	 * @return array<int, string>
	 */
	protected function get_order_notes_containing( int $order_id, string $needle ): array {
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order_id ] ), 'content' );

		return array_values(
			array_filter(
				$notes,
				static function ( $note ) use ( $needle ): bool {
					return false !== strpos( (string) $note, $needle );
				}
			)
		);
	}

	/**
	 * Create a customer user.
	 *
	 * @param array<string, mixed> $overrides WP user field overrides.
	 * @return int User id.
	 */
	protected function create_customer( array $overrides = [] ): int {
		return self::factory()->user->create(
			array_merge(
				[
					'role'       => 'customer',
					'user_email' => 'customer-' . wp_generate_password( 6, false ) . '@example.com',
				],
				$overrides
			)
		);
	}

	/**
	 * Create a plan through the engine plan facade and return its view.
	 *
	 * A `billing_policy` in `$overrides` replaces the whole payload, so the positional
	 * `$period`, `$interval` and `$max_cycles` are then ignored (except `$period` in the
	 * default name).
	 *
	 * @param string               $period     Billing period (day / week / month / year).
	 * @param int                  $interval   Billing interval.
	 * @param int|null             $max_cycles Maximum billing cycles, or null for open-ended.
	 * @param array<string, mixed> $overrides  Facade create keys (name, extension_slug, billing_policy, pricing_policy, delivery_policy).
	 */
	protected function make_plan( string $period = 'month', int $interval = 1, ?int $max_cycles = null, array $overrides = [] ): PlanView {
		return Plans::create(
			array_merge(
				[
					'extension_slug' => Package::EXTENSION_SLUG,
					'name'           => ucfirst( $period ) . 'ly plan',
					'billing_policy' => [
						'period'     => $period,
						'interval'   => $interval,
						'max_cycles' => $max_cycles,
					],
				],
				$overrides
			)
		);
	}

	/**
	 * Create a plan with the plan validation action unhooked, as a row written
	 * before a validation rule existed would be stored. Same arguments as
	 * {@see self::make_plan()}, including a `billing_policy` override replacing the
	 * positional billing arguments.
	 *
	 * @param string               $period     Billing period.
	 * @param int                  $interval   Billing interval.
	 * @param int|null             $max_cycles Maximum billing cycles.
	 * @param array<string, mixed> $overrides  Facade create keys.
	 */
	protected function make_unvalidated_plan( string $period = 'month', int $interval = 1, ?int $max_cycles = null, array $overrides = [] ): PlanView {
		return $this->without_plan_validation(
			function () use ( $period, $interval, $max_cycles, $overrides ): PlanView {
				return $this->make_plan( $period, $interval, $max_cycles, $overrides );
			}
		);
	}

	/**
	 * Update a plan with the plan validation action unhooked, as an out-of-band
	 * write would store it.
	 *
	 * @param int                  $id   Plan id.
	 * @param array<string, mixed> $args Facade update keys.
	 */
	protected function update_plan_unvalidated( int $id, array $args ): void {
		$plan = $this->without_plan_validation(
			static function () use ( $id, $args ): ?PlanView {
				return Plans::update( $id, [ 'extension_slug' => Package::EXTENSION_SLUG ] + $args );
			}
		);
		$this->assertInstanceOf( PlanView::class, $plan );
	}

	/**
	 * Run `$write` with the plan validation action unhooked, then restore it.
	 *
	 * @template T
	 * @param callable(): T $write The write.
	 * @return T
	 */
	private function without_plan_validation( callable $write ) {
		global $wp_filter;

		$hook  = 'woocommerce_subscriptions_engine_validate_plan';
		$saved = isset( $wp_filter[ $hook ] ) ? clone $wp_filter[ $hook ] : null;
		remove_all_actions( $hook );

		try {
			return $write();
		} finally {
			if ( null !== $saved ) {
				$wp_filter[ $hook ] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the hook this helper unhooked.
			}
		}
	}

	/**
	 * Delete a Lite plan through the engine plan facade, as the plan editor does.
	 *
	 * @param int $id Plan id.
	 */
	protected function delete_plan( int $id ): void {
		$this->assertTrue( Plans::delete( $id, Package::EXTENSION_SLUG ) );
	}

	/**
	 * Change a plan after a subscription was sold on it.
	 *
	 * @param int    $id     Plan id.
	 * @param string $change `edited` (it bills every year, without a discount) or `deleted`.
	 */
	protected function change_plan( int $id, string $change ): void {
		switch ( $change ) {
			case 'edited':
				$edited = Plans::update(
					$id,
					[
						'extension_slug' => Package::EXTENSION_SLUG,
						'billing_policy' => [
							'period'   => 'year',
							'interval' => 1,
						],
						'pricing_policy' => null,
					]
				);
				$this->assertInstanceOf( PlanView::class, $edited );
				break;
			case 'deleted':
				$this->delete_plan( $id );
				$this->assertNull( Plans::get( $id ) );
				break;
			default:
				$this->fail( 'Unknown plan change: ' . $change );
		}
	}

	/**
	 * Create a paid subscription order for a customer.
	 *
	 * Real product, real line item, real addresses - the item and address data
	 * the contract carries all originate here, as in production.
	 *
	 * @param int                  $customer_id Owning customer.
	 * @param array<string, mixed> $args        product_name, price, quantity, payment_method, payment_method_title, date_paid.
	 */
	protected function create_subscription_order( int $customer_id, array $args = [] ): WC_Order {
		$product = new WC_Product_Simple();
		$product->set_name( (string) ( $args['product_name'] ?? 'Monthly Coffee Box' ) );
		$product->set_regular_price( (string) ( $args['price'] ?? '19.99' ) );
		$product->save();

		$order = wc_create_order( [ 'customer_id' => $customer_id ] );
		$order->add_product( $product, $args['quantity'] ?? 1 );
		$order->set_address( array_merge( self::BILLING_ADDRESS, (array) ( $args['billing'] ?? [] ) ), 'billing' );
		$order->set_address( array_merge( self::SHIPPING_ADDRESS, (array) ( $args['shipping'] ?? [] ) ), 'shipping' );
		$order->set_currency( 'USD' );
		$order->set_payment_method( (string) ( $args['payment_method'] ?? 'dummy' ) );
		$order->set_payment_method_title( (string) ( $args['payment_method_title'] ?? 'Dummy Payments' ) );
		$order->calculate_totals();
		$order->set_date_paid( (string) ( $args['date_paid'] ?? '2026-01-15 00:00:00' ) );
		$order->save();

		return $order;
	}

	/**
	 * Create a contract through the real checkout path and move it to the
	 * requested status, seeding stopped states without a renewal.
	 *
	 * @param int                  $customer_id Owning customer.
	 * @param array<string, mixed> $args        status (active / suspended / past-due / pending-cancellation / cancelled),
	 *                                          period, interval, max_cycles, plus the order args of
	 *                                          {@see self::create_subscription_order()}.
	 * @return int Contract id.
	 */
	protected function create_contract( int $customer_id, array $args = [] ): int {
		$plan  = $this->make_plan(
			(string) ( $args['period'] ?? 'month' ),
			(int) ( $args['interval'] ?? 1 ),
			isset( $args['max_cycles'] ) ? (int) $args['max_cycles'] : null
		);
		$order = $this->create_subscription_order( $customer_id, $args );

		$this->stamp_plan( $order, $plan );

		$contract = ( new ContractCreationHandler() )->create_contract( $order, PlanSnapshot::from_plan( $plan ) );
		$this->assertInstanceOf( ContractView::class, $contract );
		$contract_id = $contract->get_id();

		$status = (string) ( $args['status'] ?? ContractStatus::ACTIVE );
		switch ( $status ) {
			case ContractStatus::SUSPENDED:
			case ContractStatus::PAST_DUE:
				Contracts::update(
					$contract_id,
					[
						'extension_slug'   => Package::EXTENSION_SLUG,
						'status'           => $status,
						'next_payment_gmt' => null,
					]
				);
				break;
			case ContractStatus::PENDING_CANCELLATION:
				$previous_user = get_current_user_id();
				wp_set_current_user( $customer_id );
				try {
					( new Cancellation() )->cancel_for_customer( $contract_id );
				} finally {
					wp_set_current_user( $previous_user );
				}
				break;
			case ContractStatus::CANCELLED:
				( new Cancellation() )->cancel( $contract_id );
				break;
			default:
				break;
		}

		return $contract_id;
	}

	/**
	 * Create a bare Lite-owned contract straight through the engine facade, for flow tests
	 * that need an exact status and schedule rather than a checkout-shaped contract.
	 *
	 * @param array<string, mixed> $args Contract fields overriding the defaults (an active
	 *                                   USD contract for customer 1, due 2099-01-01).
	 * @return int Contract id.
	 */
	protected function seed_contract( array $args = [] ): int {
		$contract = $this->create_released_contract(
			array_merge(
				[
					'extension_slug'   => Package::EXTENSION_SLUG,
					'customer_id'      => 1,
					'status'           => ContractStatus::ACTIVE,
					'currency'         => 'USD',
					'start_gmt'        => '2026-01-01 00:00:00',
					'next_payment_gmt' => '2099-01-01 00:00:00',
					'billing_total'    => '19.99',
				],
				$args
			)
		);

		return $contract->get_id();
	}

	/**
	 * Create an active contract of another extension for `$customer_id`, for tests that
	 * check Lite leaves other extensions' contracts alone.
	 *
	 * @param int                  $customer_id Customer id.
	 * @param array<string, mixed> $args        Contract fields overriding the defaults.
	 * @return int Contract id.
	 */
	protected function seed_foreign_contract( int $customer_id, array $args = [] ): int {
		return $this->seed_contract(
			array_merge(
				[
					'extension_slug' => self::FOREIGN_EXTENSION_SLUG,
					'customer_id'    => $customer_id,
				],
				$args
			)
		);
	}

	/**
	 * Create a contract through the engine facade and release the lock its creation holds.
	 *
	 * @param array<string, mixed> $args Contract fields.
	 * @return ContractView The contract as read after the release.
	 */
	protected function create_released_contract( array $args ): ContractView {
		$created = Contracts::create( $args );
		$this->assertNotNull( $created );
		$created['lock']->release();

		return $this->get_contract( $created['contract']->get_id() );
	}

	/**
	 * Write a raw status to a contract row, bypassing status validation (e.g. an
	 * unregistered legacy status).
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $status      Stored status value.
	 */
	protected function store_raw_status( int $contract_id, string $status ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), [ 'status' => $status ], [ 'id' => $contract_id ] );
	}

	/**
	 * A contract that must exist (narrows the nullable read).
	 *
	 * @param int $contract_id Contract id.
	 */
	protected function get_contract( int $contract_id ): ContractView {
		$contract = Contracts::get( $contract_id );
		$this->assertInstanceOf( ContractView::class, $contract );

		return $contract;
	}

	/**
	 * The contract's history entries, oldest first, limited to `$type` when given.
	 *
	 * @param int         $contract_id Contract id.
	 * @param string|null $type        Entry type, or null for every entry.
	 * @return array<int, HistoryEntryView>
	 */
	protected function get_history( int $contract_id, ?string $type = null ): array {
		$entries = array_reverse( Contracts::get_history( $contract_id, [ 'limit' => 100 ] ) );
		if ( null === $type ) {
			return $entries;
		}

		return array_values(
			array_filter(
				$entries,
				static function ( HistoryEntryView $entry ) use ( $type ): bool {
					return $type === $entry->get_type();
				}
			)
		);
	}

	/**
	 * The types of the contract's history entries, oldest first.
	 *
	 * @param int $contract_id Contract id.
	 * @return array<int, string>
	 */
	protected function get_history_types( int $contract_id ): array {
		return array_map(
			static function ( HistoryEntryView $entry ): string {
				return $entry->get_type();
			},
			$this->get_history( $contract_id )
		);
	}

	/**
	 * Save the terms of `$plan` on every order line, as the cart writer does at checkout.
	 *
	 * @param WC_Order $order The order.
	 * @param PlanView $plan  The selling plan.
	 */
	protected function stamp_plan( WC_Order $order, PlanView $plan ): void {
		foreach ( $order->get_items() as $item ) {
			$item->update_meta_data( PlanSnapshot::ORDER_ITEM_META_KEY, PlanSnapshot::from_plan( $plan )->to_array() );
			$item->save();
		}
	}

	/**
	 * Store the current terms of `$plan` as the contract's terms, under a test lock.
	 *
	 * @param int      $contract_id Contract id.
	 * @param PlanView $plan        The selling plan.
	 */
	protected function store_terms( int $contract_id, PlanView $plan ): void {
		$lock = $this->hold_lock( $contract_id );
		try {
			$contract = ContractTerms::store( $lock, PlanSnapshot::from_plan( $plan ) );
		} finally {
			$lock->release();
		}
		$this->assertInstanceOf( ContractView::class, $contract );
	}

	/**
	 * Unlink the contract's terms, as on a contract that never got any.
	 *
	 * @param int $contract_id Contract id.
	 */
	protected function remove_terms( int $contract_id ): void {
		$contract = Contracts::update(
			$contract_id,
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'plan_snapshot_id' => null,
			]
		);
		$this->assertInstanceOf( ContractView::class, $contract );
		$this->assertNull( $contract->get_plan_snapshot() );
	}

	/**
	 * Set a contract's status directly - for states no lifecycle flow produces
	 * (e.g. `expired`). Prefer {@see self::create_contract()} status transitions.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $status      A registered contract status.
	 */
	protected function force_contract_status( int $contract_id, string $status ): void {
		Contracts::update(
			$contract_id,
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'status'         => $status,
			]
		);
	}

	/**
	 * Create a renewal order for a contract and append the cycle it bills, the shape the
	 * related-orders and unpaid-renewal reads query for.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param int                  $customer_id Owning customer.
	 * @param array<string, mixed> $args        total, status (order), date_created, cycle_status (default billed),
	 *                                          ends_at_gmt (default one month after the cycle start).
	 */
	protected function create_renewal_order( int $contract_id, int $customer_id, array $args = [] ): WC_Order {
		$order = wc_create_order(
			[
				'customer_id' => $customer_id,
				'created_via' => RenewalOrderBuilder::CREATED_VIA,
			]
		);
		$order->set_total( (string) ( $args['total'] ?? '19.99' ) );
		$order->set_status( (string) ( $args['status'] ?? 'completed' ) );
		if ( isset( $args['date_created'] ) ) {
			$order->set_date_created( (string) $args['date_created'] );
		}
		$order->save();
		$this->append_cycle_of_order( $contract_id, $order, $args );

		return $order;
	}

	/**
	 * Append the cycle an order bills to a contract.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param WC_Order             $order       The order.
	 * @param array<string, mixed> $args        cycle_status (default billed), ends_at_gmt (default one month after
	 *                                          the cycle start).
	 */
	protected function append_cycle_of_order( int $contract_id, WC_Order $order, array $args = [] ): void {
		$utc        = new DateTimeZone( 'UTC' );
		$head       = Cycles::get_latest( $contract_id );
		$starts_at  = null === $head ? new DateTimeImmutable( '2026-01-15 00:00:00', $utc ) : new DateTimeImmutable( $head->get_ends_at_gmt(), $utc );
		$cycle_args = [
			'status'         => (string) ( $args['cycle_status'] ?? CycleStatus::BILLED ),
			'count'          => null === $head ? 1 : (int) $head->get_count() + 1,
			'starts_at_gmt'  => $starts_at,
			'ends_at_gmt'    => isset( $args['ends_at_gmt'] ) ? new DateTimeImmutable( (string) $args['ends_at_gmt'], $utc ) : $starts_at->modify( '+1 month' ),
			'expected_total' => $order->get_total(),
			'currency'       => 'USD',
			'order_id'       => $order->get_id(),
		];
		$cycle      = $this->add_cycle_with_lock( $contract_id, $cycle_args );
		$this->assertInstanceOf( CycleView::class, $cycle );
	}

	/**
	 * Dispatch a Store API request (`wc/store/v1`) for the current user and cart, with a
	 * valid nonce, as the block checkout sends it.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route under `wc/store/v1`, such as `/cart`.
	 * @param array<string, mixed> $body   Body parameters.
	 */
	protected function dispatch_store_api( string $method, string $route, array $body = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wc/store/v1' . $route );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		if ( [] !== $body ) {
			$request->set_body_params( $body );
		}

		return rest_do_request( $request );
	}

	/**
	 * Place the current cart through the Store API checkout route.
	 *
	 * @param string               $payment_method Gateway id.
	 * @param array<string, mixed> $body           More body parameters.
	 */
	protected function place_store_api_order( string $payment_method, array $body = [] ): WP_REST_Response {
		$address = self::BILLING_ADDRESS + [
			'company'   => '',
			'address_2' => '',
			'state'     => '',
		];

		return $this->dispatch_store_api(
			'POST',
			'/checkout',
			[
				'billing_address'  => (object) $address,
				'shipping_address' => (object) array_diff_key( $address, [ 'email' => true ] ),
				'payment_method'   => $payment_method,
			] + $body
		);
	}

	/**
	 * Make a saved product virtual, so checkout needs no shipping.
	 *
	 * @param int $product_id Product id.
	 */
	protected function make_virtual( int $product_id ): void {
		$product = wc_get_product( $product_id );
		$product->set_virtual( true );
		$product->save();
	}

	/**
	 * Submit the classic checkout form as its AJAX request does, paying by cash on delivery.
	 *
	 * @param array<string, mixed> $fields More posted fields.
	 * @return array<string, mixed> The JSON response.
	 */
	protected function submit_classic_checkout( array $fields = [] ): array {
		// phpcs:disable WordPress.Security.NonceVerification -- The test builds the request; checkout verifies its nonce.
		$post_before    = $_POST;
		$request_before = $_REQUEST;
		$_POST          = [
			'payment_method'                     => 'cod',
			'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
		] + $fields;
		foreach ( self::BILLING_ADDRESS as $field => $value ) {
			$_POST[ 'billing_' . $field ] = $value;
		}
		$_REQUEST = $_POST;
		// phpcs:enable WordPress.Security.NonceVerification

		// wp_send_json() ends the request through wp_die(). WooCommerce can catch the Error thrown here
		// and answer again, so only the output of the first wp_die() is the response.
		$response = null;
		$stop     = static function () use ( &$response ): callable {
			return static function () use ( &$response ): void {
				$response = $response ?? (string) ob_get_contents();
				throw new Error( 'wp_die' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $stop );
		ob_start();
		try {
			WC()->checkout()->process_checkout();
			$this->fail( 'Checkout must answer with JSON.' );
		} catch ( Error $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		} finally {
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $stop );
			$_POST    = $post_before;
			$_REQUEST = $request_before;
		}

		return (array) json_decode( (string) $response, true );
	}
	/**
	 * A product with plans that apply to it, and the first plan's id. With one plan, a product sold
	 * only on plans gets that plan on a plan-less add; with two, it is refused.
	 *
	 * @param bool $allow_one_time Whether the product also sells one-time.
	 * @param int  $plan_count     Plans the product is sold on: the first one at 10% off, then 20%.
	 * @return array{0: int, 1: int} Product id, first plan id.
	 */
	protected function make_product_on_plan( bool $allow_one_time = true, int $plan_count = 1 ): array {
		$product_id = $this->make_priced_product( '20.00' )->get_id();
		$plan_ids   = [];
		for ( $i = 1; $i <= $plan_count; $i++ ) {
			$plan_ids[] = (int) $this->make_policy_plan( 'percentage', 10.0 * $i )->get_id();
		}
		( new ApplicabilityStore() )->set( $product_id, new ProductApplicability( ProductApplicability::MODE_INHERIT_SELECT, $plan_ids, $allow_one_time ) );

		return [ $product_id, $plan_ids[0] ];
	}
	/**
	 * Create a saved variable product with one variation.
	 *
	 * @return array{0: int, 1: int} Parent id, variation id.
	 */
	protected function make_variable_product(): array {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Coffee subscription box' );
		$parent_id = (int) $parent->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_regular_price( '30.00' );

		return [ $parent_id, (int) $variation->save() ];
	}

	/**
	 * Create a monthly plan with one discount, or none. Unvalidated, so a test can store a
	 * discount the plan form would refuse (a zero value).
	 *
	 * @param string|null $type  Discount type, or null for no discount.
	 * @param float       $value Discount value.
	 */
	protected function make_policy_plan( ?string $type, float $value = 0.0 ): PlanView {
		return $this->make_unvalidated_plan(
			'month',
			1,
			null,
			[
				'pricing_policy' => [
					'discount' => null === $type ? null : [
						'type'  => $type,
						'value' => $value,
					],
				],
			]
		);
	}

	/**
	 * Rendered HTML as readable text: tags stripped, entities decoded (`&#36;` to `$`) and
	 * whitespace runs collapsed.
	 *
	 * @param string $html HTML.
	 */
	protected static function as_text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES ) ) );
	}

	/**
	 * Create a saved simple product at a regular price, on sale when a sale price is given.
	 *
	 * @param string $regular_price Regular price.
	 * @param string $sale_price    Sale price, or '' for none.
	 */
	protected function make_priced_product( string $regular_price, string $sale_price = '' ): WC_Product_Simple {
		$product = new WC_Product_Simple();
		$product->set_name( 'Coffee Box' );
		$product->set_regular_price( $regular_price );
		$product->set_sale_price( $sale_price );
		$product->save();

		return $product;
	}

	/**
	 * Publish a simple product that sells on every Lite plan.
	 */
	protected function publish_product_on_plans(): void {
		$product = $this->make_priced_product( '24.00' );

		( new ApplicabilityStore() )->set( $product->get_id(), new ProductApplicability( ProductApplicability::MODE_INHERIT_ALL ) );
	}

	/**
	 * Charge a tax rate on every country with prices entered without tax, and show shop
	 * prices with or without it. The options and the rate roll back with the test.
	 *
	 * @param string $display Shop tax display, `incl` or `excl`.
	 * @param string $rate    Tax rate percentage.
	 */
	protected function enable_taxes( string $display = 'incl', string $rate = '10.0000' ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_display_shop', $display );
		update_option( 'woocommerce_tax_display_cart', $display );
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => $rate,
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			]
		);
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Outcome of the stub charge handler installed by {@see self::support_engine_charges()}:
	 * `paid`, `failed`, `on-hold` (an asynchronous charge), `none` (the order is left pending)
	 * or `throw` (the gateway throws, leaving the order pending).
	 *
	 * @var string
	 */
	protected $charge_outcome = 'paid';

	/**
	 * Orders the stub charge handler received, in call order.
	 *
	 * @var array<int, int>
	 */
	protected $charged_order_ids = [];

	/**
	 * Gateways the stub charge handler is installed for.
	 *
	 * @var array<string, bool>
	 */
	private $engine_charge_gateways = [];

	/**
	 * The deferral reason recorded on an order, read fresh, or '' when none.
	 *
	 * @param WC_Order $order The order.
	 */
	protected function deferral_reason( WC_Order $order ): string {
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( WC_Order::class, $fresh );

		return (string) $fresh->get_meta( ContractCreationHandler::CREATION_DEFERRED_META );
	}

	/**
	 * Make `$gateway` support engine charges and automatic renewal payments (the engine
	 * feature and {@see RenewalGateways::FEATURE}) and answer each charge
	 * with `$outcome` (see {@see self::$charge_outcome}). Calling it again only changes the
	 * outcome. The hooks are restored with the rest after the test. Use it when a test needs
	 * renewal charges; the suite's default `dummy` gateway only passes the renewal check
	 * (it is registered by the bootstrap and charges nothing).
	 *
	 * @param string $gateway Gateway id (a core gateway such as `cod`).
	 * @param string $outcome Charge outcome.
	 */
	protected function support_engine_charges( string $gateway, string $outcome = 'paid' ): void {
		$this->charge_outcome = $outcome;
		if ( isset( $this->engine_charge_gateways[ $gateway ] ) ) {
			return;
		}
		$this->engine_charge_gateways[ $gateway ] = true;

		add_filter(
			'woocommerce_payment_gateway_supports',
			static function ( $supported, $feature, $payment_gateway ) use ( $gateway ) {
				if ( in_array( $feature, [ Payments::GATEWAY_FEATURE, RenewalGateways::FEATURE ], true ) && is_object( $payment_gateway ) && $gateway === $payment_gateway->id ) {
					return true;
				}
				return $supported;
			},
			10,
			3
		);
		add_action(
			'woocommerce_subscriptions_engine_scheduled_payment_' . $gateway,
			function ( $order ): void {
				if ( ! $order instanceof WC_Order ) {
					return;
				}
				$this->charged_order_ids[] = $order->get_id();
				switch ( $this->charge_outcome ) {
					case 'paid':
						$order->payment_complete();
						break;
					case 'failed':
						$order->update_status( 'failed' );
						break;
					case 'on-hold':
						$order->update_status( 'on-hold' );
						break;
					case 'throw':
						throw new RuntimeException( 'The gateway is unreachable.' );
					default:
						break;
				}
			}
		);
	}

	/**
	 * Record every engine charge request for `$gateway` in {@see self::$charged_order_ids}
	 * while the gateway does not support engine charges, so a test can prove none was made.
	 * The gateway answers the feature check only inside `Payments::process_scheduled_payment()` (so the
	 * charge reaches the spy should anyone call it); Lite's own check still reads no.
	 *
	 * @param string $gateway Gateway id.
	 */
	protected function spy_charge_attempts( string $gateway ): void {
		add_filter(
			'woocommerce_payment_gateway_supports',
			static function ( $supported, $feature, $payment_gateway ) use ( $gateway ) {
				if ( Payments::GATEWAY_FEATURE === $feature && is_object( $payment_gateway ) && $gateway === $payment_gateway->id && self::inside_charge() ) {
					return true;
				}
				return $supported;
			},
			10,
			3
		);
		add_action(
			'woocommerce_subscriptions_engine_scheduled_payment_' . $gateway,
			function ( $order ): void {
				if ( $order instanceof WC_Order ) {
					$this->charged_order_ids[] = $order->get_id();
				}
			}
		);
	}

	/**
	 * Whether `Payments::process_scheduled_payment()` is on the call stack.
	 */
	private static function inside_charge(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- a test spy reads its caller.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( Payments::class === ( $frame['class'] ?? '' ) && 'process_scheduled_payment' === $frame['function'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How many charges the stub charge handler received.
	 */
	protected function charge_count(): int {
		return count( $this->charged_order_ids );
	}

	/**
	 * Run one engine due-dispatch batch at `$now`.
	 *
	 * @param DateTimeImmutable $now The scan moment.
	 * @return int The number of contracts whose owner was notified.
	 */
	protected function run_due_dispatch( DateTimeImmutable $now ): int {
		return ( new DueDispatcher() )->run_batch( $now );
	}

	/**
	 * Run one engine due-dispatch batch once every lock taken now has expired: the database
	 * clock (which lock expiry is measured on) and the scan moment both move past the lock TTL.
	 *
	 * @param DateTimeImmutable $now The moment the earlier batch ran.
	 * @return int The number of contracts whose owner was notified.
	 */
	protected function run_due_dispatch_after_locks_expire( DateTimeImmutable $now ): int {
		$this->expire_held_locks();

		return $this->run_due_dispatch( $now->modify( sprintf( '+%d seconds', ContractLock::TTL_SECONDS + 60 ) ) );
	}

	/**
	 * Run the admin Renew now action on the contract as an administrator, who stays the
	 * current user for the rest of the test.
	 *
	 * @param int $contract_id Contract id.
	 */
	protected function renew_now_as_admin( int $contract_id ): RowActionResult {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$head = Cycles::get_latest( $contract_id );

		return ( new RowActionController() )->handle_renew_now(
			[
				'contract_id'           => $contract_id,
				'expected_status'       => $this->get_contract( $contract_id )->get_status(),
				'expected_cycle_id'     => null === $head ? 0 : $head->get_id(),
				'expected_cycle_status' => null === $head ? '' : $head->get_status(),
				'expected_attempt'      => RenewalProcessor::get_next_manual_attempt( $contract_id ),
			]
		);
	}

	/**
	 * Acquire the contract's lock in the test, as a concurrent operation would hold it.
	 *
	 * @param int    $contract_id    Contract id.
	 * @param string $operation      Operation label.
	 * @param string $extension_slug The contract's owner.
	 */
	protected function hold_lock( int $contract_id, string $operation = 'test', string $extension_slug = Package::EXTENSION_SLUG ): ContractLock {
		$lock = Contracts::lock( $contract_id, $extension_slug, $operation );
		$this->assertNotNull( $lock, 'The lock is free.' );

		return $lock;
	}

	/**
	 * Store a snapshot under a test lock on the contract, released right after. Defaults to a
	 * version 1 plan snapshot of Lite.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `Contracts::add_snapshot()` args to add or replace; `payload` is required.
	 */
	protected function add_snapshot_with_lock( int $contract_id, array $args ): SnapshotView {
		$args = array_merge(
			[
				'extension_slug' => Package::EXTENSION_SLUG,
				'type'           => SnapshotType::PLAN,
				'schema_version' => 1,
			],
			$args
		);
		$lock = $this->hold_lock( $contract_id, 'test', $args['extension_slug'] );
		try {
			return Contracts::add_snapshot( $contract_id, $args, $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Store a plan snapshot as {@see self::add_snapshot_with_lock()} does and link it as the
	 * contract's terms.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `Contracts::add_snapshot()` args to add or replace; `payload` is required.
	 */
	protected function link_plan_snapshot_with_lock( int $contract_id, array $args ): void {
		$snapshot       = $this->add_snapshot_with_lock( $contract_id, $args );
		$extension_slug = $args['extension_slug'] ?? Package::EXTENSION_SLUG;
		$lock           = $this->hold_lock( $contract_id, 'test', $extension_slug );
		try {
			$linked = Contracts::update(
				$contract_id,
				[
					'extension_slug'   => $extension_slug,
					'plan_snapshot_id' => $snapshot->get_id(),
				],
				$lock
			);
		} finally {
			$lock->release();
		}
		$this->assertInstanceOf( ContractView::class, $linked );
	}

	/**
	 * Append a cycle under a test lock on the contract, released right after.
	 *
	 * @param int                  $contract_id    Contract id.
	 * @param array<string, mixed> $args           Cycle fields.
	 * @param string               $extension_slug The contract's owner.
	 */
	protected function add_cycle_with_lock( int $contract_id, array $args, string $extension_slug = Package::EXTENSION_SLUG ): ?CycleView {
		$lock = $this->hold_lock( $contract_id, 'test', $extension_slug );
		try {
			return Contracts::add_cycle( $contract_id, [ 'extension_slug' => $extension_slug ] + $args, $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Transition a cycle under a test lock on its contract, released right after.
	 *
	 * @param int                  $contract_id    The cycle's contract id.
	 * @param int                  $cycle_id       Cycle id.
	 * @param array<string, mixed> $args           Transition arguments.
	 * @param string               $extension_slug The contract's owner.
	 */
	protected function transition_cycle_with_lock( int $contract_id, int $cycle_id, array $args, string $extension_slug = Package::EXTENSION_SLUG ): bool {
		$lock = $this->hold_lock( $contract_id, 'test', $extension_slug );
		try {
			return Contracts::transition_cycle( $cycle_id, [ 'extension_slug' => $extension_slug ] + $args, $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Assert `$result` is Lite's lock conflict on the contract, labelled with `$operation`.
	 *
	 * @param mixed  $result      The flow's result.
	 * @param int    $contract_id Contract id.
	 * @param string $operation   The holder's operation label.
	 */
	protected function assert_lock_conflict( $result, int $contract_id, string $operation ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_subscriptions_lite_contract_locked', $result->get_error_code() );
		$data = $result->get_error_data();
		$this->assertSame( $contract_id, $data['contract_id'] ?? null );
		$this->assertSame( $operation, $data['operation'] ?? null );
	}

	/**
	 * Assert the contract's lock is released and no longer registered as held.
	 *
	 * @param int $contract_id Contract id.
	 */
	protected function assert_lock_released( int $contract_id ): void {
		$this->assertNull( $this->get_contract( $contract_id )->get_lock_state(), 'The lock is released.' );
		$this->assertNull( HeldLocks::get( $contract_id ), 'The lock is unregistered.' );
	}

	/**
	 * Pin the session's database clock at `$moment`, so locks are live or expired as of then.
	 * The clock is restored after the test.
	 *
	 * @param DateTimeImmutable $moment The database's now.
	 */
	protected function expire_lock_at( DateTimeImmutable $moment ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SET timestamp = %d', $moment->getTimestamp() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Move the database clock past the TTL of every lock taken until now.
	 */
	protected function expire_held_locks(): void {
		$this->expire_lock_at( new DateTimeImmutable( sprintf( '+%d seconds', ContractLock::TTL_SECONDS + 60 ), new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Run `$flow` as another request would: with none of this request's held locks visible
	 * (Lite flows otherwise reuse a lock held in the same request). Test-only reflection.
	 *
	 * @template T
	 * @param callable(): T $flow The other request's work.
	 * @return T
	 */
	protected function as_another_request( callable $flow ) {
		$locks = new \ReflectionProperty( HeldLocks::class, 'locks' );
		$locks->setAccessible( true );
		$held = $locks->getValue();
		$locks->setValue( null, [] );

		try {
			return $flow();
		} finally {
			$locks->setValue( null, $held );
		}
	}

	/**
	 * The `enabled` value of each registered gateway before {@see self::enable_only_gateways()}
	 * first changed it in this test.
	 *
	 * @var array<string, string>
	 */
	private $gateways_enabled_before = [];

	/**
	 * Enable exactly `$gateway_ids` and disable every other registered gateway. The enabled
	 * values are restored after the test.
	 *
	 * @param string[] $gateway_ids Gateway ids to enable.
	 */
	protected function enable_only_gateways( array $gateway_ids ): void {
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway_id => $gateway ) {
			if ( ! array_key_exists( $gateway_id, $this->gateways_enabled_before ) ) {
				$this->gateways_enabled_before[ $gateway_id ] = $gateway->enabled;
			}
			$gateway->enabled = in_array( $gateway_id, $gateway_ids, true ) ? 'yes' : 'no';
		}
	}

	/**
	 * `$wpdb->suppress_errors()` before {@see self::fail_next_query()} first suppressed them.
	 *
	 * @var bool|null
	 */
	private $suppressed_errors = null;

	/**
	 * Patterns passed to {@see self::fail_next_query()} that have not broken a statement yet.
	 *
	 * @var array<int, string>
	 */
	private $unfired_query_failures = [];

	/**
	 * Replace the next statement matching `$pattern` (after `$skip` matches) with invalid SQL, so
	 * it fails with a database error. Error output is suppressed until the test ends, and the test
	 * fails if no statement was broken by then.
	 *
	 * @param string $pattern Regex the statement to break must match.
	 * @param int    $skip    Matching statements to let through first.
	 */
	protected function fail_next_query( string $pattern, int $skip = 0 ): void {
		global $wpdb;

		$this->unfired_query_failures[] = $pattern;
		$failure                        = array_key_last( $this->unfired_query_failures );

		$break = function ( $query ) use ( $pattern, $failure, &$skip, &$break ) {
			if ( is_string( $query ) && 1 === preg_match( $pattern, $query ) && 0 === $skip-- ) {
				remove_filter( 'query', $break );
				unset( $this->unfired_query_failures[ $failure ] );
				return 'SELECT * FROM table_that_does_not_exist_for_tests';
			}
			return $query;
		};
		add_filter( 'query', $break );

		if ( null === $this->suppressed_errors ) {
			$this->suppressed_errors = $wpdb->suppress_errors( true );
		}
	}

	/**
	 * Replace every statement matching `$pattern` with invalid SQL until the test ends, so each
	 * one fails with a database error. Error output is suppressed until the test ends.
	 *
	 * @param string $pattern Regex the statements to break must match.
	 */
	protected function fail_every_query( string $pattern ): void {
		global $wpdb;

		add_filter(
			'query',
			static function ( $query ) use ( $pattern ) {
				return is_string( $query ) && 1 === preg_match( $pattern, $query ) ? 'SELECT * FROM table_that_does_not_exist_for_tests' : $query;
			}
		);

		if ( null === $this->suppressed_errors ) {
			$this->suppressed_errors = $wpdb->suppress_errors( true );
		}
	}

	/**
	 * The store's `timezone_string` and `gmt_offset` before this test pinned them.
	 *
	 * @var array{0: mixed, 1: mixed}|null
	 */
	private $timezone_before;

	/**
	 * Pin the store time zone to UTC, so date tests never depend on the site's setting, and start
	 * each test as a fresh request for the once-per-request plan read failure log, the
	 * product plan lists cache and the open container item renders.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_store_timezone( 'UTC' );
		PlanReadFailureLog::reset();
		ProductPlanResolver::reset();
		ContainerProducts::reset();
	}

	/**
	 * Set the store time zone for this test: a time zone identifier, or an empty one with a
	 * manual UTC offset in hours (an offset-only store). Restored in tear_down.
	 *
	 * @param string $timezone_string A time zone identifier, or '' for an offset-only store.
	 * @param float  $gmt_offset      UTC offset in hours, read when `$timezone_string` is ''.
	 */
	protected function set_store_timezone( string $timezone_string, float $gmt_offset = 0.0 ): void {
		if ( null === $this->timezone_before ) {
			$this->timezone_before = [ get_option( 'timezone_string' ), get_option( 'gmt_offset' ) ];
		}
		update_option( 'timezone_string', $timezone_string );
		update_option( 'gmt_offset', $gmt_offset );
	}

	/**
	 * Restore error output after a test that broke a query, the database clock after a test that
	 * pinned it, the store time zone, and the gateways' enabled values after a test that changed them.
	 */
	public function tear_down(): void {
		global $wpdb;

		$unfired_query_failures       = $this->unfired_query_failures;
		$this->unfired_query_failures = [];

		if ( null !== $this->suppressed_errors ) {
			$wpdb->suppress_errors( $this->suppressed_errors );
			$this->suppressed_errors = null;
		}

		if ( null !== $this->timezone_before ) {
			update_option( 'timezone_string', $this->timezone_before[0] );
			update_option( 'gmt_offset', $this->timezone_before[1] );
			$this->timezone_before = null;
		}

		if ( [] !== $this->gateways_enabled_before ) {
			$gateways = WC()->payment_gateways()->payment_gateways();
			foreach ( $this->gateways_enabled_before as $gateway_id => $enabled ) {
				$gateways[ $gateway_id ]->enabled = $enabled;
			}
		}

		$wpdb->query( 'SET timestamp = DEFAULT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		parent::tear_down();

		// After the parent tear-down, so the test's database changes are still rolled back.
		if ( [] !== $unfired_query_failures ) {
			$this->fail( 'fail_next_query() never broke a statement matching: ' . implode( ', ', $unfired_query_failures ) );
		}
	}

	/**
	 * Regex for the engine's plan reads (`Plans::get()`, `Plans::list()`), for {@see self::fail_next_query()}.
	 */
	protected static function plan_read(): string {
		return '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_PLANS ), '/' ) . ' /';
	}

	/**
	 * Count the engine's plan reads from now on.
	 *
	 * @param int $reads Counter, increased by each plan read.
	 */
	protected function count_plan_reads( int &$reads ): void {
		add_filter(
			'query',
			static function ( $query ) use ( &$reads ) {
				if ( is_string( $query ) && 1 === preg_match( self::plan_read(), $query ) ) {
					++$reads;
				}
				return $query;
			}
		);
	}

	/**
	 * Regex for the engine's snapshot reads, for {@see self::fail_next_query()}.
	 */
	protected static function snapshot_read(): string {
		return '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS ), '/' ) . ' WHERE /';
	}

	/**
	 * Regex for the engine's snapshot insert (`Contracts::add_snapshot()`), for {@see self::fail_next_query()}.
	 */
	protected static function snapshot_insert(): string {
		return self::insert_into( SchemaInstaller::TABLE_SNAPSHOTS );
	}

	/**
	 * Regex for a write to the contract row that names `$text`, for {@see self::fail_next_query()}.
	 * The backticks leave out the statements that take and release the lock, which have none.
	 *
	 * @param string $text Column or value in the statement; '' matches any write to the row.
	 */
	protected static function contract_update( string $text = '' ): string {
		return '/^UPDATE `' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ), '/' ) . '` .*' . preg_quote( $text, '/' ) . '/s';
	}

	/**
	 * Regex for a billing cycle's status change, for {@see self::fail_next_query()}.
	 */
	protected static function cycle_update(): string {
		return '/^UPDATE ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES ), '/' ) . ' SET status/';
	}

	/**
	 * Regex for the engine's cycle-by-order read (`Contracts::find_cycles_by_order()`), for
	 * {@see self::fail_next_query()}.
	 */
	protected static function cycle_lookup(): string {
		return '/FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES ), '/' ) . ' WHERE order_id/';
	}

	/**
	 * Regex for a change of a stored contract meta value, for {@see self::fail_next_query()}.
	 */
	protected static function contract_meta_update(): string {
		return '/^UPDATE ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META ), '/' ) . ' SET /';
	}

	/**
	 * Regex for the deletion of a contract meta value, for {@see self::fail_next_query()}.
	 */
	protected static function contract_meta_delete(): string {
		return '/^DELETE FROM ' . preg_quote( SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACT_META ), '/' ) . ' /';
	}

	/**
	 * An active contract with an unpaid renewal.
	 *
	 * @return array{0: int, 1: WC_Order} Contract id, renewal order.
	 */
	protected function seed_unpaid_renewal(): array {
		$customer_id = $this->create_customer();
		$contract_id = $this->create_contract( $customer_id, [ 'payment_method' => 'cod' ] );
		$order       = $this->create_renewal_order(
			$contract_id,
			$customer_id,
			[
				'status'       => OrderStatus::PENDING,
				'cycle_status' => CycleStatus::PENDING,
			]
		);

		return [ $contract_id, $order ];
	}

	/**
	 * Suspend the contract and cut the suspension short after the subscription update: its next
	 * statement matching `$pattern` fails, so the record of the operation stays.
	 *
	 * @param int         $contract_id Active contract id.
	 * @param string|null $pattern     Statement to fail; the history entry's insert when null.
	 */
	protected function interrupt_suspension( int $contract_id, ?string $pattern = null ): void {
		$this->fail_next_query( $pattern ?? self::history_insert() );
		$suspended = ( new Suspension() )->suspend( $contract_id );

		$this->assertInstanceOf( ContractView::class, $suspended );
		$this->assertSame( ContractStatus::SUSPENDED, $this->get_contract( $contract_id )->get_status() );
		$this->assertTrue( PendingOperations::has_pending( $contract_id ), 'The suspension is not complete.' );
	}

	/**
	 * Leave the record of a suspension that never reached the subscription, as a process that died
	 * right after storing it does.
	 *
	 * @param int $contract_id Contract id.
	 */
	protected function leave_unstarted_suspension( int $contract_id ): void {
		$contract = $this->get_contract( $contract_id );
		$lock     = $this->hold_lock( $contract_id );
		PendingOperations::add( PendingOperation::create( Suspension::OPERATION, History::get_actor( $contract ), null, null, $contract->get_next_payment_gmt() ), $lock );
		$lock->release();
	}

	/**
	 * Run the scheduled retry of the contract's pending operation, as Action Scheduler does.
	 *
	 * @param int $contract_id Contract id.
	 */
	protected function retry_pending_operation( int $contract_id ): void {
		$user_id = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			do_action( 'woocommerce_subscriptions_lite_finish_operation', $contract_id );
		} finally {
			wp_set_current_user( $user_id );
		}
	}

	/**
	 * Regex for an insert into one of the engine's tables, for {@see self::fail_next_query()}.
	 *
	 * @param string $table Engine table, one of the `SchemaInstaller::TABLE_*` constants.
	 */
	protected static function insert_into( string $table ): string {
		return '/^INSERT INTO `?' . preg_quote( SchemaInstaller::get_table_name( $table ), '/' ) . '`? /';
	}

	/**
	 * Regex for the engine's history entry insert (`Contracts::add_history_entry()`), for {@see self::fail_next_query()}.
	 */
	protected static function history_insert(): string {
		return self::insert_into( SchemaInstaller::TABLE_CONTRACT_HISTORY );
	}

	/**
	 * Build a cycle's renewal order from the contract's items, as the renewal does.
	 *
	 * @param ContractView $contract The contract (read with its items and addresses).
	 * @param CycleView    $cycle    The cycle the order bills.
	 */
	protected function build_renewal_order( ContractView $contract, CycleView $cycle ): ?WC_Order {
		return ( new RenewalOrderBuilder() )->build( $contract, $cycle );
	}
}
