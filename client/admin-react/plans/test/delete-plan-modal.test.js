/**
 * DeletePlanModal tests: the confirmation sentences for the off-sale read, the
 * live region they are announced in, and the Cancel and Delete buttons.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { fetchOffSaleProducts } from '../api';
import { DeletePlanModal } from '../components/delete-plan-modal';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( '../api', () => ( { fetchOffSaleProducts: jest.fn() } ) );

const PLAN = { id: 7, name: 'Monthly' };

const KEEP_TERMS = 'Existing subscriptions keep their terms.';

/**
 * Off-sale products named Product 1 to Product `count`.
 *
 * @param {number} count Number of products.
 * @return {Array<Object>} Products.
 */
const products = ( count ) =>
	Array.from( { length: count }, ( _, index ) => ( {
		id: index + 1,
		name: `Product ${ index + 1 }`,
		edit_link: `/wp-admin/post.php?post=${ index + 1 }&action=edit`,
	} ) );

describe( 'DeletePlanModal', () => {
	let container;
	let root;
	let onClose;
	let onDelete;

	const render = async () => {
		await act( async () => {
			root = createRoot( container );
			root.render(
				<DeletePlanModal
					plan={ PLAN }
					onClose={ onClose }
					onDelete={ onDelete }
				/>
			);
		} );
	};

	// The modal renders into a portal on document.body, outside `container`.
	const page = () => document.body;

	const button = ( label ) =>
		[ ...page().querySelectorAll( 'button' ) ].find(
			( candidate ) => candidate.textContent === label
		);

	const isDisabled = ( label ) =>
		button( label ).getAttribute( 'aria-disabled' ) === 'true';

	const click = async ( label ) => {
		await act( async () => {
			button( label ).click();
		} );
	};

	const links = () =>
		[ ...page().querySelectorAll( '.components-modal__content a' ) ].map(
			( link ) => [ link.textContent, link.getAttribute( 'href' ) ]
		);

	const liveRegion = () =>
		page().querySelector(
			'.components-modal__content [aria-live="polite"]'
		);

	const text = () => page().textContent;

	beforeEach( () => {
		fetchOffSaleProducts.mockReset();
		onClose = jest.fn();
		onDelete = jest.fn( () => Promise.resolve() );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'says subscriptions keep their terms and warns of nothing when no product goes off sale', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		await render();

		expect( fetchOffSaleProducts ).toHaveBeenCalledWith( 7 );
		expect( text() ).toContain( 'Delete plan?' );
		expect( text() ).toContain( KEEP_TERMS );
		expect( text() ).not.toContain( 'for sale' );
		expect( isDisabled( 'Delete' ) ).toBe( false );
	} );

	it( 'uses the singular sentence for one product, in the live region', async () => {
		fetchOffSaleProducts.mockResolvedValue( {
			products: products( 1 ),
			total: 1,
		} );
		await render();

		expect( liveRegion().textContent ).toBe(
			'This product is sold only on subscription and will no longer be for sale: Product 1.'
		);
		expect( links() ).toEqual( [
			[ 'Product 1', '/wp-admin/post.php?post=1&action=edit' ],
		] );
	} );

	it( 'links every product when there are five or fewer', async () => {
		fetchOffSaleProducts.mockResolvedValue( {
			products: products( 3 ),
			total: 3,
		} );
		await render();

		expect( text() ).toContain(
			'These products are sold only on subscription and will no longer be for sale: Product 1, Product 2, Product 3.'
		);
		expect( links().map( ( [ , href ] ) => href ) ).toEqual( [
			'/wp-admin/post.php?post=1&action=edit',
			'/wp-admin/post.php?post=2&action=edit',
			'/wp-admin/post.php?post=3&action=edit',
		] );
		expect( text() ).not.toContain( 'more' );
	} );

	it( 'links five products and counts the rest', async () => {
		fetchOffSaleProducts.mockResolvedValue( {
			products: products( 5 ),
			total: 7,
		} );
		await render();

		expect( links() ).toHaveLength( 5 );
		expect( text() ).toContain(
			'for sale: Product 1, Product 2, Product 3, Product 4, Product 5 and 2 more.'
		);
	} );

	it( 'decodes product names and does not link a product without an edit link', async () => {
		fetchOffSaleProducts.mockResolvedValue( {
			products: [
				{ id: 1, name: 'Tea &amp; Biscuits', edit_link: '' },
				{
					id: 2,
					name: 'Coffee',
					edit_link: '/wp-admin/post.php?post=2&action=edit',
				},
			],
			total: 2,
		} );
		await render();

		expect( text() ).toContain( 'for sale: Tea & Biscuits, Coffee.' );
		expect( links() ).toEqual( [
			[ 'Coffee', '/wp-admin/post.php?post=2&action=edit' ],
		] );
	} );

	it( 'still lets the merchant delete when the products cannot be checked', async () => {
		fetchOffSaleProducts.mockRejectedValue( new Error( 'Nope' ) );
		await render();

		expect( text() ).toContain( KEEP_TERMS );
		expect( liveRegion().textContent ).toBe(
			'The products this delete would take off sale could not be checked.'
		);
		expect( isDisabled( 'Delete' ) ).toBe( false );
	} );

	it( 'disables Delete and says it is checking while the products are read', async () => {
		fetchOffSaleProducts.mockReturnValue( new Promise( () => {} ) );
		await render();

		expect( isDisabled( 'Delete' ) ).toBe( true );
		expect( liveRegion().textContent ).toBe(
			'Checking the products this delete would take off sale.'
		);
	} );

	it( 'deletes the plan and closes on confirm', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		await render();
		await click( 'Delete' );

		expect( onDelete ).toHaveBeenCalledWith( PLAN );
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps Delete and Cancel focusable and the modal open while deleting', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		onDelete = jest.fn( () => new Promise( () => {} ) );
		await render();
		await click( 'Delete' );

		expect( isDisabled( 'Delete' ) ).toBe( true );
		expect( isDisabled( 'Cancel' ) ).toBe( true );
		expect( button( 'Delete' ).disabled ).toBe( false );
		expect( button( 'Cancel' ).disabled ).toBe( false );
		expect(
			page().querySelector( '.components-modal__header button' )
		).toBeNull();

		await click( 'Cancel' );
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'stays open with the reason and Delete enabled when the delete fails', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		onDelete = jest.fn( () => Promise.reject( new Error( 'Refused.' ) ) );
		await render();
		await click( 'Delete' );

		expect( onDelete ).toHaveBeenCalledTimes( 1 );
		expect( onClose ).not.toHaveBeenCalled();
		expect(
			page().querySelector( '.components-notice' ).textContent
		).toContain( 'Refused.' );
		expect( isDisabled( 'Delete' ) ).toBe( false );
	} );

	it( 'closes without deleting on Cancel', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		await render();
		await click( 'Cancel' );

		expect( onClose ).toHaveBeenCalledTimes( 1 );
		expect( onDelete ).not.toHaveBeenCalled();
	} );
} );
