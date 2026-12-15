<?php
namespace Automattic\WooCommerce\SubscriptionsLite\Admin;

use Automattic\WooCommerce\SubscriptionsLite\Checkout\Agreement;
use Automattic\WooCommerce\SubscriptionsLite\Lifecycle\EventSchedule;

defined( 'ABSPATH' ) || exit;

/** Store policy options shared by the storefront, lifecycle handlers and notifications. */
final class Preferences {
	public static function register(): void {
		add_action( 'wp_ajax_wcsl_view_pro_options', static function () {
			check_ajax_referer( 'wcsl_pro_options', 'nonce' );
			if ( current_user_can( 'manage_woocommerce' ) && 'yes' === get_option( 'woocommerce_allow_tracking' ) ) {
				update_option( 'wcsl_pro_comparison_views', 1 + (int) get_option( 'wcsl_pro_comparison_views' ), false );
			}
			wp_send_json_success();
		} );
		add_action( 'woocommerce_settings_' . SettingsPage::tab_slug(), [ __CLASS__, 'render' ], 20 );
		add_action( 'woocommerce_update_options_' . SettingsPage::tab_slug(), [ __CLASS__, 'save' ] );
	}

	public static function groups(): array {
		$groups = [
			'Subscriber controls' => [
				'pause_enabled' => [ 'Let subscribers pause', 'checkbox', 'no' ],
				'pause_max_cycles' => [ 'Maximum billing cycles per pause', 'number', 2, 'pause_enabled' ],
				'pause_limit_enabled' => [ 'Limit how often a subscriber can pause', 'checkbox', 'no', 'pause_enabled' ],
				'pause_limit' => [ 'Number of pauses allowed', 'number', 1, 'pause_limit_enabled' ],
				'pause_interval' => [ 'Count pauses over the preceding', 'number', 12, 'pause_limit_enabled' ],
				'pause_unit' => [ 'Pause interval unit', [ 'month' => 'Months', 'year' => 'Years' ], 'month', 'pause_limit_enabled' ],
				'skip_enabled' => [ 'Let subscribers skip the next renewal (physical products only)', 'checkbox', 'no' ],
				'skip_limit_enabled' => [ 'Limit how often a subscriber can skip', 'checkbox', 'no', 'skip_enabled' ],
				'skip_limit' => [ 'Number of skips allowed', 'number', 2, 'skip_limit_enabled' ],
				'skip_interval' => [ 'Count skips over the preceding', 'number', 12, 'skip_limit_enabled' ],
				'skip_unit' => [ 'Skip interval unit', [ 'month' => 'Months', 'year' => 'Years' ], 'month', 'skip_limit_enabled' ],
			],
			'Renewal payments' => [
				'retries_enabled' => [ 'Retry failed renewal payments', 'checkbox', 'yes' ],
				'retry_attempts' => [ 'Number of retry attempts (1 to 5)', 'number', 3, 'retries_enabled' ],
				'retry_days' => [ 'Days between attempts', 'number', 1, 'retries_enabled' ],
				'retry_final' => [ 'When the last attempt fails', [ 'past-due' => 'Keep Past due', 'cancelled' => 'Cancel' ], 'past-due', 'retries_enabled' ],
				'dispute_action' => [ 'Dispute on the most recent order', [ 'continue' => 'Continue subscription', 'suspend' => 'Suspend until manually resumed' ], 'continue' ],
			],
			'Renewal reminders' => [],
			'Checkout' => [
				'agreement_checkbox' => [ 'Require a separate subscription agreement checkbox', 'checkbox', 'no' ],
				'order_button' => [ 'Order button text for subscriptions', 'text', '' ],
				'mixed_cart' => [ 'Allow other products in a subscription checkout', 'checkbox', 'yes' ],
			],
		];
		foreach ( [ 'annual' => 'Annual or longer', 'intermediate' => 'Between monthly and annual', 'short' => 'Monthly or more often' ] as $group => $label ) {
			$prefix = 'reminder_' . $group;
			$groups['Renewal reminders'][ $prefix . '_days' ] = [ $label . ': days before renewal', 'number', 'short' === $group ? 3 : 30 ];
			if ( 'short' !== $group ) {
				$groups['Renewal reminders'][ $prefix . '_second' ] = [ $label . ': send a second reminder', 'checkbox', 'no' ];
				$groups['Renewal reminders'][ $prefix . '_second_days' ] = [ 'Days before renewal for second reminder', 'number', 15, $prefix . '_second' ];
			}
		}
		$groups['Renewal reminders'] += [
			'bank_notice' => [ 'Use a separate notice period for bank debit', 'checkbox', 'no' ],
			'bank_days' => [ 'Days of notice before a bank debit', 'number', 14, 'bank_notice' ],
			'promo_first' => [ 'Send first promotional price ending reminder', 'checkbox', 'no' ],
			'promo_first_days' => [ 'Days before promotional price ends', 'number', 10, 'promo_first' ],
			'promo_second' => [ 'Send second promotional price ending reminder', 'checkbox', 'no' ],
			'promo_second_days' => [ 'Days before promotional price ends', 'number', 7, 'promo_second' ],
		];
		if ( class_exists( Agreement::class ) ) {
			foreach ( Agreement::defaults() as $key => $default ) {
				$groups['Checkout wording'][ 'text_' . $key ] = [ ucfirst( str_replace( '_', ' ', $key ) ), 'textarea', $default ];
			}
		}
		if ( ! self::show_bank_settings() ) {
			unset( $groups['Renewal reminders']['bank_notice'], $groups['Renewal reminders']['bank_days'] );
		}
		return $groups;
	}

