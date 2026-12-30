/**
 * Storefront block tests: when the texts show, what they contain, and the label sent with the order.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { registerCheckoutBlock } from '@woocommerce/blocks-checkout';

global.IS_REACT_ACT_ENVIRONMENT = true;

const mockSetExtensionData = jest.fn();

jest.mock( '../style.scss', () => ( {} ) );
jest.mock( '@wordpress/data', () => ( {
	dispatch: () => ( { setExtensionData: mockSetExtensionData } ),
} ) );
jest.mock( '../use-order-button-label', () => ( {
	useOrderButtonLabel: () => '<b>Pay</b> $& go',
} ) );
jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( { registerCheckoutBlock: jest.fn() } ),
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

	afterEach( () => {
		act( () => root.unmount() );
		mockSetExtensionData.mockClear();
	} );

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

	it( 'sends the label it shows with the order, for a cart with a subscription', () => {
		render( {
			'woocommerce-subscriptions-lite': { has_subscriptions: true },
		} );

		expect( mockSetExtensionData ).toHaveBeenCalledTimes( 1 );
		expect( mockSetExtensionData ).toHaveBeenCalledWith(
			'woocommerce-subscriptions-lite',
			{ order_button_label: '<b>Pay</b> $& go' }
		);

		render( {
			'woocommerce-subscriptions-lite': { has_subscriptions: false },
		} );
		expect( mockSetExtensionData ).toHaveBeenCalledTimes( 1 );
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
} );
