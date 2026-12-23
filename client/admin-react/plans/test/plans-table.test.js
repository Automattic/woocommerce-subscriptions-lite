/**
 * PlansTable delete tests: the real DataViews row action opens the delete
 * confirmation, the plan is deleted only once Delete is confirmed, and focus
 * moves to a sensible target once the row is gone.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRef, createRoot } from '@wordpress/element';
import { fetchOffSaleProducts } from '../api';
import { PlansTable } from '../components/plans-table';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( '../api', () => ( { fetchOffSaleProducts: jest.fn() } ) );

// The `wp` build is an ES module Jest does not transform; the package's
// CommonJS build is the same component.
jest.mock( '@wordpress/dataviews/wp', () =>
	jest.requireActual( '@wordpress/dataviews' )
);

const PLANS = [
	{ id: 7, name: 'Monthly' },
	{ id: 8, name: 'Yearly' },
];

const REGISTRY = [
	{
		listColumn: {
			id: 'name',
			label: 'Name',
			render: ( item ) => item.name,
		},
	},
];

const VIEW = {
	type: 'table',
	perPage: 100,
	page: 1,
	sort: { field: 'id', direction: 'asc' },
	layout: {},
};

describe( 'PlansTable delete action', () => {
	let container;
	let root;
	let onDelete;
	let fallbackFocusRef;

	const render = async ( plans ) => {
		await act( async () => {
			root.render(
				<PlansTable
					plans={ plans }
					registry={ REGISTRY }
					definitions={ {} }
					view={ VIEW }
					onChangeView={ () => {} }
					paginationInfo={ {
						totalItems: plans.length,
						totalPages: 1,
					} }
					isLoading={ false }
					onEdit={ () => {} }
					onDelete={ onDelete }
					onReorder={ () => {} }
					fallbackFocusRef={ fallbackFocusRef }
				/>
			);
		} );
	};

	const click = async ( element ) => {
		await act( async () => {
			element.click();
		} );
	};

	const actionsButtons = () =>
		document.querySelectorAll( '.dataviews-all-actions-button' );

	const modalButton = ( label ) =>
		[
			...document.querySelectorAll( '.components-modal__content button' ),
		].find( ( candidate ) => candidate.textContent === label );

	const openDelete = async ( rowIndex ) => {
		await click( actionsButtons()[ rowIndex ] );
		const item = [
			...document.querySelectorAll( '[role="menuitem"]' ),
		].find( ( candidate ) => candidate.textContent === 'Delete' );
		await click( item );
	};

	beforeEach( () => {
		fetchOffSaleProducts.mockReset();
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		onDelete = jest.fn( () => Promise.resolve( true ) );
		fallbackFocusRef = createRef();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'asks for confirmation and deletes only when Delete is confirmed', async () => {
		await render( PLANS );
		await openDelete( 0 );

		expect( document.body.textContent ).toContain( 'Delete plan?' );
		expect( onDelete ).not.toHaveBeenCalled();

		await click( modalButton( 'Delete' ) );

		expect( onDelete ).toHaveBeenCalledTimes( 1 );
		expect( onDelete.mock.calls[ 0 ][ 0 ] ).toEqual( PLANS[ 0 ] );
		expect( document.body.textContent ).not.toContain( 'Delete plan?' );
	} );

	it( 'closes without deleting on Cancel and returns focus to the row actions', async () => {
		await render( PLANS );
		await openDelete( 1 );
		await click( modalButton( 'Cancel' ) );

		expect( onDelete ).not.toHaveBeenCalled();
		expect( document.body.textContent ).not.toContain( 'Delete plan?' );
		expect( document.activeElement ).toBe( actionsButtons()[ 1 ] );
	} );

	it( 'returns focus to the row actions when closed with Escape', async () => {
		await render( PLANS );
		await openDelete( 1 );
		await act( async () => {
			document.querySelector( '.components-modal__frame' ).dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'Escape',
					bubbles: true,
				} )
			);
			// Escape closes after the modal's exit animation, or its timeout.
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
		} );

		expect( document.body.textContent ).not.toContain( 'Delete plan?' );
		expect( document.activeElement ).toBe( actionsButtons()[ 1 ] );
	} );

	it( 'focuses the next row actions after a delete removes the row', async () => {
		await render( PLANS );
		await openDelete( 0 );
		await click( modalButton( 'Delete' ) );
		await render( [ PLANS[ 1 ] ] );

		expect( document.activeElement ).toBe( actionsButtons()[ 0 ] );
	} );

	it( 'returns focus to the row and moves it no later when the list could not be reloaded', async () => {
		onDelete = jest.fn( () => Promise.resolve( false ) );
		await render( PLANS );
		await openDelete( 1 );
		await click( modalButton( 'Delete' ) );

		expect( document.activeElement ).toBe( actionsButtons()[ 1 ] );

		const elsewhere = document.createElement( 'button' );
		document.body.appendChild( elsewhere );
		await act( async () => elsewhere.focus() );
		await render( [ PLANS[ 0 ] ] );

		expect( document.activeElement ).toBe( elsewhere );
		elsewhere.remove();
	} );

	it( 'focuses the fallback target after deleting the last plan', async () => {
		const fallback = document.createElement( 'button' );
		document.body.appendChild( fallback );
		fallbackFocusRef.current = fallback;

		await render( [ PLANS[ 0 ] ] );
		await openDelete( 0 );
		await click( modalButton( 'Delete' ) );
		await render( [] );

		expect( document.activeElement ).toBe( fallback );
		fallback.remove();
	} );
} );
