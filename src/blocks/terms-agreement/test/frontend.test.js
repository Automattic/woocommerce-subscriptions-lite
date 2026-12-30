/**
 * Storefront block tests: when the texts show, what they contain, and the order button's label.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import {
	registerCheckoutBlock,
	registerCheckoutFilters,
} from '@woocommerce/blocks-checkout';

global.IS_REACT_ACT_ENVIRONMENT = true;

let mockOrderButtonText = '';

jest.mock( '../style.scss', () => ( {} ) );
jest.mock( '../use-order-button-label', () => ( {
	useOrderButtonLabel: () => '<b>Pay</b> $& go',
} ) );
jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( {
		registerCheckoutBlock: jest.fn(),
		registerCheckoutFilters: jest.fn(),
	} ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/settings',
	() => ( {
		getSetting: ( name ) =>
			( {
				'woocommerce-subscriptions-lite-terms-agreement_data': {
					disclosure:
						'[order_button] renews. <a href="/account">Cancel</a>.',
					agreement_sentence:
						'By selecting [order_button], you agree. [order_button]!',
					order_button_text: mockOrderButtonText,
				},
			} )[ name ],
	} ),
	{ virtual: true }
);

require( '../frontend' );

const { metadata, component: Block } =
	registerCheckoutBlock.mock.calls[ 0 ][ 0 ];

describe( 'terms agreement block', () => {
	let container;
	let root;

	const render = ( extensions ) =>
		act( () =>
			root.render( <Block className="theme" extensions={ extensions } /> )
		);

	beforeEach( () => {
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	it( 'is a block of the main column of the checkout', () => {
		expect( metadata.name ).toBe(
			'woocommerce-subscriptions-lite/terms-agreement'
		);
		expect( metadata.parent ).toEqual( [
			'woocommerce/checkout-fields-block',
		] );
	} );

	it( 'shows the disclosure, then the sentence, both with the plain label', () => {
		render( {
			'woocommerce-subscriptions-lite': { has_subscriptions: true },
		} );

		const [ disclosure, sentence ] =
			container.querySelectorAll( '.theme p' );
		expect( disclosure.textContent ).toBe(
			'<b>Pay</b> $& go renews. Cancel.'
		);
		expect( disclosure.querySelector( 'a' ).textContent ).toBe( 'Cancel' );
		expect( sentence.textContent ).toBe(
			'By selecting <b>Pay</b> $& go, you agree. <b>Pay</b> $& go!'
		);
	} );

	it( 'follows the cart', () => {
		render( {
			'woocommerce-subscriptions-lite': { has_subscriptions: true },
		} );
		render( {
			'woocommerce-subscriptions-lite': { has_subscriptions: false },
		} );
		expect( container.innerHTML ).toBe( '' );

		render( {} );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( "puts the merchant's text on the order button, when there is one", () => {
		const { placeOrderButtonLabel } =
			registerCheckoutFilters.mock.calls[ 0 ][ 1 ];

		mockOrderButtonText = 'Buy now';
		expect( placeOrderButtonLabel( 'Place Order' ) ).toBe( 'Buy now' );

		mockOrderButtonText = '';
		expect( placeOrderButtonLabel( 'Place Order' ) ).toBe( 'Place Order' );
	} );
} );
