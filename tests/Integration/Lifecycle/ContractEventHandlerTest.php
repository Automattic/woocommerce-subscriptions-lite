<?php
/**
 * Two independent clocks on real checkout contracts.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Lifecycle;

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractEvents;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Dispatch\DueDispatcher;
use Automattic\WooCommerce\SubscriptionsLite\Admin\Preferences;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\HeldLocks;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\SubscriptionLifecycle;
use Automattic\WooCommerce\SubscriptionsLite\Package;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;

/** @covers \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\EventSchedule */
final class ContractEventHandlerTest extends LiteIntegrationTestCase {
	public function test_checkout_pause_undo_and_cancel_recompute_the_event(): void {
		$id      = $this->create_contract( $this->create_customer(), [ 'date_paid' => gmdate( 'Y-m-d H:i:s' ) ] );
		$payment = $this->get_contract( $id )->get_next_payment_gmt();
		$notice  = gmdate( 'Y-m-d H:i:s', strtotime( $payment . ' UTC' ) - 3 * DAY_IN_SECONDS );
		$this->assertSame( $notice, $this->get_contract( $id )->get_next_event_gmt() );
		SubscriptionLifecycle::act( $id, 'pause', [], true );
		$this->assertSame( $payment, $this->get_contract( $id )->get_next_event_gmt() );
		SubscriptionLifecycle::act( $id, 'undo-pause', [], true );
		$this->assertSame( $notice, $this->get_contract( $id )->get_next_event_gmt() );
		SubscriptionLifecycle::act( $id, 'cancel', [ 'immediate' => true ], true );
		$this->assertNull( $this->get_contract( $id )->get_next_event_gmt() );
	}

