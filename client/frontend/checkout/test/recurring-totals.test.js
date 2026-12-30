/**
 * The recurring totals of the Cart and Checkout blocks: when they show, and which amounts.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { RecurringTotals } from '../recurring-totals';

global.IS_REACT_ACT_ENVIRONMENT = true;

let mockSettings = {};

jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( {
		Panel: ( { title, children } ) => (
			<section data-title={ title }>{ children }</section>
		),
		Subtotal: ( { values } ) => (
			<p>{ `Subtotal: ${ values.total_items }` }</p>
		),
		TotalsItem: ( { label, value, description } ) => (
			<div className="row">
				{ label }: { value } { description }
			</div>
		),
		TotalsTaxes: ( { values } ) => (
			<p>{ `Taxes: ${ values.total_tax }` }</p>
		),
		TotalsWrapper: ( { children } ) => children,
	} ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/price-format',
	() => ( { getCurrencyFromPriceResponse: () => ( {} ) } ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/settings',
	() => ( {
		getSetting: ( name, fallback ) => mockSettings[ name ] ?? fallback,
	} ),
	{ virtual: true }
);

const recurringTotals = {
	label: 'Monthly recurring total',
	total: '2310',
	first_renewal_date: 'January 29, 2027',
	length_text: '',
};
const cart = {
	cartNeedsShipping: true,
	shippingRates: [
		{
			shipping_rates: [
				{ name: 'Flat rate', selected: true },
				{ name: 'Express', selected: false },
			],
		},
	],
	cartTotals: {
		total_items: '1800',
		total_discount: '200',
		total_discount_tax: '20',
		total_shipping: '500',
		total_shipping_tax: '50',
		total_tax: '210',
	},
};

describe( 'recurring totals', () => {
	let container;
	let root;

	const render = ( totals, changes = {} ) => {
		act( () =>
			root.render(
				<RecurringTotals
					cart={ { ...cart, ...changes } }
					extensions={ {
						'woocommerce-subscriptions-lite': {
							recurring_totals: totals,
						},
					} }
				/>
			)
		);
		return container.textContent;
	};

	beforeEach( () => {
		mockSettings = {};
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	it( 'show nothing without a subscription to total', () => {
		expect( render( null ) ).toBe( '' );
	} );

	it( 'show the total, its first renewal and the breakdown', () => {
		const text = render( recurringTotals );

		expect( text ).toContain(
			'Monthly recurring total: 2310 Starting: January 29, 2027'
		);
		expect( text ).toContain( 'Subtotal: 1800' );
		expect( text ).toContain( 'Discount: -200' );
		expect( text ).toContain( 'Shipping: 500 via Flat rate' );
		expect( text ).toContain( 'Taxes: 210' );
	} );

	it( 'include tax in the amounts when the cart does', () => {
		mockSettings = { displayCartPricesIncludingTax: true };
		const text = render( recurringTotals );

		expect( text ).toContain( 'Discount: -220' );
		expect( text ).toContain( 'Shipping: 550' );
		expect( text ).not.toContain( 'Taxes' );
	} );

	it( 'show how long a fixed-length subscription runs', () => {
		const length = '12 payments, last one on November 29, 2027';

		expect(
			render( { ...recurringTotals, length_text: length } )
		).toContain( length );
	} );

	it( 'leave shipping out until a method is selected', () => {
		expect(
			render( recurringTotals, { shippingRates: [] } )
		).not.toContain( 'Shipping' );
	} );
} );
