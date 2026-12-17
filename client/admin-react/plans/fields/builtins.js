/**
 * Built-in plan field descriptors.
 *
 * Each descriptor is a self-contained field definition consumed by both the
 * form (client/admin-react/plans/components/plan-form.js) and the transforms
 * layer (client/admin-react/plans/transforms.js). A descriptor owns:
 *
 *   {
 *     id,          // unique field id
 *     default,     // partial form-data defaults this field contributes
 *     Edit,        // React component ({ data, onChange, errors, definitions })
 *     fromPlan,    // (plan) => partial form data
 *     toPayload,   // (formData, payload, plan) => next engine payload
 *     validate,    // (formData) => { [key]: message } | null
 *     listColumn,  // optional { id, label, render(item, definitions) }
 *   }
 *
 * Form fields and list columns render in registry order. Extensions add
 * their own fields via the field-registry filter (see ./index.js) using this
 * same shape, positioning themselves by where they insert in the filtered
 * array, so injected fields render and round-trip without any change to
 * Lite core.
 *
 * `toPayload` runs in registry order, each step receiving the previous
 * payload. It must be pure and must not throw on partial input: the form
 * also calls it while rendering an unnamed new plan, on unvalidated data, to
 * suggest the name.
 *
 * Pricing: the discount field writes the whole `pricing_policy`: its one
 * `discount` ({ type, value }, or null when the value is empty). Billing:
 * the frequency and expiration fields start from the stored `billing_policy`
 * keys the shape defines, and its trial's `length` and `unit`. No other key
 * is sent back: plan writes refuse keys the shape does not define, so a
 * field from other code cannot keep its own data in either payload.
 */

import { __ } from '@wordpress/i18n';
import { NameEdit } from '../components/fields/name-field';
import { FrequencyEdit } from '../components/fields/frequency-field';
import { ExpirationEdit } from '../components/fields/expiration-field';
import { DiscountEdit } from '../components/fields/discount-field';
import { formatFrequency, formatDiscount, formatExpiration } from '../format';

/**
 * The `billing_policy` keys the shape defines. The server keeps the same list
 * (`BillingTerms::KEYS` in `src/Pricing/BillingTerms.php`): change both
 * together.
 */
const BILLING_KEYS = [
	'period',
	'interval',
	'min_cycles',
	'max_cycles',
	'trial_duration',
];

/**
 * The `trial_duration` keys the shape defines.
 */
const TRIAL_KEYS = [ 'length', 'unit' ];

/**
 * `object` with only the keys in `keys`.
 *
 * @param {Object}   object Source object.
 * @param {string[]} keys   Keys to keep.
 * @return {Object} Filtered copy.
 */
function pickKeys( object, keys ) {
	return Object.fromEntries(
		Object.entries( object ).filter( ( [ key ] ) => keys.includes( key ) )
	);
}

/**
 * The billing payload an edit starts from: the one built so far, else the
 * stored one, with only the keys the shape defines, in the trial too.
 *
 * @param {Object}      payload Payload built so far.
 * @param {Object|null} plan    Existing plan when editing, else null.
 * @return {Object} Billing payload to extend.
 */
function baseBillingPolicy( payload, plan ) {
	const billing = pickKeys(
		payload.billing_policy || plan?.billing_policy || {},
		BILLING_KEYS
	);
	const trial = billing.trial_duration;
	if ( trial && typeof trial === 'object' && ! Array.isArray( trial ) ) {
		billing.trial_duration = pickKeys( trial, TRIAL_KEYS );
	}
	return billing;
}

/**
 * The built-in field descriptors, in render order.
 *
 * @return {Array<Object>} Built-in descriptors.
 */
