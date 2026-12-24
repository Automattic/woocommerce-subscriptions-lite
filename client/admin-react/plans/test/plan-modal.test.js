/**
 * PlanModal tests: the intro text for adding and editing a plan, and the Save
 * button while a plan saves and after a duplicate warning.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { PlanModal } from '../components/plan-modal';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;

const EXISTING_KEEP_TERMS =
	'Changes apply only to new subscriptions. Existing subscriptions keep their current terms.';

describe( 'PlanModal', () => {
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

	const render = ( props ) =>
		act( () => {
			root.render(
				<PlanModal
					registry={ [] }
					definitions={ {} }
					plan={ null }
					onClose={ () => {} }
					onSave={ () => {} }
					{ ...props }
				/>
			);
		} );

	// The modal renders into a portal on document.body, outside `container`.
	const intro = () =>
		document.body.querySelector(
			'.wc-subscriptions-lite-plans__modal-intro'
		).textContent;

	const saveButton = () =>
		document.body.querySelector( 'button[type="submit"]' );

	it( 'says that existing subscriptions keep their terms when editing a plan', () => {
		render( { plan: { id: 7, name: 'Monthly' } } );

		expect( intro() ).toBe( EXISTING_KEEP_TERMS );
	} );

	it( 'explains where the plan can be used when adding one', () => {
		render();

		expect( intro() ).toContain( 'After adding a plan' );
	} );

	it( 'shows Save as busy while the plan saves', () => {
		render( { isSaving: true } );

		expect( saveButton().disabled ).toBe( true );
		expect( saveButton().classList ).toContain( 'is-busy' );
	} );

	it( 'disables Save after a duplicate warning without showing it as busy', () => {
		render( { duplicateWarning: true } );

		expect( saveButton().disabled ).toBe( true );
		expect( saveButton().classList ).not.toContain( 'is-busy' );
	} );
} );