	private static function show_bank_settings(): bool {
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( 'yes' === $gateway->enabled && apply_filters( 'wcsl_gateway_offers_bank_debit', false, $gateway ) ) {
				return true;
			}
		}
		foreach ( \Automattic\WooCommerce\SubscriptionsLite\Launch::contracts() as $c ) {
			if ( \Automattic\WooCommerce\SubscriptionsLite\Lifecycle\RenewalPolicy::is_bank_debit( $c ) ) { return true; }
		}
		return false;
	}

	/** Pass the existing option definitions to the client editor. */
	public static function editor_data(): array {
		$fields = [];
		$values = [];
		foreach ( self::groups() as $group => $definitions ) {
			foreach ( $definitions as $key => $definition ) {
				[ $label, $type, $default ] = $definition;
				$value = get_option( 'wcsl_' . $key, $default );
				$values[ $key ] = 'checkbox' === $type ? 'yes' === $value : ( 'textarea' === $type ? ( $value ?: $default ) : $value );
				$fields[] = [ 'id' => $key, 'label' => $label, 'control' => $type, 'default' => $default, 'group' => $group, 'parent' => $definition[3] ?? null ];
			}
		}
		return [
			'fields' => $fields,
			'values' => $values,
			'emailUrl' => admin_url( 'admin.php?page=wc-settings&tab=email&section=wcsl_renewal_reminder' ),
			'remindersEnabled' => 'no' !== ( get_option( 'woocommerce_wcsl_renewal_reminder_settings', [] )['enabled'] ?? 'yes' ),
			'trackingNonce' => 'yes' === get_option( 'woocommerce_allow_tracking' ) ? wp_create_nonce( 'wcsl_pro_options' ) : null,
		];
	}

	public static function render(): void {
		$GLOBALS['hide_save_button'] = true;
		echo '<noscript><p>' . esc_html__( 'Enable JavaScript to edit subscription settings.', 'woocommerce-subscriptions-lite' ) . '</p></noscript>';
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( 'woocommerce-settings' );
		$values  = [];
		$groups  = self::groups();
		$refresh = false;
		foreach ( $groups as $fields ) {
			foreach ( $fields as $key => $field ) {
				[ $label, $type, $default ] = $field;
				$id = 'wcsl_' . $key;
				$raw = isset( $_POST[ $id ] ) && is_string( $_POST[ $id ] ) ? wp_unslash( $_POST[ $id ] ) : '';
				if ( 'checkbox' === $type ) {
					$value = 'yes' === $raw ? 'yes' : 'no';
				} elseif ( is_array( $type ) ) {
					$value = isset( $type[ $raw ] ) ? $raw : $default;
				} elseif ( 'number' === $type ) {
					if ( ! ctype_digit( $raw ) || (int) $raw < 1 || ( 'retry_attempts' === $key && (int) $raw > 5 ) ) {
						\WC_Admin_Settings::add_error( $label . ': enter a valid positive whole number.' );
						return;
					}
					$value = (int) $raw;
				} else {
					$value = 'textarea' === $type ? wp_kses( trim( $raw ), [ 'a' => [ 'href' => true ] ] ) : sanitize_text_field( $raw );
					if ( $value === $default ) {
						$value = '';
					}
				}
				if ( isset( $groups['Renewal reminders'][ $key ] ) && (string) get_option( $id, $default ) !== (string) $value ) {
					$refresh = true;
				}
				$values[ $key ] = $value;
			}
		}
		foreach ( [ 'reminder_annual', 'reminder_intermediate', 'promo' ] as $prefix ) {
			$first = 'promo' === $prefix ? 'promo_first_days' : $prefix . '_days';
			if ( 'yes' === $values[ $prefix . '_second' ] && ( 'promo' !== $prefix || 'yes' === $values['promo_first'] ) && $values[ $prefix . '_second_days' ] >= $values[ $first ] ) {
				\WC_Admin_Settings::add_error( 'The second reminder must be closer to the payment date than the first.' );
				return;
			}
		}
		foreach ( [ 'first', 'second' ] as $slot ) {
			$option = 'woocommerce_wcsl_promo_' . $slot . '_settings';
			$email = get_option( $option, [] );
			$email['enabled'] = $values[ 'promo_' . $slot ];
			update_option( $option, $email );
		}
		foreach ( $values as $key => $value ) {
			update_option( 'wcsl_' . $key, $value );
		}
		if ( $refresh ) {
			EventSchedule::request_refresh();
		}
	}
}
