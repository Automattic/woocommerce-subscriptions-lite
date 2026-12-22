/**
 * Settings page registration and warning tests.
 *
 * Asserts the entity PHP prints is added to core-data before the screen looks it up, the field
 * parts reach the fields module, and the warning shows only when the record carries one.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createReduxStore, register } from '@wordpress/data';
import { createRoot } from '@wordpress/element';
import { registerSettingsPage } from '..';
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

describe( 'registerSettingsPage', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		jest.resetModules();
	} );

	afterEach( () => {
		delete window.wcSubscriptionsLiteSettings;
	} );

	it( 'adds the entity PHP prints, titled with its label', () => {
		window.wcSubscriptionsLiteSettings = { entity };

		registerSettingsPage();

		const [ [ added ] ] = addEntities.mock.calls[ 0 ];
		expect( added ).toMatchObject( { ...entity, key: 'id' } );
		expect( added.getTitle() ).toBe( 'Subscriptions' );
	} );

	it( 'hands the field parts to the fields module', () => {
		window.wcSubscriptionsLiteSettings = { entity };

		registerSettingsPage();

		expect( require( '../fields-module' ).default ).toBe( fieldParts );
	} );

	it( 'does nothing on a screen without the settings config', () => {
		registerSettingsPage();

		expect( addEntities ).not.toHaveBeenCalled();
		expect( require( '../fields-module' ).default ).toEqual( {} );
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

	it( 'renders the warning with its link and no dismiss button', () => {
		const Render = fieldParts.renewal_gateway_notice.render;
		const container = document.createElement( 'div' );
		const root = createRoot( container );

		act( () =>
			root.render(
				<Render
					item={ {
						renewal_gateway_notice:
							'<strong>No sales.</strong> See <a href="/payments">Payments settings</a>.',
					} }
				/>
			)
		);

		expect( container.querySelector( 'strong' ).textContent ).toBe(
			'No sales.'
		);
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/payments'
		);
		expect( container.querySelector( 'button' ) ).toBeNull();

		act( () => root.unmount() );
	} );
} );
