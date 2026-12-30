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

let mockCheckboxLabel = '';
let mockIsDisplayed = true;
const mockSetElement = jest.fn();
let mockOrderButtonText = '';

jest.mock( '../style.scss', () => ( {} ) );
jest.mock( '../agreement-checkbox', () => ( {
	AgreementCheckbox: ( { label } ) => (
		<div className="checkbox">{ label }</div>
	),
} ) );
jest.mock( '../use-is-displayed', () => ( {
	useIsDisplayed: () => [ mockSetElement, mockIsDisplayed ],
} ) );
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
					agreement_checkbox_label: mockCheckboxLabel,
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
		mockSetElement.mockClear();
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		mockCheckboxLabel = '';
		mockIsDisplayed = true;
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

	it( 'shows the checkbox of the storefront when it has a label', () => {
		mockCheckboxLabel = 'I agree.';
		render( {
			'woocommerce-subscriptions-lite': { has_subscriptions: true },
		} );

		expect( container.querySelectorAll( '.theme p' ) ).toHaveLength( 1 );
		expect(
			container.querySelector( '.theme .checkbox' ).textContent
		).toBe( 'I agree.' );
	} );

	it( 'has neither the checkbox nor the sentence while the disclosure is not displayed', () => {
		mockCheckboxLabel = 'I agree.';
		mockIsDisplayed = false;
		render( {
			'woocommerce-subscriptions-lite': { has_subscriptions: true },
		} );

		const disclosure = container.querySelector( '.theme p' );
		expect( container.querySelector( '.theme' ).children ).toHaveLength(
			1
		);
		expect( mockSetElement ).toHaveBeenCalledWith( disclosure );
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
