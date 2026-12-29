<?php
/**
 * RecurringCart - one subscription's renewals, worked out from the cart.
 *
 * Holds the clone of the shopper's cart that {@see RecurringCarts} calculated, with what a renewal
 * charges and when. The dates count from the moment it was built, so they are an estimate until
 * the order is paid: the subscription starts at the payment.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Cart
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Cart;

use DateTimeImmutable;
use WC_Cart;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\RecurringTotals;

defined( 'ABSPATH' ) || exit;

/**
 * A calculated recurring cart, its terms and its dates.
 */
final class RecurringCart {

	/**
	 * The calculated clone.
	 *
	 * @var WC_Cart
	 */
	private $cart;

	/**
	 * What each renewal charges.
	 *
	 * @var RecurringTotals
	 */
	private $totals;

	/**
	 * The subscription's billing terms.
	 *
	 * @var BillingTerms
	 */
	private $billing_terms;

	/**
	 * The moment the dates count from.
	 *
	 * @var DateTimeImmutable
	 */
	private $start;

	/**
	 * Take a calculated cart.
	 *
	 * @param WC_Cart           $cart          The calculated clone of the shopper's cart.
	 * @param BillingTerms      $billing_terms The subscription's billing terms.
	 * @param DateTimeImmutable $start         The moment the dates count from.
	 */
	public function __construct( WC_Cart $cart, BillingTerms $billing_terms, DateTimeImmutable $start ) {
		$this->cart          = $cart;
		$this->totals        = RecurringTotals::from_cart( $cart );
		$this->billing_terms = $billing_terms;
		$this->start         = $start;
	}

	/**
	 * The calculated cart. Its own total can include fees, which do not renew: read
	 * {@see self::get_totals()} for what a renewal charges.
	 */
	public function get_cart(): WC_Cart {
		return $this->cart;
	}

	/**
	 * What each renewal charges.
	 */
	public function get_totals(): RecurringTotals {
		return $this->totals;
	}

	/**
	 * The subscription's billing terms.
	 */
	public function get_billing_terms(): BillingTerms {
		return $this->billing_terms;
	}

	/**
	 * The first renewal, in UTC.
	 */
	public function get_first_renewal(): DateTimeImmutable {
		return $this->billing_terms->get_first_renewal_from( $this->start );
	}

	/**
	 * The last payment, in UTC; null on a plan without a limit.
	 */
	public function get_last_payment(): ?DateTimeImmutable {
		return $this->billing_terms->get_last_payment_from( $this->start );
	}
}
