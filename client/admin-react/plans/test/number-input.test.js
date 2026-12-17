/**
 * Number inputs and the mouse wheel.
 *
 * Browsers step a focused number input when the wheel turns over it, so a
 * merchant scrolling the page would change the value without noticing. The
 * plan editor's number inputs cancel the wheel while focused, and keep focus.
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

	// Returns whether the wheel was cancelled.
	const wheel = ( input ) => {
		const event = new window.WheelEvent( 'wheel', {
			bubbles: true,
			cancelable: true,
			deltaY: 100,
		} );
		act( () => {
			input.dispatchEvent( event );
		} );
		return event.defaultPrevented;
	};

	it( 'cancels the wheel on the focused discount value', () => {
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

		expect( wheel( input ) ).toBe( true );
		expect( document.activeElement ).toBe( input );
		expect( input.value ).toBe( '10' );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'cancels the wheel on a focused number control', () => {
		const input = render(
			<NumberControl label="Frequency" value="2" onChange={ () => {} } />
		);
		act( () => input.focus() );

		expect( wheel( input ) ).toBe( true );
		expect( document.activeElement ).toBe( input );
		expect( input.value ).toBe( '2' );
	} );

	it( 'lets the wheel scroll when the input is not focused', () => {
		const input = render(
			<NumberControl label="Frequency" value="2" onChange={ () => {} } />
		);
		const other = document.createElement( 'button' );
		document.body.appendChild( other );
		other.focus();

		expect( wheel( input ) ).toBe( false );
		expect( document.activeElement ).toBe( other );
		other.remove();
	} );
} );
