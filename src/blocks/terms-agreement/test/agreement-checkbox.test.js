/**
 * Agreement checkbox tests: the tick, and what the checkout request carries, while the block is
 * displayed and when it goes away.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createReduxStore, register, select } from '@wordpress/data';
import { createRoot } from '@wordpress/element';
import { AgreementCheckbox } from '../agreement-checkbox';

global.IS_REACT_ACT_ENVIRONMENT = true;

let mockIsDisplayed;
const mockSetElement = jest.fn();
const mockControl = jest.fn();

jest.mock( '../use-is-displayed', () => ( {
	useIsDisplayed: () => [ mockSetElement, mockIsDisplayed ],
} ) );
jest.mock(
	'@woocommerce/block-data',
	() => ( { checkoutStore: 'wc/store/checkout' } ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/blocks-components',
	() => ( {
		ValidatedCheckboxControl: ( props ) => {
			mockControl( props );
			const { id, label, checked, required, onChange } = props;
			return (
				<label htmlFor={ id }>
					<input
						id={ id }
						type="checkbox"
						checked={ checked }
						required={ required }
						onChange={ ( { target } ) =>
							onChange( target.checked )
						}
					/>
					{ label }
				</label>
			);
		},
	} ),
	{ virtual: true }
);

// WooCommerce's rule: the data of a namespace is merged, unless it is replaced.
register(
	createReduxStore( 'wc/store/checkout', {
		reducer: ( state = {}, { type, namespace, data, replace } ) =>
			type === 'SET_EXTENSION_DATA'
				? {
						...state,
						[ namespace ]: replace
							? data
							: { ...state[ namespace ], ...data },
				  }
				: state,
		actions: {
			setExtensionData: ( namespace, data, replace = false ) => ( {
				type: 'SET_EXTENSION_DATA',
				namespace,
				data,
				replace,
			} ),
		},
		selectors: { getExtensionData: ( state ) => state },
	} )
);

describe( 'AgreementCheckbox', () => {
	const label = <span>I agree.</span>;
	let container;
	let root;

	const render = ( isDisplayed ) => {
		mockIsDisplayed = isDisplayed;
		act( () => root.render( <AgreementCheckbox label={ label } /> ) );
	};

	const getCheckbox = () =>
		container.querySelector(
			'#woocommerce_subscriptions_lite_agreement_checkbox'
		);

	const click = () => act( () => getCheckbox().click() );

	const getRequestData = () =>
		select( 'wc/store/checkout' ).getExtensionData()[
			'woocommerce-subscriptions-lite-terms-agreement'
		] ?? {};

	beforeEach( () => {
		mockControl.mockClear();
		mockSetElement.mockClear();
		container = document.createElement( 'div' );
		document.body.append( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'has only the measured wrapper while it is not displayed', () => {
		render( false );

		const wrapper = container.querySelector(
			'.wc-subscriptions-lite-agreement-checkbox'
		);
		expect( mockSetElement ).toHaveBeenCalledWith( wrapper );
		expect( wrapper.innerHTML ).toBe( '' );
		expect( getRequestData() ).toEqual( {} );
	} );

	it( 'starts required, without a tick, and tells the server so', () => {
		render( true );

		expect( getCheckbox().checked ).toBe( false );
		expect( getCheckbox().required ).toBe( true );
		expect( container.querySelector( 'label' ).textContent ).toBe(
			'I agree.'
		);
		expect( getRequestData() ).toEqual( { checkbox_checked: false } );
	} );

	it( 'sends the tick as it changes', () => {
		render( true );

		click();
		expect( getCheckbox().checked ).toBe( true );
		expect( getRequestData() ).toEqual( { checkbox_checked: true } );

		click();
		expect( getCheckbox().checked ).toBe( false );
		expect( getRequestData() ).toEqual( { checkbox_checked: false } );
	} );

	it( 'keeps the tick when the checkout renders again', () => {
		render( true );
		click();

		render( true );

		expect( getCheckbox().checked ).toBe( true );
		expect( getRequestData() ).toEqual( { checkbox_checked: true } );
	} );

	it( 'forgets the tick and its data when the block is hidden', () => {
		render( true );
		click();

		render( false );
		expect( getCheckbox() ).toBeNull();
		expect( getRequestData() ).toEqual( {} );

		render( true );
		expect( getCheckbox().checked ).toBe( false );
		expect( getRequestData() ).toEqual( { checkbox_checked: false } );
	} );

	it( 'sends nothing after the block goes away', () => {
		render( true );

		act( () => root.render( null ) );

		expect( getRequestData() ).toEqual( {} );
	} );

	it( 'says what to do, with the same function on every render', () => {
		render( true );
		click();

		const [ first, ...others ] = mockControl.mock.calls.map(
			( [ { customValidityMessage } ] ) => customValidityMessage
		);
		expect( first() ).toBe(
			'Please agree to the recurring charges to place your order.'
		);
		expect( others.length ).toBeGreaterThan( 0 );
		others.forEach( ( other ) => expect( other ).toBe( first ) );
	} );
} );
