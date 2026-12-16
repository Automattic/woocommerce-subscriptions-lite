/**
 * Registry-driven transforms tests.
 */

import { addFilter, removeFilter } from '@wordpress/hooks';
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
		one_time_fees: [
			{ kind: 'signup_fee', amount: 5, taxable: false, tax_class: null },
		],
	},
	status: 'active',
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
		// A new plan has no name yet: the form suggests one from the frequency.
		expect( defaults.name ).toBeNull();
		expect( defaults ).not.toHaveProperty( 'description' );
	} );

	it( 'maps a plan to form data', () => {
		const registry = buildFieldRegistry();
		const formData = planToFormData( registry, samplePlan );
		expect( formData ).toMatchObject( {
			name: 'Monthly',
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

		// The stored name is sent back as is, never a derived label.
		expect( payload.name ).toBe( 'Monthly' );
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

	it( 'preserves engine data the registry does not own (one_time_fees)', () => {
		const registry = buildFieldRegistry();
		const formData = planToFormData( registry, samplePlan );
		const payload = formDataToPayload( registry, formData, samplePlan );
		expect( payload.pricing_policy.one_time_fees ).toEqual(
			samplePlan.pricing_policy.one_time_fees
		);
	} );

	it( 'keeps billing keys the form does not edit when editing', () => {
		const registry = buildFieldRegistry();
		const plan = {
			...samplePlan,
			billing_policy: {
				...samplePlan.billing_policy,
				trial_duration: { length: 7, unit: 'day' },
				min_cycles: 2,
			},
		};
		const formData = {
			...planToFormData( registry, plan ),
			interval: 3,
			expires: false,
		};

		expect(
			formDataToPayload( registry, formData, plan ).billing_policy
		).toEqual( {
			period: 'month',
			interval: 3,
			max_cycles: null,
			trial_duration: { length: 7, unit: 'day' },
			min_cycles: 2,
		} );
	} );

	it( 'does not send back a stored pricing key the shape does not define', () => {
		const registry = buildFieldRegistry();
		const plan = {
			...samplePlan,
			pricing_policy: {
				...samplePlan.pricing_policy,
				custom_key: { kept: true },
			},
		};
		const formData = planToFormData( registry, plan );

		expect(
			formDataToPayload( registry, formData, plan ).pricing_policy
		).toEqual( samplePlan.pricing_policy );
	} );

	it( 'does not send back a stored billing key the shape does not define', () => {
		const registry = buildFieldRegistry();
		const plan = {
			...samplePlan,
			billing_policy: {
				...samplePlan.billing_policy,
				custom_key: { kept: true },
			},
		};
		const formData = planToFormData( registry, plan );

		expect(
			formDataToPayload( registry, formData, plan ).billing_policy
		).toEqual( samplePlan.billing_policy );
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

	it( 'sets the default status when creating', () => {
		const registry = buildFieldRegistry();
		const formData = makeDefaultFormData( registry );
		const payload = formDataToPayload( registry, formData, null );
		expect( payload.status ).toBe( 'active' );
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
		expect( errors.name ).toBeUndefined();
	} );

	describe( 'plan name', () => {
		it( 'leaves an unnamed new plan for the form to name', () => {
			// The form fills in the suggested name (see plan-form-name.test.js);
			// the descriptor reads only its own key.
			const registry = buildFieldRegistry();
			const payload = formDataToPayload(
				registry,
				makeDefaultFormData( registry ),
				null
			);
			expect( payload ).not.toHaveProperty( 'name' );
		} );

		it( 'keeps the stored name when the cadence changes', () => {
			const registry = buildFieldRegistry();
			const formData = {
				...planToFormData( registry, samplePlan ),
				interval: 1,
				period: 'year',
			};
			const payload = formDataToPayload( registry, formData, samplePlan );
			expect( payload.name ).toBe( 'Monthly' );
		} );

		it( 'sends a renamed plan with surrounding whitespace trimmed', () => {
			const registry = buildFieldRegistry();
			const formData = {
				...planToFormData( registry, samplePlan ),
				name: '  Coffee refill  ',
			};
			const payload = formDataToPayload( registry, formData, samplePlan );
			expect( payload.name ).toBe( 'Coffee refill' );
		} );

		it.each( [
			[ 'an empty string', '' ],
			[ 'whitespace only', '   ' ],
		] )(
			'requires a name when it is %s, without falling back',
			( _description, name ) => {
				const registry = buildFieldRegistry();
				const formData = {
					...planToFormData( registry, samplePlan ),
					name,
				};
				expect( formErrors( registry, formData ).name ).toBe(
					'Name is required.'
				);
			}
		);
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
			).toEqual( {
				discount: null,
				one_time_fees: samplePlan.pricing_policy.one_time_fees,
			} );
		} );

		it( 'keeps the stored fees when the discount is edited', () => {
			expect(
				payloadFor( samplePlan, {
					pricingType: 'fixed_amount',
					pricingValue: '2.5',
				} ).pricing_policy
			).toEqual( {
				discount: { type: 'fixed_amount', value: 2.5 },
				one_time_fees: samplePlan.pricing_policy.one_time_fees,
			} );
		} );

		it( 'reads a plan with no discount as an empty value', () => {
			const registry = buildFieldRegistry();
			const plan = {
				...samplePlan,
				pricing_policy: { discount: null, one_time_fees: [] },
			};

			expect( planToFormData( registry, plan ) ).toMatchObject( {
				pricingType: 'percentage',
				pricingValue: '',
			} );
			expect( payloadFor( plan ).pricing_policy ).toEqual(
				plan.pricing_policy
			);
		} );

		it( 'sends an empty fee list for a plan without stored pricing', () => {
			const plan = { ...samplePlan, pricing_policy: null };

			expect(
				payloadFor( plan, { pricingValue: '5' } ).pricing_policy
			).toEqual( {
				discount: { type: 'percentage', value: 5 },
				one_time_fees: [],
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
		const NAMESPACE = 'test/min-cycles';

		beforeEach( () => {
			addFilter( PLAN_FIELDS_FILTER, NAMESPACE, ( fields ) => [
				...fields,
				{
					id: 'minCycles',
					group: 'billing',
					default: { minCycles: '' },
					fromPlan: ( plan ) => ( {
						minCycles: plan.billing_policy?.min_cycles || '',
					} ),
					toPayload: ( formData, payload ) => ( {
						...payload,
						billing_policy: {
							...( payload.billing_policy || {} ),
							min_cycles:
								formData.minCycles === ''
									? null
									: Number( formData.minCycles ),
						},
					} ),
				},
			] );
		} );

		afterEach( () => {
			removeFilter( PLAN_FIELDS_FILTER, NAMESPACE );
		} );

		it( 'round-trips an injected field with no Lite core changes', () => {
			const registry = buildFieldRegistry();
			const plan = {
				...samplePlan,
				billing_policy: {
					...samplePlan.billing_policy,
					min_cycles: 2,
				},
			};
			const formData = planToFormData( registry, plan );
			expect( formData.minCycles ).toBe( 2 );

			const payload = formDataToPayload( registry, formData, plan );
			expect( payload.billing_policy.min_cycles ).toBe( 2 );
		} );
	} );

	describe( 'injected name field', () => {
		const NAMESPACE = 'test/custom-name';

		afterEach( () => {
			removeFilter( PLAN_FIELDS_FILTER, NAMESPACE );
		} );

		it( 'wins over the built-in name when registered after it', () => {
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