	public function test_failure_retries_then_advances_to_second_notice_without_charging(): void {
		update_option( 'wcsl_reminder_annual_second', 'yes' );
		$id      = $this->create_contract( $this->create_customer(), [ 'period' => 'year' ] );
		$due     = time() + 20 * DAY_IN_SECONDS;
		$payment = gmdate( 'Y-m-d H:i:s', $due );
		Contracts::update(
			$id,
			[
				'extension_slug'   => Package::EXTENSION_SLUG,
				'next_payment_gmt' => $payment,
				'start_gmt'        => gmdate( 'Y-m-d H:i:s', $due - YEAR_IN_SECONDS ),
				'last_payment_gmt' => gmdate( 'Y-m-d H:i:s', $due - YEAR_IN_SECONDS ),
			]
		);
		HeldLocks::release( HeldLocks::acquire( $id, 'test' ) );
		$first = $this->get_contract( $id )->get_next_event_gmt();
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $due - 30 * DAY_IN_SECONDS ), $first );
		$attempts = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$attempts ) {
				return ++$attempts > 1;
			},
			999
		);
		$queue = new DueDispatcher( true );
		$this->assertSame( 1, $queue->run_batch() );
		$this->assertSame( $first, $this->get_contract( $id )->get_next_event_gmt() );
		$this->assertSame( 1, $queue->run_batch() );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $due - 15 * DAY_IN_SECONDS ), $this->get_contract( $id )->get_next_event_gmt() );
		$this->assertSame( 0, $queue->run_batch() );
		$this->assertSame( 2, $attempts );
		$this->assertSame( $payment, $this->get_contract( $id )->get_next_payment_gmt() );
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_overdue_cancellation_precedes_mail_and_clears_clock(): void {
		$id   = $this->create_contract( $this->create_customer(), [ 'date_paid' => gmdate( 'Y-m-d H:i:s' ) ] );
		$past = gmdate( 'Y-m-d H:i:s', time() - 10 );
		$lock = HeldLocks::acquire( $id, 'test' );
		try {
			SubscriptionLifecycle::save( $lock, [ 'cancel_at' => $past ] );
			SubscriptionLifecycle::change(
				$lock,
				[
					'status'           => 'pending-cancellation',
					'next_payment_gmt' => null,
				]
			);
		} finally {
			HeldLocks::release( $lock );
		}
		$this->assertSame( 1, ( new DueDispatcher( true ) )->run_batch() );
		$this->assertSame( 'cancelled', $this->get_contract( $id )->get_status() );
		$this->assertNull( $this->get_contract( $id )->get_next_event_gmt() );
	}

	public function test_fixed_term_last_payment_arms_expiry_instead_of_a_reminder(): void {
		$id = $this->create_contract( $this->create_customer(), [ 'max_cycles' => 1 ] );
		$c  = $this->get_contract( $id );
		$this->assertNull( $c->get_next_payment_gmt() );
		$this->assertNotNull( $c->get_end_gmt() );
		$this->assertSame( $c->get_end_gmt(), $c->get_next_event_gmt() );
	}

	public function test_email_settings_request_a_new_event_date_from_the_engine(): void {
		$id       = $this->create_contract( $this->create_customer(), [ 'date_paid' => gmdate( 'Y-m-d H:i:s' ) ] );
		$original = $this->get_contract( $id )->get_next_event_gmt();
		$this->assertNotNull( $original );
		foreach ( [
			'no'  => null,
			'yes' => $original,
		] as $setting => $expected ) {
			update_option( 'woocommerce_wcsl_renewal_reminder_settings', [ 'enabled' => $setting ] );
			$this->run_refresh();
			$this->assertSame( $expected, $this->get_contract( $id )->get_next_event_gmt() );
		}
	}

	/** D71. A longer lead time makes an existing reminder due once. */
	public function test_saving_a_longer_lead_time_wakes_the_event_queue_without_rebilling(): void {
		$id      = $this->create_contract( $this->create_customer(), [ 'date_paid' => gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ) ] );
		$payment = $this->get_contract( $id )->get_next_payment_gmt();
		$this->assertGreaterThan( gmdate( 'Y-m-d H:i:s' ), $this->get_contract( $id )->get_next_event_gmt() );
		$sent = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$sent ) {
				++$sent;
				return true;
			},
			999
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		// phpcs:disable WordPress.Security.NonceVerification -- Save the test environment before submitting a signed form.
		$post    = $_POST;
		$request = $_REQUEST;
		// phpcs:enable WordPress.Security.NonceVerification
		try {
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'woocommerce-settings' );
			foreach ( Preferences::groups() as $fields ) {
				foreach ( $fields as $key => $field ) {
					$_POST[ 'wcsl_' . $key ] = (string) $field[2];
				}
			}
			foreach ( [ '15', '3', '15' ] as $days ) {
				$_POST['wcsl_reminder_short_days'] = $days;
				Preferences::save();
				$this->run_refresh();
				$this->process_action( DueDispatcher::EVENT_HOOK );
				$this->assertSame( 1, $sent );
				$this->assertNull( $this->get_contract( $id )->get_next_event_gmt() );
				$this->assertSame( $payment, $this->get_contract( $id )->get_next_payment_gmt() );
			}
		} finally {
			$_POST    = $post;
			$_REQUEST = $request;
		}
		$this->assertSame( 0, $this->charge_count() );
	}

	private function run_refresh(): void {
		ContractEvents::resume();
		$this->process_action( ContractEvents::REFRESH_HOOK );
	}

	private function process_action( string $hook ): void {
		$actions = as_get_scheduled_actions(
			[
				'hook'   => $hook,
				'args'   => DueDispatcher::EVENT_HOOK === $hook ? [ 'refresh' ] : null,
				'status' => 'pending',
			],
			'ids'
		);
		$this->assertCount( 1, $actions );
		\ActionScheduler::runner()->process_action( reset( $actions ) );
	}

	public function test_simultaneous_pause_and_payment_never_charge(): void {
		$this->support_engine_charges( 'cod' );
		$id      = $this->create_contract(
			$this->create_customer(),
			[
				'payment_method' => 'cod',
				'date_paid'      => gmdate( 'Y-m-d H:i:s', time() - 32 * DAY_IN_SECONDS ),
			]
		);
		$payment = $this->get_contract( $id )->get_next_payment_gmt();
		SubscriptionLifecycle::act( $id, 'pause', [], true );
		$this->assertSame( $payment, $this->get_contract( $id )->get_next_event_gmt() );
		$this->assertSame( 1, ( new DueDispatcher() )->run_batch() );
		$this->assertSame( 'paused', $this->get_contract( $id )->get_status() );
		$next = $this->get_contract( $id )->get_next_event_gmt();
		$this->assertNotNull( $next );
		$this->assertGreaterThan( $payment, $next );
		$this->assertSame( $next, $this->get_contract( $id )->get_next_event_gmt() );
		$this->assertSame( 0, ( new DueDispatcher( true ) )->run_batch() );
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_failed_payment_retries_the_same_order_once_and_restores_both_dates(): void {
		$this->support_engine_charges( 'cod', 'failed' );
		$id = $this->create_contract(
			$this->create_customer(),
			[
				'payment_method' => 'cod',
				'date_paid'      => gmdate( 'Y-m-d H:i:s', time() - 32 * DAY_IN_SECONDS ),
			]
		);
		$this->assertSame( 1, ( new DueDispatcher() )->run_batch() );
		$failed = $this->get_contract( $id );
		$this->assertSame( 'past-due', $failed->get_status() );
		$this->assertNull( $failed->get_next_payment_gmt() );
		$state = SubscriptionLifecycle::state( $id );
		$this->assertNotEmpty( $state['retry_at'] );
		$this->assertSame( $state['retry_at'], $failed->get_next_event_gmt() );
		$this->support_engine_charges( 'cod', 'paid' );
		$lock = HeldLocks::acquire( $id, 'test' );
		try {
			$state['retry_at'] = gmdate( 'Y-m-d H:i:s', time() - 10 );
			SubscriptionLifecycle::save( $lock, $state );
		} finally {
			HeldLocks::release( $lock );
		}
		$events = new DueDispatcher( true );
		$this->assertSame( 1, $events->run_batch() );
		$paid = $this->get_contract( $id );
		$this->assertSame( 'active', $paid->get_status() );
		$this->assertNotNull( $paid->get_next_payment_gmt() );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', strtotime( $paid->get_next_payment_gmt() . ' UTC' ) - 3 * DAY_IN_SECONDS ), $paid->get_next_event_gmt() );
		$this->assertSame( 0, $events->run_batch() );
		$this->assertSame( 2, $this->charge_count() );
		$this->assertSame( $this->charged_order_ids[0], $this->charged_order_ids[1] );
	}

	public function test_pending_cancellation_uses_the_contract_end_date(): void {
		$id = $this->seed_contract(
			[
				'status'           => 'pending-cancellation',
				'end_gmt'          => gmdate( 'Y-m-d H:i:s', time() - 5 ),
				'next_payment_gmt' => null,
			]
		);
		HeldLocks::release( HeldLocks::acquire( $id, 'test' ) );
		$this->assertSame( 1, ( new DueDispatcher( true ) )->run_batch() );
		$this->assertSame( 'cancelled', $this->get_contract( $id )->get_status() );
		$this->assertNull( $this->get_contract( $id )->get_next_event_gmt() );
	}

	private function set_wait( int $id, array $products ): void {
		$lock = HeldLocks::acquire( $id, 'test' );
		try {
			SubscriptionLifecycle::save(
				$lock,
				$products ? [
					'stock_due'      => gmdate( 'Y-m-d H:i:s', time() - 100 ),
					'stock_products' => $products,
				] : []
			);
		} finally {
			HeldLocks::release( $lock );
		}
	}

	public function test_engine_sends_one_alert_per_product_and_one_weekly_digest_across_contracts(): void {
		$one = $this->seed_contract();
		$two = $this->seed_contract();
		$this->set_wait( $one, [ 101 ] );
		$this->set_wait( $two, [ 101, 102 ] );
		$messages = [];
		add_filter(
			'pre_wp_mail',
			static function ( $sent, $mail ) use ( &$messages ) {
				$messages[] = wp_strip_all_tags( $mail['message'] );
				return true;
			},
			999,
			2
		);
		$queue = new DueDispatcher( true );
		$this->assertSame( 2, $queue->run_batch() );
		$this->assertCount( 2, $messages );
		$this->assertStringContainsString( '(#101): 2 waiting', $messages[0] );
		$this->assertStringContainsString( '(#102): 1 waiting', $messages[1] );
		$this->assertFalse( wp_next_scheduled( 'woocommerce_subscriptions_lite_stock_digest' ) );
		$this->assertSame( 0, $queue->run_batch() );
		$last = (int) get_option( 'woocommerce_subscriptions_lite_stock_weekly' );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $last + WEEK_IN_SECONDS ), $this->get_contract( $one )->get_next_event_gmt() );
		update_option( 'woocommerce_subscriptions_lite_stock_weekly', time() - WEEK_IN_SECONDS - 1 );
		foreach ( [ $one, $two ] as $id ) {
			HeldLocks::release( HeldLocks::acquire( $id, 'test' ) );
		}
		$this->assertSame( 2, $queue->run_batch() );
		$this->assertCount( 3, $messages );
		$this->assertStringContainsString( '(#101): 2 waiting', $messages[2] );
		$this->assertStringContainsString( '(#102): 1 waiting', $messages[2] );
		$this->set_wait( $one, [] );
		$this->assertNotEmpty( get_option( 'woocommerce_subscriptions_lite_stock_first_101' ) );
		SubscriptionLifecycle::act( $two, 'cancel', [ 'immediate' => true ], true );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_stock_weekly' ) );
		$this->assertFalse( get_option( 'woocommerce_subscriptions_lite_stock_first_101' ) );
		$this->assertNull( $this->get_contract( $two )->get_next_event_gmt() );
		$this->assertSame( 0, $this->charge_count() );
	}

	public function test_failed_stock_notification_stays_due_until_delivery_succeeds(): void {
		$id = $this->seed_contract();
		$this->set_wait( $id, [ 103 ] );
		$due      = $this->get_contract( $id )->get_next_event_gmt();
		$attempts = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$attempts ) {
				return ++$attempts > 1;
			},
			999
		);
		$queue = new DueDispatcher( true );
		$this->assertSame( 1, $queue->run_batch() );
		$this->assertSame( $due, $this->get_contract( $id )->get_next_event_gmt() );
		$this->assertSame( 1, $queue->run_batch() );
		$this->assertSame( 0, $queue->run_batch() );
		$this->assertSame( 2, $attempts );
	}
}
