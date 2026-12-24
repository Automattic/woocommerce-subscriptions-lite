/**
 * Display formatters for plan list columns, and the name a plan is saved
 * with. Monetary values are rendered with the store's currency settings (see
 * config.currency); other values are rendered as supplied by the engine.
 */

import { __, _n, _nx, _x, sprintf } from '@wordpress/i18n';
import { config } from './config';

/**
 * Placeholder rendered in list cells with no value (em dash).
 */
export const EMPTY_VALUE = '\u2014';

/**
 * Format a plan's billing cadence, e.g. "1 month" or "3 weeks". The interval
 * is always included, matching the canonical list rendering.
 *
 * @param {Object} plan        Engine plan object.
 * @param {Object} definitions Normalized engine definitions.
 * @return {string} Human-readable frequency label.
 */
export function formatFrequency( plan, definitions = {} ) {
	const billing = plan.billing_policy || {};
	const interval = Number( billing.interval || 1 );
	const unit = billing.period || 'month';
	const units = definitions.billingUnits || [];
	const unitDefinition = units.find(
		( billingUnit ) => billingUnit.value === unit
	);
	const unitLabel =
		( interval === 1
			? unitDefinition?.singular
			: unitDefinition?.plural ) ||
		unitDefinition?.label ||
		unit;

	return sprintf(
		/* translators: 1: billing interval, 2: billing period unit. */
		__( '%1$d %2$s', 'woocommerce-subscriptions-lite' ),
		interval,
		unitLabel
	);
}

/**
 * Format a numeric amount with the store's currency settings.
 *
 * @param {number|string} value    Amount to format.
 * @param {Object}        currency Currency settings (symbol, position,
 *                                 separators, decimals). Defaults to the
 *                                 bootstrapped store currency.
 * @return {string} Currency-formatted amount, e.g. "$1,234.50".
 */
export function formatCurrency( value, currency = config.currency ) {
	const decimals = Number( currency.decimals );
	const fixed = Number( value || 0 ).toFixed(
		Number.isFinite( decimals ) ? decimals : 2
	);
	const [ whole, fraction ] = fixed.split( '.' );
	const grouped = whole.replace(
		/\B(?=(\d{3})+(?!\d))/g,
		currency.thousandSeparator ?? ','
	);
	const amount = fraction
		? grouped + ( currency.decimalSeparator ?? '.' ) + fraction
		: grouped;

	switch ( currency.position ) {
		case 'right':
			return amount + currency.symbol;
		case 'left_space':
			return currency.symbol + ' ' + amount;
		case 'right_space':
			return amount + ' ' + currency.symbol;
		case 'left':
		default:
			return currency.symbol + amount;
	}
}

/**
 * Format a plan's discount (`pricing_policy.discount`) as a discount label.
 *
 * @param {Object} plan     Engine plan object.
 * @param {Object} currency Currency settings for monetary discount types.
 * @return {string} Discount label (e.g. "14%", "$10.00"), or the em dash
 *                  placeholder when no discount applies.
 */
export function formatDiscount( plan, currency = config.currency ) {
	const discount = plan.pricing_policy?.discount;
	if ( ! discount || typeof discount !== 'object' ) {
		return EMPTY_VALUE;
	}

	const value = Number( discount.value || 0 );
	if ( discount.type === 'percentage' ) {
		return sprintf(
			/* translators: %s: discount percentage value, e.g. '14' for "14%". */
			__( '%s%%', 'woocommerce-subscriptions-lite' ),
			value
		);
	}
	if ( discount.type === 'fixed_amount' ) {
		return formatCurrency( value, currency );
	}

	return EMPTY_VALUE;
}

/**
 * Format a plan's expiration as a payment count.
 *
 * @param {Object} plan Engine plan object.
 * @return {string} Payment count (e.g. "5 payments"), or the em dash
 *                  placeholder when the plan is open-ended.
 */
export function formatExpiration( plan ) {
	const maxCycles = Number( plan.billing_policy?.max_cycles || 0 );
	if ( maxCycles > 0 ) {
		return sprintf(
			/* translators: %d: number of payments before the subscription expires. */
			_n(
				'%d payment',
				'%d payments',
				maxCycles,
				'woocommerce-subscriptions-lite'
			),
			maxCycles
		);
	}

	return EMPTY_VALUE;
}

