/**
 * Number inputs and the mouse wheel.
 *
 * Browsers step a focused number input when the wheel turns over it, so a
 * merchant scrolling the page would change the value without noticing. The
 * plan editor's number inputs drop focus on wheel instead.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;
import { DiscountEdit } from '../components/fields/discount-field';
import { NumberControl } from '../components/controls/number-control';
import { normalizeDefinitions } from '../definitions';

jest.mock( '../config', () => ( {
	config: {
		currency: {
			code: 'USD',
			symbol: '$',
			position: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			decimals: 2,
		},
	},
} ) );

describe( 'number inputs on wheel', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	const render = ( element ) => {
		act( () => {
			root = createRoot( container );
			root.render( element );
		} );
		return container.querySelector( 'input[type="number"]' );
	};

	const wheel = ( input ) => {
		act( () => {
			input.dispatchEvent(
				new window.WheelEvent( 'wheel', { bubbles: true, deltaY: 100 } )
			);
		} );
	};

	it( 'drops focus from the focused discount value', () => {
		const onChange = jest.fn();
		const input = render(
			<DiscountEdit
				data={ { pricingType: 'percentage', pricingValue: '10' } }
				onChange={ onChange }
				onBlur={ () => {} }
				errors={ {} }
				definitions={ normalizeDefinitions( {} ) }
			/>
		);
		act( () => input.focus() );
		expect( document.activeElement ).toBe( input );

		wheel( input );

		expect( document.activeElement ).not.toBe( input );
		expect( input.value ).toBe( '10' );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'drops focus from a focused number control', () => {
		const input = render(
			<NumberControl label="Frequency" value="2" onChange={ () => {} } />
		);
		act( () => input.focus() );

		wheel( input );

		expect( document.activeElement ).not.toBe( input );
		expect( input.value ).toBe( '2' );
	} );

	it( 'leaves focus elsewhere untouched', () => {
		const input = render(
			<NumberControl label="Frequency" value="2" onChange={ () => {} } />
		);
		const other = document.createElement( 'button' );
		document.body.appendChild( other );
		other.focus();

		wheel( input );

		expect( document.activeElement ).toBe( other );
		other.remove();
	} );
} );
