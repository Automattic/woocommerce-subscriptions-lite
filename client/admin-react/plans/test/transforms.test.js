/**
 * Registry-driven transforms tests.
 */

import { addFilter, removeFilter } from '@wordpress/hooks';
import { normalizeDefinitions } from '../definitions';
import { buildFieldRegistry, PLAN_FIELDS_FILTER } from '../fields';
import {
	formDataToPayload,
	formErrors,
	makeDefaultFormData,
	planToFormData,
	viewToQuery,
} from '../transforms';

const samplePlan = {
	id: 5,
	name: 'Monthly',
	description: 'A monthly plan',
	billing_policy: { period: 'month', interval: 2, max_cycles: 6 },
	pricing_policy: {
		discount: { type: 'percentage', value: 10 },
	},
};

describe( 'registry transforms', () => {
	it( 'produces default form data for a create', () => {
		const registry = buildFieldRegistry();
		const defaults = makeDefaultFormData( registry );
		expect( defaults ).toMatchObject( {
			interval: 1,
			period: 'month',
			expires: false,
			pricingType: 'percentage',
			pricingValue: '',
		} );
		// The name is built on save, never held by the form.
		expect( defaults ).not.toHaveProperty( 'name' );
		expect( defaults ).not.toHaveProperty( 'description' );
	} );

	it( 'refuses a limit of one payment, which would never renew', () => {
		const registry = buildFieldRegistry();
		const withPayments = ( maxCycles ) => ( {
			...makeDefaultFormData( registry ),
			expires: true,
			maxCycles,
		} );
		expect( formErrors( registry, withPayments( '1' ) ).maxCycles ).toBe(
			'Total payments must be at least 2.'
		);
		expect(
			formErrors( registry, withPayments( '2' ) )
		).not.toHaveProperty( 'maxCycles' );
	} );

	it( 'maps a plan to form data', () => {
		const registry = buildFieldRegistry();
		const formData = planToFormData( registry, samplePlan );
		expect( formData ).toMatchObject( {
			interval: 2,
			period: 'month',
			expires: true,
			maxCycles: 6,
			pricingType: 'percentage',
			pricingValue: 10,
		} );
	} );

	it( 'round-trips a plan through form data and back to a payload', () => {
		const registry = buildFieldRegistry();
		const formData = planToFormData( registry, samplePlan );
		const payload = formDataToPayload( registry, formData, samplePlan );

		// The stored name is replaced with the one built from the settings.
		expect( payload.name ).toBe( 'Every 2 months for 6 payments, 10% off' );
		expect( payload ).not.toHaveProperty( 'description' );
		expect( payload.billing_policy ).toMatchObject( {
			period: 'month',
			interval: 2,
			max_cycles: 6,
		} );
		expect( payload.pricing_policy ).toEqual( samplePlan.pricing_policy );
		// No status key when editing.
		expect( payload.status ).toBeUndefined();
	} );

	it.each( [
		[
			'pricing',
			'pricing_policy',
			{
				one_time_fees: [ { kind: 'setup', amount: 5 } ],
				custom_key: { kept: true },
			},
		],
		[ 'billing', 'billing_policy', { custom_key: { kept: true } } ],
		[
			'trial and minimum',
			'billing_policy',
			{ trial_duration: { length: 7, unit: 'day' }, min_cycles: 2 },
		],
	] )(
		'does not send back stored %s keys the shape does not define',
		( _label, key, extra ) => {
			const registry = buildFieldRegistry();
			const plan = {
				...samplePlan,
				[ key ]: { ...samplePlan[ key ], ...extra },
			};
			const formData = planToFormData( registry, plan );

			expect(
				formDataToPayload( registry, formData, plan )[ key ]
			).toEqual( samplePlan[ key ] );
		}
	);

	it( 'offers only the percentage and fixed amount discount types by default', () => {
		expect(
			normalizeDefinitions( {} ).pricingTypes.map(
				( type ) => type.value
			)
		).toEqual( [ 'percentage', 'fixed_amount' ] );
	} );

	it( 'sends only the edited billing keys for a new plan', () => {
		const registry = buildFieldRegistry();
		const payload = formDataToPayload(
			registry,
			makeDefaultFormData( registry )
		);

		expect( payload.billing_policy ).toEqual( {
			period: 'month',
			interval: 1,
			max_cycles: null,
		} );
	} );

	it( 'queries the list in id order by default', () => {
		expect( viewToQuery( {} ) ).toMatchObject( {
			orderby: 'id',
			order: 'asc',
		} );
	} );

	it( 'sends no status when creating', () => {
		const registry = buildFieldRegistry();
		const formData = makeDefaultFormData( registry );
		const payload = formDataToPayload( registry, formData, null );
		expect( payload.status ).toBeUndefined();
	} );

	it( 'reports validation errors from descriptors', () => {
		const registry = buildFieldRegistry();
		const errors = formErrors( registry, {
			...makeDefaultFormData( registry ),
			interval: 0,
			pricingType: 'percentage',
			pricingValue: 150,
		} );
		expect( errors.interval ).toBeTruthy();
		expect( errors.pricingValue ).toBeTruthy();
	} );

	describe( 'plan name', () => {
		it( 'names a new plan after its settings', () => {
			const registry = buildFieldRegistry();
			const payload = formDataToPayload(
				registry,
				makeDefaultFormData( registry )
			);
			expect( payload.name ).toBe( 'Every month' );
		} );

		it( 'names an edited plan after its new settings', () => {
			const registry = buildFieldRegistry();
			const formData = {
				...planToFormData( registry, samplePlan ),
				interval: 1,
				period: 'year',
				expires: false,
			};
			const payload = formDataToPayload( registry, formData, samplePlan );
			expect( payload.name ).toBe( 'Every year, 10% off' );
		} );

		it( 'uses the store currency for an amount off', () => {
			const registry = buildFieldRegistry();
			const payload = formDataToPayload( registry, {
				...makeDefaultFormData( registry ),
				pricingType: 'fixed_amount',
				pricingValue: 5,
			} );
			expect( payload.name ).toBe( 'Every month, $5 off' );
		} );

		it( 'follows the saved billing policy, not the frequency form keys', () => {
			// A frequency field with its own form keys that writes the same
			// billing_policy shape.
			const customFrequency = {
				id: 'frequency',
				default: { every: 2, unit: 'week' },
				toPayload: ( formData, payload ) => ( {
					...payload,
					billing_policy: {
						interval: formData.every,
						period: formData.unit,
					},
				} ),
			};
			const registry = buildFieldRegistry().map( ( field ) =>
				field.id === 'frequency' ? customFrequency : field
			);
			const payload = formDataToPayload(
				registry,
				makeDefaultFormData( registry )
			);
			expect( payload.name ).toBe( 'Every 2 weeks' );
		} );
	} );

	describe( 'discount', () => {
		const payloadFor = ( plan, patch = {} ) => {
			const registry = buildFieldRegistry();
			const formData = {
				...planToFormData( registry, plan ),
				...patch,
			};
			return formDataToPayload( registry, formData, plan );
		};

		it( 'writes an emptied value as no discount', () => {
			expect(
				payloadFor( samplePlan, { pricingValue: '' } ).pricing_policy
			).toEqual( { discount: null } );
		} );

		it( 'writes an edited discount', () => {
			expect(
				payloadFor( samplePlan, {
					pricingType: 'fixed_amount',
					pricingValue: '2.5',
				} ).pricing_policy
			).toEqual( {
				discount: { type: 'fixed_amount', value: 2.5 },
			} );
		} );

		it( 'reads a plan with no discount as an empty value', () => {
			const registry = buildFieldRegistry();
			const plan = {
				...samplePlan,
				pricing_policy: { discount: null },
			};

			expect( planToFormData( registry, plan ) ).toMatchObject( {
				pricingType: 'percentage',
				pricingValue: '',
			} );
			expect( payloadFor( plan ).pricing_policy ).toEqual(
				plan.pricing_policy
			);
		} );

		it( 'writes a discount for a plan without stored pricing', () => {
			const plan = { ...samplePlan, pricing_policy: null };

			expect(
				payloadFor( plan, { pricingValue: '5' } ).pricing_policy
			).toEqual( {
				discount: { type: 'percentage', value: 5 },
			} );
		} );

		it( 'sends numbers, never numeric strings', () => {
			const payload = payloadFor( samplePlan, {
				interval: '3',
				expires: true,
				maxCycles: '12',
				pricingValue: '10',
			} );

			expect( typeof payload.billing_policy.interval ).toBe( 'number' );
			expect( typeof payload.billing_policy.max_cycles ).toBe( 'number' );
			expect( payload.pricing_policy.discount ).toEqual( {
				type: 'percentage',
				value: 10,
			} );
		} );

		it( 'writes a zero value as a zero discount, not as none', () => {
			expect(
				payloadFor( samplePlan, { pricingValue: '0' } ).pricing_policy
					.discount
			).toEqual( { type: 'percentage', value: 0 } );
		} );
	} );

	describe( 'injected fields', () => {
		const NAMESPACE = 'test/description';

		beforeEach( () => {
			addFilter( PLAN_FIELDS_FILTER, NAMESPACE, ( fields ) => [
				...fields,
				{
					id: 'description',
					default: { description: '' },
					fromPlan: ( plan ) => ( {
						description: plan.description || '',
					} ),
					toPayload: ( formData, payload ) => ( {
						...payload,
						description: formData.description,
					} ),
				},
			] );
		} );

		afterEach( () => {
			removeFilter( PLAN_FIELDS_FILTER, NAMESPACE );
		} );

		it( 'round-trips an injected field with no Lite core changes', () => {
			const registry = buildFieldRegistry();
			const formData = planToFormData( registry, samplePlan );
			expect( formData.description ).toBe( 'A monthly plan' );

			const payload = formDataToPayload( registry, formData, samplePlan );
			expect( payload.description ).toBe( 'A monthly plan' );
		} );
	} );

	describe( 'injected name field', () => {
		const NAMESPACE = 'test/custom-name';

		afterEach( () => {
			removeFilter( PLAN_FIELDS_FILTER, NAMESPACE );
		} );

		it( 'wins over the generated name', () => {
			addFilter( PLAN_FIELDS_FILTER, NAMESPACE, ( fields ) => [
				...fields,
				{
					id: 'customName',
					toPayload: ( formData, payload ) => ( {
						...payload,
						name: 'Custom name',
					} ),
				},
			] );
			const registry = buildFieldRegistry();
			const payload = formDataToPayload(
				registry,
				planToFormData( registry, samplePlan ),
				samplePlan
			);
			expect( payload.name ).toBe( 'Custom name' );
		} );
	} );
} );
