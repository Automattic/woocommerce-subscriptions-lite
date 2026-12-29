/**
 * Display tests: an element is displayed while the browser reports a width for it.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { useIsDisplayed } from '../use-is-displayed';

global.IS_REACT_ACT_ENVIRONMENT = true;

describe( 'useIsDisplayed', () => {
	const { ResizeObserver } = window;
	let observer;
	let root;
	let isDisplayed;
	let setElement;

	function Probe() {
		[ setElement, isDisplayed ] = useIsDisplayed();
		return <div ref={ setElement } id="measured" />;
	}

	const report = ( ...sizes ) =>
		act( () =>
			observer.callback(
				sizes.map( ( [ width, height ] ) => ( {
					contentRect: { width, height },
				} ) )
			)
		);

	beforeEach( () => {
		window.ResizeObserver = class {
			constructor( callback ) {
				this.callback = callback;
				this.observe = jest.fn();
				this.unobserve = jest.fn();
				this.disconnect = jest.fn();
				observer = this;
			}
		};
		root = createRoot( document.createElement( 'div' ) );
		act( () => root.render( <Probe /> ) );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		window.ResizeObserver = ResizeObserver;
	} );

	it( 'measures the element, which is not displayed before the first report', () => {
		expect( observer.observe.mock.calls[ 0 ][ 0 ].id ).toBe( 'measured' );
		expect( isDisplayed ).toBe( false );
	} );

	it( 'follows the width in both directions', () => {
		report( [ 300, 20 ] );
		expect( isDisplayed ).toBe( true );

		report( [ 0, 0 ] );
		expect( isDisplayed ).toBe( false );

		report( [ 300, 20 ] );
		expect( isDisplayed ).toBe( true );
	} );

	it( 'counts an element without content as displayed', () => {
		report( [ 300, 0 ] );

		expect( isDisplayed ).toBe( true );
	} );

	it( 'takes the last report', () => {
		report( [ 300, 20 ], [ 0, 0 ] );

		expect( isDisplayed ).toBe( false );
	} );
} );
