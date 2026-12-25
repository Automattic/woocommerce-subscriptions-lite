/**
 * Order button label tests: the same sources, in the same order, as WooCommerce's button.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';

global.IS_REACT_ACT_ENVIRONMENT = true;

let mockActivePaymentMethod;
let mockPaymentMethods;
let mockFilter;

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( mapSelect ) =>
		mapSelect( () => ( {
			getActivePaymentMethod: () => mockActivePaymentMethod,
		} ) ),
} ) );
jest.mock( '@woocommerce/block-data', () => ( { paymentStore: {} } ), {
	virtual: true,
} );
jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( {
		applyCheckoutFilter: ( { filterName, defaultValue } ) =>
			mockFilter( filterName, defaultValue ),
	} ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/blocks-registry',
	() => ( { getPaymentMethods: () => mockPaymentMethods } ),
	{ virtual: true }
);

/**
 * Load the hook on a page with the given "Actions" block, then read the label.
 *
 * @param {string} actionsBlock Attributes of the block's markup.
 * @return {string} Label.
 */
function getLabel( actionsBlock = '' ) {
	document.body.innerHTML = `<div data-block-name="woocommerce/checkout-actions-block" ${ actionsBlock }></div>`;

	let useOrderButtonLabel;
	jest.isolateModules( () => {
		( { useOrderButtonLabel } = require( '../use-order-button-label' ) );
	} );
	// WooCommerce replaces the markup when the checkout renders.
	document.body.innerHTML = '';

	let label;
	function Probe() {
		label = useOrderButtonLabel();
		return null;
	}
	const root = createRoot( document.createElement( 'div' ) );
	act( () => root.render( <Probe /> ) );
	act( () => root.unmount() );

	return label;
}

describe( 'useOrderButtonLabel', () => {
	beforeEach( () => {
		mockActivePaymentMethod = 'card';
		mockPaymentMethods = { card: {} };
		mockFilter = ( filterName, label ) => label;
	} );

	it( "is WooCommerce's default without any other label", () => {
		expect( getLabel() ).toBe( 'Place Order' );
	} );

	it( 'is the label typed in the "Actions" block', () => {
		expect( getLabel( 'data-place-order-button-label="Buy"' ) ).toBe(
			'Buy'
		);
	} );

	it( 'is the label of the selected payment method first', () => {
		mockPaymentMethods.card.placeOrderButtonLabel = 'Pay by card';

		expect( getLabel( 'data-place-order-button-label="Buy"' ) ).toBe(
			'Pay by card'
		);
	} );

	it( 'has a default before a payment method is selected', () => {
		mockActivePaymentMethod = '';

		expect( getLabel() ).toBe( 'Place Order' );
	} );

	it( 'goes through the filter of the button', () => {
		mockFilter = ( filterName, label ) => `${ filterName }: ${ label }`;

		expect( getLabel() ).toBe( 'placeOrderButtonLabel: Place Order' );
	} );
} );
