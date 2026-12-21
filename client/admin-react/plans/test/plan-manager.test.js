/**
 * PlanManager delete and duplicate-check tests.
 *
 * Renders the real manager, hooks and notices store against a mocked REST
 * client. Asserts a delete sends the forced DELETE, shows its notice and reloads
 * the list, that a refused delete rejects with the refusal's reasons and no
 * snackbar (the confirmation shows them inline), and
 * that a save matching any loaded plan is held back as a duplicate. The table
 * and modal are stubs exposing the row actions and a save button.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import { createRoot } from '@wordpress/element';
import { store as noticesStore } from '@wordpress/notices';
import { PlanManager } from '../components/plan-manager';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

let deleteResult;

jest.mock( '../components/plans-table', () => ( {
	PlansTable: ( { plans, onEdit, onDelete } ) =>
		plans.map( ( plan ) => (
			<div key={ plan.id }>
				<button
					type="button"
					data-plan-id={ plan.id }
					onClick={ () => onEdit( plan ) }
				>
					Edit
				</button>
				<button
					type="button"
					data-plan-id={ plan.id }
					onClick={ () => {
						deleteResult = onDelete( plan ).then(
							( isReloaded ) => ( { isReloaded } ),
							( error ) => ( { rejected: error.message } )
						);
					} }
				>
					Delete
				</button>
			</div>
		) ),
} ) );

jest.mock( '../components/plan-modal', () => ( {
	PlanModal: ( { plan, onSave, duplicateWarning } ) => (
		<>
			<button
				type="button"
				onClick={ () =>
					onSave( {
						name: 'Renamed',
						billing_policy: plan.billing_policy,
						pricing_policy: plan.pricing_policy,
					} )
				}
			>
				Save
			</button>
			{ duplicateWarning && <p>Duplicate warning</p> }
		</>
	),
} ) );

const POLICIES = {
	billing_policy: { period: 'month', interval: 1 },
	pricing_policy: { discount: null },
};

const PLAN = { id: 7, name: 'Monthly', ...POLICIES };

const TWIN = { id: 8, name: 'Monthly again', ...POLICIES };

let listedPlans = [ PLAN ];

let deleteResponse;

const REFUSAL = {
	code: 'rest_invalid_param',
	message: 'Invalid parameter(s): billing_policy',
	data: {
		status: 400,
		params: {
			billing_policy:
				'billing_policy.period: Must be one of day, week, month, and year. billing_policy.interval: Must be 1 or greater.',
		},
		errors: {
			'billing_policy.period': [
				{
					code: 'not_in_enum',
					message: 'Must be one of day, week, month, and year.',
					params: { allowed: [ 'day', 'week', 'month', 'year' ] },
				},
			],
			'billing_policy.interval': [
				{
					code: 'out_of_bounds',
					message: 'Must be 1 or greater.',
					params: { min: 1 },
				},
			],
		},
	},
};

/**
 * Answer the list request with the listed plans, reject every PATCH, and answer
 * every DELETE with `deleteResponse`.
 *
 * @param {Object} options apiFetch options.
 * @return {Promise} The mocked response.
 */
const respond = ( options ) => {
	if ( options.method === 'PATCH' ) {
		return Promise.reject( REFUSAL );
	}
	if ( options.method === 'DELETE' ) {
		return deleteResponse();
	}

	return Promise.resolve( {
		json: async () => listedPlans,
		headers: { get: () => '1' },
	} );
};

const getCalls = ( method ) =>
	apiFetch.mock.calls
		.map( ( [ options ] ) => options )
		.filter( ( options ) => options.method === method );

const getListCalls = () =>
	apiFetch.mock.calls.filter( ( [ options ] ) => ! options.method );

const getNotices = ( status ) =>
	select( noticesStore )
		.getNotices()
		.filter( ( notice ) => notice.status === status )
		.map( ( notice ) => notice.content );

describe( 'PlanManager', () => {
	let container;
	let root;

	const render = async ( plans ) => {
		listedPlans = plans;
		await act( async () => {
			root = createRoot( container );
			root.render( <PlanManager /> );
		} );
	};

	beforeEach( () => {
		jest.useFakeTimers();
		apiFetch.mockReset();
		apiFetch.mockImplementation( respond );
		deleteResponse = () =>
			Promise.resolve( { deleted: true, previous: PLAN } );
		deleteResult = undefined;
		container = document.createElement( 'div' );
		document.body.appendChild( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		select( noticesStore )
			.getNotices()
			.forEach( ( notice ) =>
				dispatch( noticesStore ).removeNotice( notice.id )
			);
		jest.useRealTimers();
	} );

	const click = async ( label, planId = null ) => {
		const button = [ ...container.querySelectorAll( 'button' ) ].find(
			( candidate ) =>
				candidate.textContent === label &&
				( planId === null ||
					candidate.dataset.planId === String( planId ) )
		);

		await act( async () => {
			button.click();
		} );
	};

	it( 'deletes a plan, shows the notice and reloads the list', async () => {
		await render( [ PLAN ] );
		const listsBefore = getListCalls().length;
		await click( 'Delete' );

		expect( getCalls( 'DELETE' ) ).toEqual( [
			{
				path: '/wc/v3/subscriptions-engine/plans/7?extension_slug=woocommerce-subscriptions-lite&force=true',
				method: 'DELETE',
			},
		] );
		await expect( deleteResult ).resolves.toEqual( { isReloaded: true } );
		expect( getNotices( 'success' ) ).toEqual( [ 'Plan deleted.' ] );
		expect( getListCalls().length ).toBe( listsBefore + 1 );
	} );

	it( 'rejects with every reason when a delete is refused, for the confirmation to show', async () => {
		deleteResponse = () => Promise.reject( REFUSAL );
		await render( [ PLAN ] );
		await click( 'Delete' );

		await expect( deleteResult ).resolves.toEqual( {
			rejected:
				'billing_policy.period: Must be one of day, week, month, and year. billing_policy.interval: Must be 1 or greater.',
		} );
		expect( getNotices( 'error' ) ).toEqual( [] );
	} );

	it( 'falls back to its own message when a delete fails without reasons', async () => {
		deleteResponse = () => Promise.reject( {} );
		await render( [ PLAN ] );
		await click( 'Delete' );

		await expect( deleteResult ).resolves.toEqual( {
			rejected: 'The plan could not be deleted.',
		} );
		expect( getNotices( 'error' ) ).toEqual( [] );
	} );

	it( 'does not save an edit that matches another loaded plan', async () => {
		await render( [ PLAN, TWIN ] );
		await click( 'Edit', PLAN.id );
		await click( 'Save' );

		expect( getCalls( 'PATCH' ) ).toEqual( [] );
		expect( document.body.textContent ).toContain( 'Duplicate warning' );
	} );

	it( 'saves an edit that matches no other plan', async () => {
		await render( [ PLAN ] );
		await click( 'Edit', PLAN.id );
		await click( 'Save' );

		expect( getCalls( 'PATCH' ) ).toEqual( [
			expect.objectContaining( {
				path: expect.stringMatching( /\/7$/ ),
				data: expect.objectContaining( { name: 'Renamed' } ),
			} ),
		] );
	} );
} );
