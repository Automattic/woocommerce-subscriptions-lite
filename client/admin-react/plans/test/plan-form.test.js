/**
 * PlanForm tests.
 *
 * Renders the real registry-driven form in jsdom and checks the merchant is
 * not asked for a name and the saved plan is named after its settings.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;
import { PlanForm } from '../components/plan-form';
import { buildFieldRegistry } from '../fields';
import { normalizeDefinitions } from '../definitions';

describe( 'PlanForm', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'has no name field and saves an edited plan under its new settings', () => {
		const onSave = jest.fn();
		act( () =>
			root.render(
				<PlanForm
					registry={ buildFieldRegistry() }
					definitions={ normalizeDefinitions( {} ) }
					plan={ {
						id: 9,
						name: 'Coffee club',
						billing_policy: { period: 'month', interval: 1 },
						pricing_policy: {
							discount: { type: 'percentage', value: 10 },
						},
					} }
					onCancel={ () => {} }
					onSave={ onSave }
				/>
			)
		);

		const labels = [ ...container.querySelectorAll( 'label' ) ].map(
			( label ) => label.textContent
		);
		expect( labels ).toContain( 'Frequency' );
		expect( labels ).not.toContain( 'Name' );

		const frequencyLabel = [
			...container.querySelectorAll( 'label' ),
		].find( ( label ) => label.textContent === 'Frequency' );
		const frequency = document.getElementById( frequencyLabel.htmlFor );

		// React tracks the value property, so set it the way a browser does.
		const setValue = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		act( () => {
			setValue.call( frequency, '3' );
			frequency.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		act( () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
		} );
		const payload = onSave.mock.calls[ 0 ][ 0 ];
		expect( payload.billing_policy.interval ).toBe( 3 );
		expect( payload.name ).toBe( 'Every 3 months, 10% off' );
	} );
} );
