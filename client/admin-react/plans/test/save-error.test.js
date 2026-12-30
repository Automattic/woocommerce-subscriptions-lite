/**
 * Plan save-error message tests.
 */

import { getSaveErrorMessages } from '../utils/save-error';

const FALLBACK = 'Subscription plan could not be saved.';

describe( 'getSaveErrorMessages', () => {
	it( 'returns one item per field from data.errors, in key order', () => {
		const error = {
			code: 'rest_invalid_param',
			message: 'Invalid parameter(s): billing_policy, pricing_policy',
			data: {
				status: 400,
				params: {
					billing_policy:
						'billing_policy.max_cycles: Must be a positive integer, or empty for no limit.',
					pricing_policy:
						'pricing_policy.discount.value: Must not be negative. pricing_policy.discount.custom_key: Not a supported field.',
				},
				errors: {
					'billing_policy.max_cycles': [
						{
							code: 'out_of_bounds',
							message:
								'Must be a positive integer, or empty for no limit.',
							params: { min: 1 },
						},
					],
					'pricing_policy.discount.value': [
						{
							code: 'out_of_bounds',
							message: 'Must not be negative.',
							params: { min: 0 },
						},
					],
					'pricing_policy.discount.custom_key': [
						{
							code: 'additional_properties_forbidden',
							message: 'Not a supported field.',
							params: {},
						},
					],
				},
			},
		};

		expect( getSaveErrorMessages( error, FALLBACK ) ).toEqual( [
			'billing_policy.max_cycles: Must be a positive integer, or empty for no limit.',
			'pricing_policy.discount.value: Must not be negative.',
			'pricing_policy.discount.custom_key: Not a supported field.',
		] );
	} );

	it( 'joins several messages for one field into its item', () => {
		const error = {
			data: {
				errors: {
					'pricing_policy.discount.value': [
						{
							code: 'out_of_bounds',
							message: 'Must not be negative.',
						},
						{ code: 'other', message: 'Must be a whole number.' },
						{ code: 'empty', message: '' },
					],
				},
			},
		};

		expect( getSaveErrorMessages( error, FALLBACK ) ).toEqual( [
			'pricing_policy.discount.value: Must not be negative. Must be a whole number.',
		] );
	} );

	it( 'appends fieldless additional errors to the field items', () => {
		const error = {
			message: 'Invalid parameter(s): name',
			data: {
				params: { name: 'name: This field is required.' },
				errors: {
					name: [
						{
							code: 'required',
							message: 'This field is required.',
						},
					],
				},
			},
			additional_errors: [
				{
					code: 'other_refusal',
					message: 'Another extension said no.',
				},
				{ code: 'no_message', message: '' },
			],
		};

		expect( getSaveErrorMessages( error, FALLBACK ) ).toEqual( [
			'name: This field is required.',
			'Another extension said no.',
		] );
	} );

	it( 'appends fieldless additional errors to a fieldless message', () => {
		const error = {
			code: 'earlier_error',
			message: 'Plan rejected.',
			data: { status: 400 },
			additional_errors: [
				{
					code: 'other_refusal',
					message: 'Another extension said no.',
				},
			],
		};

		expect( getSaveErrorMessages( error, FALLBACK ) ).toEqual( [
			'Plan rejected.',
			'Another extension said no.',
		] );
	} );

	it( 'falls back to data.params when data.errors is absent', () => {
		const error = {
			message: 'Invalid parameter(s): name',
			data: {
				params: {
					name: 'name: This field is required.',
					other: '',
					bad: 5,
				},
			},
		};

		expect( getSaveErrorMessages( error, FALLBACK ) ).toEqual( [
			'name: This field is required.',
		] );
	} );

	it( 'falls back to the error message when params is empty', () => {
		const error = {
			code: 'earlier_error',
			message: 'Plan rejected.',
			data: { status: 400, params: {}, errors: {} },
		};

		expect( getSaveErrorMessages( error, FALLBACK ) ).toEqual( [
			'Plan rejected.',
		] );
	} );

	it( 'falls back to the error message when there is no data', () => {
		expect(
			getSaveErrorMessages( { message: 'Plan rejected.' }, FALLBACK )
		).toEqual( [ 'Plan rejected.' ] );
	} );

	it( 'falls back to the fallback when the message is empty', () => {
		expect(
			getSaveErrorMessages( { message: '', data: {} }, FALLBACK )
		).toEqual( [ FALLBACK ] );
	} );

	it( 'falls back to the fallback when there is no message', () => {
		expect(
			getSaveErrorMessages( { code: 'unknown', data: {} }, FALLBACK )
		).toEqual( [ FALLBACK ] );
	} );

	it.each( [ undefined, null, 'Network error', 42 ] )(
		'falls back to the fallback for a non-object error (%p)',
		( error ) => {
			expect( getSaveErrorMessages( error, FALLBACK ) ).toEqual( [
				FALLBACK,
			] );
		}
	);
} );
