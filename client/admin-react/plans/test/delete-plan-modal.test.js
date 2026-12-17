/**
 * DeletePlanModal tests: the confirmation sentences for the off-sale read, and
 * the Cancel and Delete buttons.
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
	let closeModal;
	let onDelete;

	const render = async () => {
		await act( async () => {
			root = createRoot( container );
			root.render(
				<DeletePlanModal
					items={ [ PLAN ] }
					closeModal={ closeModal }
					onDelete={ onDelete }
				/>
			);
		} );
	};

	const button = ( label ) =>
		[ ...container.querySelectorAll( 'button' ) ].find(
			( candidate ) => candidate.textContent === label
		);

	const click = async ( label ) => {
		await act( async () => {
			button( label ).click();
		} );
	};

	const links = () =>
		[ ...container.querySelectorAll( 'a' ) ].map( ( link ) => [
			link.textContent,
			link.getAttribute( 'href' ),
		] );

	beforeEach( () => {
		fetchOffSaleProducts.mockReset();
		closeModal = jest.fn();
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
		expect( container.textContent ).toContain( KEEP_TERMS );
		expect( container.textContent ).not.toContain( 'for sale' );
		expect( button( 'Delete' ).disabled ).toBe( false );
	} );

	it( 'uses the singular sentence for one product', async () => {
		fetchOffSaleProducts.mockResolvedValue( {
			products: products( 1 ),
			total: 1,
		} );
		await render();

		expect( container.textContent ).toContain(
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

		expect( container.textContent ).toContain(
			'These products are sold only on subscription and will no longer be for sale: Product 1, Product 2, Product 3.'
		);
		expect( links().map( ( [ , href ] ) => href ) ).toEqual( [
			'/wp-admin/post.php?post=1&action=edit',
			'/wp-admin/post.php?post=2&action=edit',
			'/wp-admin/post.php?post=3&action=edit',
		] );
		expect( container.textContent ).not.toContain( 'more' );
	} );

	it( 'links five products and counts the rest', async () => {
		fetchOffSaleProducts.mockResolvedValue( {
			products: products( 5 ),
			total: 7,
		} );
		await render();

		expect( links() ).toHaveLength( 5 );
		expect( container.textContent ).toContain(
			'for sale: Product 1, Product 2, Product 3, Product 4, Product 5 and 2 more.'
		);
	} );

	it( 'still lets the merchant delete when the products cannot be checked', async () => {
		fetchOffSaleProducts.mockRejectedValue( new Error( 'Nope' ) );
		await render();

		expect( container.textContent ).toContain( KEEP_TERMS );
		expect( container.textContent ).toContain(
			'The products this plan is sold on could not be checked.'
		);
		expect( button( 'Delete' ).disabled ).toBe( false );
	} );

	it( 'disables Delete while the products are read', async () => {
		fetchOffSaleProducts.mockReturnValue( new Promise( () => {} ) );
		await render();

		expect( button( 'Delete' ).disabled ).toBe( true );
	} );

	it( 'deletes the plan and closes on confirm', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		await render();
		await click( 'Delete' );

		expect( onDelete ).toHaveBeenCalledWith( PLAN );
		expect( closeModal ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'stays open with Delete enabled when the delete fails', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		onDelete = jest.fn( () => Promise.reject( new Error( 'Refused' ) ) );
		await render();
		await click( 'Delete' );

		expect( onDelete ).toHaveBeenCalledTimes( 1 );
		expect( closeModal ).not.toHaveBeenCalled();
		expect( button( 'Delete' ).disabled ).toBe( false );
	} );

	it( 'closes without deleting on Cancel', async () => {
		fetchOffSaleProducts.mockResolvedValue( { products: [], total: 0 } );
		await render();
		await click( 'Cancel' );

		expect( closeModal ).toHaveBeenCalledTimes( 1 );
		expect( onDelete ).not.toHaveBeenCalled();
	} );
} );
