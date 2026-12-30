/**
 * Settings page registration and warning tests.
 *
 * Asserts loading the script adds the entity PHP prints to core-data and hands the field parts to
 * the fields module, and that the warning shows only when the record has one.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createReduxStore, register } from '@wordpress/data';
import { createRoot } from '@wordpress/element';
import { fieldParts } from '../field-parts';
import { PlanManager } from '../../plans/components/plan-manager';
import { TextWithReset } from '../text-with-reset';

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

	it( 'edits every text in a box with a reset action', () => {
		[
			'cancellation_instructions',
			'disclosure',
			'agreement_sentence',
			'agreement_checkbox_label',
			'renewal_line',
		].forEach( ( id ) =>
			expect( fieldParts[ id ].Edit ).toBe( TextWithReset )
		);
	} );

	it( 'shows the text in use for the toggle, as edited', () => {
		const getVisible = ( settings ) =>
			[ 'agreement_sentence', 'agreement_checkbox_label' ].filter(
				( id ) => fieldParts[ id ].isVisible( settings )
			);

		expect( getVisible( { agreement_checkbox: false } ) ).toEqual( [
			'agreement_sentence',
		] );
		expect( getVisible( { agreement_checkbox: true } ) ).toEqual( [
			'agreement_checkbox_label',
		] );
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
		expect(
			document.getElementById( 'a11y-speak-polite' ).textContent
		).toContain( "Can't sell." );

		act( () => root.unmount() );
	} );
} );