/**
 * Format how often a plan bills as the start of its name, e.g. "Every month"
 * or "Every 2 weeks". Each unit has its own phrases, so a translation never
 * has to fit a unit into a shared sentence.
 *
 * @param {Object} billing Billing policy.
 * @return {string} Frequency phrase; the period as is when it is unknown.
 */
function formatNameFrequency( billing ) {
	const interval = Number( billing.interval );

	switch ( billing.period ) {
		case 'day':
			return interval === 1
				? __( 'Every day', 'woocommerce-subscriptions-lite' )
				: sprintf(
						/* translators: %d: number of days between payments. */
						_n(
							'Every %d day',
							'Every %d days',
							interval,
							'woocommerce-subscriptions-lite'
						),
						interval
				  );
		case 'week':
			return interval === 1
				? __( 'Every week', 'woocommerce-subscriptions-lite' )
				: sprintf(
						/* translators: %d: number of weeks between payments. */
						_n(
							'Every %d week',
							'Every %d weeks',
							interval,
							'woocommerce-subscriptions-lite'
						),
						interval
				  );
		case 'month':
			return interval === 1
				? __( 'Every month', 'woocommerce-subscriptions-lite' )
				: sprintf(
						/* translators: %d: number of months between payments. */
						_n(
							'Every %d month',
							'Every %d months',
							interval,
							'woocommerce-subscriptions-lite'
						),
						interval
				  );
		case 'year':
			return interval === 1
				? __( 'Every year', 'woocommerce-subscriptions-lite' )
				: sprintf(
						/* translators: %d: number of years between payments. */
						_n(
							'Every %d year',
							'Every %d years',
							interval,
							'woocommerce-subscriptions-lite'
						),
						interval
				  );
		default:
			return String( billing.period );
	}
}

/**
 * Format a discount as the end of a plan's name, e.g. "10% off" or "$5 off".
 * A whole amount has no decimals.
 *
 * @param {Object} plan     Engine plan object or save payload.
 * @param {Object} currency Currency settings.
 * @return {string} Discount phrase; empty when nothing is taken off.
 */
function formatNameDiscount( plan, currency ) {
	const { type, value } = plan.pricing_policy?.discount || {};
	if (
		! [ 'percentage', 'fixed_amount' ].includes( type ) ||
		! ( Number( value ) > 0 )
	) {
		return '';
	}

	return sprintf(
		/* translators: %s: discount, a percentage (e.g. "10%") or an amount (e.g. "$5"). */
		_x( '%s off', 'plan name', 'woocommerce-subscriptions-lite' ),
		formatDiscount(
			plan,
			Number.isInteger( Number( value ) )
				? { ...currency, decimals: 0 }
				: currency
		)
	);
}

/**
 * Build a plan's name from its settings: how often it bills, then the number
 * of payments on a fixed-length plan, then the discount, e.g. "Every month for
 * 6 payments, 10% off". Each combination has its own template, so
 * translations control the order and the punctuation.
 *
 * @param {Object} plan     Engine plan object or save payload.
 * @param {Object} currency Currency settings for an amount off.
 * @return {string} Plan name.
 */
export function formatPlanName( plan, currency = config.currency ) {
	const billing = plan.billing_policy;
	const frequency = formatNameFrequency( billing );
	const discount = formatNameDiscount( plan, currency );
	const payments = Number( billing.max_cycles || 0 );

	if ( payments > 0 && discount ) {
		return sprintf(
			/* translators: 1: how often the plan bills (e.g. "Every month"), 2: number of payments, 3: discount (e.g. "10% off"). */
			_nx(
				'%1$s for %2$d payment, %3$s',
				'%1$s for %2$d payments, %3$s',
				payments,
				'plan name',
				'woocommerce-subscriptions-lite'
			),
			frequency,
			payments,
			discount
		);
	}
	if ( payments > 0 ) {
		return sprintf(
			/* translators: 1: how often the plan bills (e.g. "Every month"), 2: number of payments. */
			_nx(
				'%1$s for %2$d payment',
				'%1$s for %2$d payments',
				payments,
				'plan name',
				'woocommerce-subscriptions-lite'
			),
			frequency,
			payments
		);
	}
	if ( discount ) {
		return sprintf(
			/* translators: 1: how often the plan bills (e.g. "Every month"), 2: discount (e.g. "10% off"). */
			_x( '%1$s, %2$s', 'plan name', 'woocommerce-subscriptions-lite' ),
			frequency,
			discount
		);
	}

	return frequency;
}
