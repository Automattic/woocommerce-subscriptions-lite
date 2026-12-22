/**
 * Settings page registration and warning tests.
 *
 * Asserts loading the script adds the entity PHP prints to core-data and hands the field parts to
 * the fields module, both at once because the screen and the module run right after it, and the warning shows only when the record carries one.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createReduxStore, register } from '@wordpress/data';
import { createRoot } from '@wordpress/element';
// Notice announces its message with it; @wordpress/components brings it.
// eslint-disable-next-line import/no-extraneous-dependencies
import { speak } from '@wordpress/a11y';
import { fieldParts } from '../field-parts';
import { PlanManager } from '../../plans/components/plan-manager';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;

// Stands in for core-data, which WordPress provides on the settings screen.
const addEntities = jest.fn( ( entities ) => ( {
	type: 'ADD_ENTITIES',
	entities,
} ) );
register(
	createReduxStore( 'core', {
		reducer: ( state = {} ) => state,
		actions: { addEntities },
	} )
);

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

jest.mock( '../../plans/components/plan-manager', () => ( {
	PlanManager: () => null,
} ) );

const entity = {
	kind: 'woo_settings_subscriptions',
	name: 'general',
	label: 'Subscriptions',
	baseURL: '/wc/v3/subscriptions-lite/settings',
	meta: { section: { label: 'Settings', url: 'admin.php?page=wc-settings' } },
};

describe( 'loading the admin script', () => {
	beforeAll( () => {
		window.wcSubscriptionsLiteSettings = { entity };
		require( '../..' );
	} );

	it( 'adds the entity PHP prints, titled with its label', () => {
		expect( addEntities ).toHaveBeenCalledTimes( 1 );
		const [ [ added ] ] = addEntities.mock.calls[ 0 ];
		expect( added ).toMatchObject( { ...entity, key: 'id' } );
		expect( added.getTitle() ).toBe( 'Subscriptions' );
	} );

	it( 'hands the field parts to the fields module', () => {
		expect( require( '../fields-module' ).default ).toBe( fieldParts );
	} );
} );

describe( 'fieldParts', () => {
	it( 'edits plans with the plans manager', () => {
		expect( fieldParts.plans.Edit ).toBe( PlanManager );
	} );

	it( 'shows the warning only when the record has one', () => {
		const { isVisible } = fieldParts.renewal_gateway_notice;

		expect( isVisible( { renewal_gateway_notice: '' } ) ).toBe( false );
		expect( isVisible( { renewal_gateway_notice: 'Warning' } ) ).toBe(
			true
		);
	} );

	it( 'shows and announces the warning, with its link and no dismiss button', () => {
		const Render = fieldParts.renewal_gateway_notice.render;
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () =>
			root.render(
				<Render
					item={ {
						renewal_gateway_notice:
							'<strong>Can&#039;t sell.</strong> See <a href="/payments">Payments settings</a>.',
					} }
				/>
			)
		);

		expect( container.querySelector( 'strong' ).textContent ).toBe(
			"Can't sell."
		);
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/payments'
		);
		expect( container.querySelector( 'button' ) ).toBeNull();
		expect( speak.mock.calls[ 0 ][ 0 ].replace( /<[^>]*>/g, '' ) ).toBe(
			"Can't sell. See Payments settings."
		);

		act( () => root.unmount() );
	} );
} );
