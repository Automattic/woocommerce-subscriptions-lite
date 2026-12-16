<?php
/**
 * Schedule meta box - the contract's billing cadence and schedule dates.
 *
 * A side-column box gathering the "when" of a subscription: the billing cadence,
 * fixed length, native trial and discount read off the contract's saved terms,
 * followed by the start, next-payment, last-payment and end dates. Kept beside
 * the main detail so the {@see SubscriptionData} box stays a compact status
 * summary, mirroring how the order edit screen keeps schedule-like facts out of
 * the headline order-data row.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Admin\MetaBoxes;

use Automattic\WooCommerce\SubscriptionsLite\Admin\Formatting;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsLite\Plans\ContractTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\BillingTerms;
use Automattic\WooCommerce\SubscriptionsLite\Pricing\PricingTerms;
use Automattic\WooCommerce\SubscriptionsLite\ProductPage\PlanOptionFormatter;

defined( 'ABSPATH' ) || exit;

/**
 * "Schedule" meta box.
 */
final class Schedule {

	/**
	 * Render the box body.
	 *
	 * @param ContractView $contract The contract being viewed.
	 */
	public static function output( ContractView $contract ): void {
		DetailTable::render( self::rows( $contract ) );
	}

	/**
	 * Compose the schedule rows: the billing and discount rows of the saved terms (none when
	 * the contract has no terms), followed by the schedule dates.
	 *
	 * @param ContractView $contract The contract.
	 * @return array<int, array{label: string, value: string}>
	 */
	private static function rows( ContractView $contract ): array {
		$snapshot = ContractTerms::get_snapshot_for( $contract );
		$rows     = null === $snapshot ? [] : array_merge(
			self::billing_rows( $snapshot->get_billing_terms() ),
			self::discount_rows( $snapshot->get_pricing_terms(), (string) $contract->get_currency() )
		);

		$rows[] = [
			'label' => __( 'Start date', 'woocommerce-subscriptions-lite' ),
			'value' => esc_html( Formatting::date( $contract->get_start_gmt() ) ),
		];
		$rows[] = [
			'label' => __( 'Next payment', 'woocommerce-subscriptions-lite' ),
			'value' => esc_html( Formatting::date( $contract->get_next_payment_gmt() ) ),
		];
		$rows[] = [
			'label' => __( 'Last payment', 'woocommerce-subscriptions-lite' ),
			'value' => esc_html( Formatting::date( $contract->get_last_payment_gmt() ) ),
		];
		$rows[] = [
			'label' => __( 'End date', 'woocommerce-subscriptions-lite' ),
			'value' => esc_html( Formatting::date( $contract->get_end_gmt() ) ),
		];

		return $rows;
	}

	/**
	 * Billing rows: the cadence, the fixed length when the subscription is close-ended, and a
	 * native trial when present. Empty without valid billing terms.
	 *
	 * @param BillingTerms|null $terms The contract's saved billing terms.
	 * @return array<int, array{label: string, value: string}>
	 */
	private static function billing_rows( ?BillingTerms $terms ): array {
		if ( null === $terms ) {
			return [];
		}

		$rows = [
			[
				'label' => __( 'Billing', 'woocommerce-subscriptions-lite' ),
				'value' => esc_html( Formatting::billing_cadence( $terms->get_period(), $terms->get_interval() ) ),
			],
		];

		$max_cycles = $terms->get_max_cycles();
		if ( null !== $max_cycles ) {
			$rows[] = [
				'label' => __( 'Billing cycles', 'woocommerce-subscriptions-lite' ),
				'value' => esc_html(
					sprintf(
						/* translators: %s: number of billing cycles. */
						_n( '%s cycle', '%s cycles', $max_cycles, 'woocommerce-subscriptions-lite' ),
						number_format_i18n( $max_cycles )
					)
				),
			];
		}

		$trial = $terms->get_trial_duration();
		if ( null !== $trial ) {
			$rows[] = [
				'label' => __( 'Free trial', 'woocommerce-subscriptions-lite' ),
				'value' => esc_html( Formatting::trial_duration( $trial['length'], $trial['unit'] ) ),
			];
		}

		return $rows;
	}

	/**
	 * The discount row, labelled "Fixed price" for a fixed price so its amount does not read as
	 * money off; none when there is no discount to show.
	 *
	 * @param PricingTerms $terms    The contract's saved pricing terms.
	 * @param string       $currency The contract's currency code.
	 * @return array<int, array{label: string, value: string}>
	 */
	private static function discount_rows( PricingTerms $terms, string $currency ): array {
		$discount = PlanOptionFormatter::format_terms_discount( $terms, $currency );
		if ( '' === $discount ) {
			return [];
		}

		$saved          = $terms->get_discount();
		$is_fixed_price = null !== $saved && PricingTerms::TYPE_PRICE === $saved['type'];

		return [
			[
				'label' => $is_fixed_price ? __( 'Fixed price', 'woocommerce-subscriptions-lite' ) : __( 'Discount', 'woocommerce-subscriptions-lite' ),
				'value' => wp_kses_post( $discount ),
			],
		];
	}
}
