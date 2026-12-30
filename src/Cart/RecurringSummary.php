<?php
/**
 * RecurringSummary - what the subscription in the cart renews for, when, and for how long.
 *
 * A cart holds one subscription ({@see SubscriptionAloneValidation}), so its lines and shipping are
 * the renewal amounts. The classic and the block cart and checkout read it here.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use Automattic\WooCommerce\SubscriptionsLite\Plans\PlanSnapshot;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals;
use Automattic\WooCommerce\SubscriptionsLite\Utilities\Formatter;
use DateTimeImmutable;
use DateTimeZone;
use WC_Cart;

defined( 'ABSPATH' ) || exit;

/**
 * The recurring total of a cart, with its dates as a subscription bought now would have them.
 */
final class RecurringSummary {

	/**
	 * Amount of each renewal, as a decimal string.
	 *
	 * @var string
	 */
	private $total;

	/**
	 * Billing terms saved on the subscription's cart line.
	 *
	 * @var BillingTerms
	 */
	private $terms;

	/**
	 * Start of the subscription (UTC).
	 *
	 * @var DateTimeImmutable
	 */
	private $start;

	/**
	 * Use {@see self::from_cart()}.
	 *
	 * @param string            $total Amount of each renewal.
	 * @param BillingTerms      $terms Billing terms.
	 * @param DateTimeImmutable $start Start of the subscription (UTC).
	 */
	private function __construct( string $total, BillingTerms $terms, DateTimeImmutable $start ) {
		$this->total = $total;
		$this->terms = $terms;
		$this->start = $start;
	}

	/**
	 * The summary of a calculated cart. Null without a subscription, when the subscription is not
	 * alone in the cart, which cannot be checked out, and without usable terms.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function from_cart( WC_Cart $cart ): ?self {
		if ( null !== SubscriptionAloneValidation::get_cart_error( $cart ) ) {
			return null;
		}
		foreach ( $cart->get_cart() as $cart_item ) {
			$snapshot = PlanSnapshot::from_cart_item( $cart_item );
			$terms    = null === $snapshot ? null : $snapshot->get_billing_terms();
			if ( null !== $terms ) {
				return new self(
					RecurringTotals::from_cart( $cart )->get_billing_total(),
					$terms,
					new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) )
				);
			}
		}

		return null;
	}

	/**
	 * Amount of each renewal, as a decimal string.
	 */
	public function get_total(): string {
		return $this->total;
	}

	/**
	 * How often it bills, next to an amount: `/ month`. Plain text.
	 */
	public function get_cadence(): string {
		return Formatter::price_cadence( $this->terms->get_period(), $this->terms->get_interval() );
	}

	/**
	 * Name of the total: `Monthly recurring total`. Plain text.
	 */
	public function get_label(): string {
		return Formatter::recurring_total_label( $this->terms->get_period(), $this->terms->get_interval() );
	}

	/**
	 * Billing terms saved on the subscription's cart line.
	 */
	public function get_billing_terms(): BillingTerms {
		return $this->terms;
	}

	/**
	 * The first renewal, as a UTC moment.
	 */
	public function get_first_renewal(): DateTimeImmutable {
		return $this->terms->get_first_renewal_from( $this->start );
	}

	/**
	 * The last payment of a fixed-length subscription, as a UTC moment; null when it has no end.
	 */
	public function get_final_payment(): ?DateTimeImmutable {
		return $this->terms->get_final_payment_from( $this->start );
	}

	/**
	 * Date of the first renewal in the store's format and time zone.
	 */
	public function get_first_renewal_date(): string {
		return self::format_date( $this->get_first_renewal() );
	}

	/**
	 * How long a fixed-length subscription runs: `12 payments, last one on November 28, 2027`.
	 * '' when it has no end. Plain text.
	 */
	public function get_length_text(): string {
		$payments = $this->terms->get_max_cycles();
		if ( null === $payments ) {
			return '';
		}
		$final_payment = $this->get_final_payment();
		if ( null === $final_payment ) {
			/* translators: %d: number of payments. */
			return sprintf( _n( '%d payment', '%d payments', $payments, 'woocommerce-subscriptions-lite' ), $payments );
		}

		return sprintf(
			/* translators: 1: number of payments, 2: date of the last one. */
			_n( '%1$d payment, last one on %2$s', '%1$d payments, last one on %2$s', $payments, 'woocommerce-subscriptions-lite' ),
			$payments,
			self::format_date( $final_payment )
		);
	}

	/**
	 * A date in the store's format and time zone.
	 *
	 * @param DateTimeImmutable $date Date.
	 */
	private static function format_date( DateTimeImmutable $date ): string {
		return (string) wp_date( wc_date_format(), $date->getTimestamp() );
	}
}