export function builtInFields() {
	return [
		{
			id: 'name',
			// `null` until the merchant types a name; the form shows and saves
			// a suggested name meanwhile. A stored plan loads its own name.
			default: { name: null },
			Edit: NameEdit,
			fromPlan: ( plan ) => ( { name: plan.name ?? '' } ),
			toPayload: ( formData, payload ) =>
				typeof formData.name === 'string'
					? { ...payload, name: formData.name.trim() }
					: payload,
			// Required, as the engine requires it; an emptied name is never
			// replaced with the suggested one.
			validate: ( formData ) =>
				typeof formData.name === 'string' && ! formData.name.trim()
					? {
							name: __(
								'Name is required.',
								'woocommerce-subscriptions-lite'
							),
					  }
					: null,
		},
		{
			id: 'frequency',
			default: { interval: 1, period: 'month' },
			Edit: FrequencyEdit,
			fromPlan: ( plan ) => ( {
				interval: plan.billing_policy?.interval || 1,
				period: plan.billing_policy?.period || 'month',
			} ),
			// A PATCH replaces the whole billing_policy, so an edit starts from
			// the stored payload to keep keys this form does not edit.
			toPayload: ( formData, payload, plan ) => ( {
				...payload,
				billing_policy: {
					...baseBillingPolicy( payload, plan ),
					period: formData.period,
					interval: Number( formData.interval ),
				},
			} ),
			validate: ( formData ) =>
				Number( formData.interval ) < 1
					? {
							interval: __(
								'Interval must be at least 1.',
								'woocommerce-subscriptions-lite'
							),
					  }
					: null,
			listColumn: {
				id: 'frequency',
				label: __( 'Frequency', 'woocommerce-subscriptions-lite' ),
				render: ( item, definitions ) =>
					formatFrequency( item, definitions ),
			},
		},
		{
			id: 'discount',
			default: {
				pricingType: 'percentage',
				pricingValue: '',
			},
			Edit: DiscountEdit,
			fromPlan: ( plan ) => {
				const discount = plan.pricing_policy?.discount;
				return {
					pricingType: discount?.type || 'percentage',
					pricingValue: discount?.value ?? '',
				};
			},
			toPayload: ( formData, payload ) => ( {
				...payload,
				pricing_policy: {
					discount:
						formData.pricingValue === ''
							? null
							: {
									type: formData.pricingType,
									value: Number( formData.pricingValue ),
							  },
				},
			} ),
			validate: ( formData ) => {
				const errors = {};
				if (
					formData.pricingValue !== '' &&
					Number( formData.pricingValue ) < 0
				) {
					errors.pricingValue = __(
						'Discount cannot be negative.',
						'woocommerce-subscriptions-lite'
					);
				}
				if (
					formData.pricingType === 'percentage' &&
					formData.pricingValue !== '' &&
					Number( formData.pricingValue ) > 100
				) {
					errors.pricingValue = __(
						'Percentage discount cannot exceed 100%.',
						'woocommerce-subscriptions-lite'
					);
				}
				return Object.keys( errors ).length ? errors : null;
			},
			listColumn: {
				id: 'discount',
				label: __( 'Discount', 'woocommerce-subscriptions-lite' ),
				render: ( item ) => formatDiscount( item ),
			},
		},
		{
			id: 'expiration',
			default: { expires: false, maxCycles: '' },
			Edit: ExpirationEdit,
			fromPlan: ( plan ) => {
				const maxCycles = plan.billing_policy?.max_cycles || '';
				return {
					expires: Number( maxCycles ) > 0,
					maxCycles,
				};
			},
			toPayload: ( formData, payload, plan ) => ( {
				...payload,
				billing_policy: {
					...baseBillingPolicy( payload, plan ),
					max_cycles: formData.expires
						? Number( formData.maxCycles )
						: null,
				},
			} ),
			validate: ( formData ) =>
				formData.expires && Number( formData.maxCycles ) < 1
					? {
							maxCycles: __(
								'Total payments must be at least 1.',
								'woocommerce-subscriptions-lite'
							),
					  }
					: null,
			listColumn: {
				id: 'expiration',
				label: __( 'Expiration', 'woocommerce-subscriptions-lite' ),
				render: ( item ) => formatExpiration( item ),
			},
		},
	];
}
