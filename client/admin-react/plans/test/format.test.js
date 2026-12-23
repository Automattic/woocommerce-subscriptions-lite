/**
 * Display formatter tests.
 */

import {
	EMPTY_VALUE,
	formatCurrency,
	formatDiscount,
	formatExpiration,
	formatFrequency,
	formatPlanName,
} from '../format';
import { normalizeDefinitions } from '../definitions';

const USD = {
	code: 'USD',
	symbol: '$',
	position: 'left',
	thousandSeparator: ',',
	decimalSeparator: '.',
	decimals: 2,
};

describe( 'EMPTY_VALUE', () => {
	it( 'is the em dash character', () => {
		expect( EMPTY_VALUE ).toBe( '\u2014' );
	} );
} );

describe( 'formatCurrency', () => {
	it( 'formats with the default (bootstrap fallback) currency', () => {
		expect( formatCurrency( 10 ) ).toBe( '$10.00' );
	} );

	it( 'applies thousand and decimal separators', () => {
		expect( formatCurrency( 1234.5, USD ) ).toBe( '$1,234.50' );
		expect(
			formatCurrency( 1234.5, {
				...USD,
				symbol: '€',
				position: 'right_space',
				thousandSeparator: '.',
				decimalSeparator: ',',
			} )
		).toBe( '1.234,50 €' );
	} );

	it( 'respects the decimals count', () => {
		expect( formatCurrency( 10, { ...USD, decimals: 0 } ) ).toBe( '$10' );
		expect( formatCurrency( 10, { ...USD, decimals: 3 } ) ).toBe(
			'$10.000'
		);
	} );

	it.each( [
		[ 'left', '$10.00' ],
		[ 'right', '10.00$' ],
		[ 'left_space', '$ 10.00' ],
		[ 'right_space', '10.00 $' ],
	] )( 'places the symbol for position %s', ( position, expected ) => {
		expect( formatCurrency( 10, { ...USD, position } ) ).toBe( expected );
	} );
} );

describe( 'formatDiscount', () => {
	const plan = ( discount ) => ( {
		pricing_policy: { discount },
	} );

	it( 'renders a percentage discount', () => {
		expect(
			formatDiscount( plan( { type: 'percentage', value: 14 } ), USD )
		).toBe( '14%' );
	} );

	it( 'renders a fixed amount discount as currency', () => {
		expect(
			formatDiscount( plan( { type: 'fixed_amount', value: 10 } ), USD )
		).toBe( '$10.00' );
	} );

	it( 'renders the placeholder for a stored set price', () => {
		expect(
			formatDiscount( plan( { type: 'price', value: 5.5 } ), USD )
		).toBe( EMPTY_VALUE );
	} );

	it( 'renders the placeholder when there is no discount', () => {
		expect( formatDiscount( plan( null ), USD ) ).toBe( EMPTY_VALUE );
		expect( formatDiscount( {}, USD ) ).toBe( EMPTY_VALUE );
	} );

	it( 'renders the placeholder for an unknown type', () => {
		expect(
			formatDiscount( plan( { type: 'tiered', value: 5 } ), USD )
		).toBe( EMPTY_VALUE );
	} );
} );

describe( 'formatExpiration', () => {
	it( 'renders a payment count', () => {
		expect(
			formatExpiration( { billing_policy: { max_cycles: 5 } } )
		).toBe( '5 payments' );
	} );

	it( 'uses the singular form for one payment', () => {
		expect(
			formatExpiration( { billing_policy: { max_cycles: 1 } } )
		).toBe( '1 payment' );
	} );

	it( 'renders the placeholder for open-ended plans', () => {
		expect(
			formatExpiration( { billing_policy: { max_cycles: null } } )
		).toBe( EMPTY_VALUE );
		expect( formatExpiration( {} ) ).toBe( EMPTY_VALUE );
	} );
} );

describe( 'formatFrequency', () => {
	const definitions = normalizeDefinitions( {} );

	it( 'includes the interval for a single-interval cadence', () => {
		expect(
			formatFrequency(
				{ billing_policy: { interval: 1, period: 'month' } },
				definitions
			)
		).toBe( '1 month' );
	} );

	it( 'renders interval and plural unit for multi-interval cadences', () => {
		expect(
			formatFrequency(
				{ billing_policy: { interval: 3, period: 'week' } },
				definitions
			)
		).toBe( '3 weeks' );
	} );
} );

describe( 'formatPlanName', () => {
	const nameOf = ( billing, discount = null, currency = USD ) =>
		formatPlanName(
			{
				billing_policy: { max_cycles: null, ...billing },
				pricing_policy: { discount },
			},
			currency
		);
	const MONTHLY = { period: 'month', interval: 1 };
	const percentage = ( value ) => ( { type: 'percentage', value } );
	const amount = ( value ) => ( { type: 'fixed_amount', value } );

	it.each( [
		[ 'day', 'Every day', 'Every 3 days' ],
		[ 'week', 'Every week', 'Every 3 weeks' ],
		[ 'month', 'Every month', 'Every 3 months' ],
		[ 'year', 'Every year', 'Every 3 years' ],
	] )( 'names the frequency per %s', ( period, single, several ) => {
		expect( nameOf( { period, interval: 1 } ) ).toBe( single );
		expect( nameOf( { period, interval: 3 } ) ).toBe( several );
	} );

	it.each( [
		[ percentage( 10 ), 'Every month, 10% off' ],
		[ percentage( 12.5 ), 'Every month, 12.5% off' ],
		[ amount( 5 ), 'Every month, $5 off' ],
		[ amount( 5.5 ), 'Every month, $5.50 off' ],
		[ amount( 1500 ), 'Every month, $1,500 off' ],
	] )( 'adds the discount %j', ( discount, name ) => {
		expect( nameOf( MONTHLY, discount ) ).toBe( name );
	} );

	it( 'follows the store currency format', () => {
		const EUR = {
			...USD,
			symbol: '€',
			position: 'right_space',
			decimalSeparator: ',',
		};
		expect( nameOf( MONTHLY, amount( 5.5 ), EUR ) ).toBe(
			'Every month, 5,50 € off'
		);
	} );

	it( 'adds the number of payments before the discount', () => {
		const fixed = { ...MONTHLY, max_cycles: 6 };
		expect( nameOf( fixed ) ).toBe( 'Every month for 6 payments' );
		expect( nameOf( fixed, percentage( 10 ) ) ).toBe(
			'Every month for 6 payments, 10% off'
		);
		expect( nameOf( { ...MONTHLY, max_cycles: 1 } ) ).toBe(
			'Every month for 1 payment'
		);
	} );

	it.each( [
		[ 'a zero percentage', percentage( 0 ) ],
		[ 'a zero amount', amount( 0 ) ],
		[ 'an unknown type', { type: 'price', value: 15 } ],
	] )( 'leaves out %s', ( _label, discount ) => {
		expect( nameOf( MONTHLY, discount ) ).toBe( 'Every month' );
	} );
} );
