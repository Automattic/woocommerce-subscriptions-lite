<?php
/**
 * Integration tests for the recurring totals of the classic cart and checkout, read from
 * WooCommerce's own templates.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Tests
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals;
use Automattic\WooCommerce\SubscriptionsLite\Tests\Integration\LiteIntegrationTestCase;
use DateTimeImmutable;
use WC_Coupon;
use WC_Shipping_Zones;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\ClassicRecurringTotals
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Checkout\ClassicRecurringTotals
 * @covers \Automattic\WooCommerce\SubscriptionsLite\Cart\RecurringSummary
 */
final class ClassicRecurringTotalsTest extends LiteIntegrationTestCase {

	use FillsCart;

	/**
	 * The totals table of a classic page, one string per row: `label: value`.
	 *
	 * @param string $template Template.
	 * @return string[]
	 */
	private function get_rows( string $template = 'cart/cart-totals.php' ): array {
		WC()->cart->calculate_totals();
		ob_start();
		wc_get_template( $template, [ 'checkout' => WC()->checkout() ] );
		preg_match_all( '~<tr[^>]*>(.*?)</tr>~s', (string) ob_get_clean(), $matches );

		return array_map(
			static function ( string $row ): string {
				$cells = array_map(
					static function ( string $cell ): string {
						return trim( (string) preg_replace( '/\s+/', ' ', self::as_text( $cell ) ) );
					},
					explode( '</th>', $row )
				);

				return implode( ': ', array_filter( $cells ) );
			},
			$matches[1]
		);
	}

	/**
	 * The rows from the "Recurring totals" heading on.
	 *
	 * @param string[] $rows Rows of the totals table.
	 * @return string[]
	 */
	private static function get_recurring_rows( array $rows ): array {
		$heading = array_search( 'Recurring totals', $rows, true );

		return false === $heading ? [] : array_slice( $rows, $heading + 1 );
	}

	/**
	 * Ship everywhere at a flat rate.
	 *
	 * @param string $cost Cost.
	 */
	private function ship_at_flat_rate( string $cost ): void {
		$zone = WC_Shipping_Zones::get_zone( 0 );
		$id   = $zone->add_shipping_method( 'flat_rate' );
		update_option(
			'woocommerce_flat_rate_' . $id . '_settings',
			[
				'title'      => 'Flat rate',
				'tax_status' => 'taxable',
				'cost'       => $cost,
			]
		);
		WC()->customer->set_shipping_country( 'US' );
		WC()->customer->set_shipping_state( 'CA' );
		WC()->customer->set_shipping_postcode( '94110' );
		WC()->customer->set_shipping_city( 'San Francisco' );
		WC()->customer->set_calculated_shipping( true );
		WC()->shipping()->reset_shipping();
	}

	/**
	 * A date some months from today, in the store's format.
	 *
	 * @param int $months Months.
	 */
	private static function in_months( int $months ): string {
		$local = new DateTimeImmutable( 'now', wp_timezone() );
		$month = $local->modify( 'first day of +' . $months . ' months' );
		$day   = min( (int) $local->format( 'j' ), (int) $month->format( 't' ) );

		return (string) wp_date( wc_date_format(), $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day )->getTimestamp() );
	}

	/**
	 * @testWith ["cart/cart-totals.php"]
	 *           ["checkout/review-order.php"]
	 *
	 * @param string $template Template.
	 */
	public function test_the_rows_break_down_the_recurring_total( string $template ): void {
		$this->enable_taxes( 'excl' );
		$this->ship_at_flat_rate( '5' );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'two-off' );
		$coupon->set_amount( '2' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->save();
		$this->add_new_product_to_cart( $this->make_policy_plan( 'percentage', 10.0 )->get_id() );
		WC()->cart->apply_coupon( 'two-off' );

		$rows = $this->get_rows( $template );

		// $18.00 - $2.00 + $5.00, with 10% tax.
		$this->assertContains( 'Total due today: $23.10', $rows );
		$this->assertSame(
			[
				'Subtotal: $18.00 / month',
				'Coupon: two-off: -$2.00 / month',
				'Shipping via Flat rate: $5.00 / month',
				'Tax: $2.10 / month',
				'Recurring total: $23.10 / month First renewal: ' . self::in_months( 1 ),
			],
			self::get_recurring_rows( $rows )
		);
	}

	public function test_the_total_names_the_tax_it_includes(): void {
		$this->enable_taxes( 'incl' );
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );

		$rows = self::get_recurring_rows( $this->get_rows() );

		$this->assertCount( 2, $rows, 'No tax row: the subtotal and the total.' );
		$this->assertStringStartsWith( 'Recurring total: $22.00 / month (includes $2.00 Tax)', $rows[1] );
	}

	public function test_a_fixed_length_plan_shows_when_it_ends(): void {
		$this->add_new_product_to_cart( $this->make_plan( 'month', 1, 12 )->get_id() );

		$rows = self::get_recurring_rows( $this->get_rows() );

		$this->assertStringEndsWith( '12 payments, last one on ' . self::in_months( 11 ), end( $rows ) );
	}

	public function test_a_fee_and_a_lowered_cart_total_are_not_recurring(): void {
		add_action(
			'woocommerce_cart_calculate_fees',
			static function ( $cart ): void {
				$cart->add_fee( 'Handling', 3 );
			}
		);
		add_filter(
			'woocommerce_calculated_total',
			static function ( $total ) {
				return $total - 10;
			}
		);
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		WC()->cart->calculate_totals();

		$this->assertSame( 13.0, (float) WC()->cart->get_total( 'edit' ) );
		$this->assertSame( '20.00', RecurringTotals::from_cart( WC()->cart )->get_billing_total() );
	}

	public function test_a_one_time_cart_is_unchanged(): void {
		$this->add_new_product_to_cart( null );

		$rows = $this->get_rows();

		$this->assertContains( 'Total: $20.00', $rows );
		$this->assertSame( [], self::get_recurring_rows( $rows ) );
	}

	public function test_a_cart_that_cannot_be_checked_out_has_no_recurring_totals(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		$this->add_new_product_to_cart( null );

		$rows = $this->get_rows();

		$this->assertContains( 'Total due today: $40.00', $rows );
		$this->assertSame( [], self::get_recurring_rows( $rows ) );
	}

	public function test_the_label_changes_only_in_the_order_total_row(): void {
		$this->add_new_product_to_cart( $this->make_plan()->get_id() );
		$this->get_rows();

		// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's string.
		$this->assertSame( 'Total', __( 'Total', 'woocommerce' ) );
	}
}
