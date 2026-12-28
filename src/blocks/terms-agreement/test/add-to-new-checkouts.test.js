/**
 * Editor insertion tests: which Checkout blocks get the block, driven through a stubbed editor.
 */

import { addToNewCheckouts } from '../add-to-new-checkouts';

const mockEditor = {
	blocks: [],
	listeners: [],
	inserted: [],
	isReady: true,
};

jest.mock( '@wordpress/block-editor', () => ( { store: 'editor' } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/blocks',
	() => ( { createBlock: ( name, attributes ) => ( { name, attributes } ) } ),
	{ virtual: true }
);
// As the real store: a checkout's blocks are found only under its main column.
jest.mock( '@wordpress/data', () => ( {
	subscribe: ( listener ) => mockEditor.listeners.push( listener ),
	select: () => ( {
		canInsertBlockType: ( name, parentClientId ) =>
			parentClientId === 'fields' && mockEditor.isReady,
		getBlocksByName: ( name ) =>
			mockEditor.blocks
				.filter( ( b ) => b.name === name )
				.map( ( b ) => b.clientId ),
		getBlocks: ( parentClientId ) =>
			parentClientId === 'fields' ? mockEditor.blocks : [],
		getBlockAttributes: ( clientId ) =>
			mockEditor.blocks.find( ( b ) => b.clientId === clientId )
				.attributes,
		getBlockIndex: ( clientId ) =>
			mockEditor.blocks.findIndex( ( b ) => b.clientId === clientId ),
		getBlockRootClientId: ( clientId ) =>
			mockEditor.blocks.some( ( b ) => b.clientId === clientId )
				? 'fields'
				: null,
	} ),
	dispatch: () => ( {
		__unstableMarkNextChangeAsNotPersistent: () => {
			mockEditor.hasOwnUndoStep = false;
		},
		// As the real store: a block that cannot be inserted is dropped silently.
		insertBlock: ( block, index, parentClientId, updateSelection ) => {
			if ( parentClientId !== 'fields' || ! mockEditor.isReady ) {
				return;
			}
			mockEditor.inserted.push( {
				block,
				index,
				updateSelection,
				hasOwnUndoStep: mockEditor.hasOwnUndoStep,
			} );
			mockEditor.blocks.splice( index, 0, {
				clientId: 'terms',
				...block,
			} );
			mockEditor.notify();
		},
	} ),
} ) );

const TERMS = 'woocommerce-subscriptions-lite/terms-agreement';
const payment = {
	clientId: 'payment',
	name: 'woocommerce/checkout-payment-block',
	attributes: {},
};
const actions = {
	clientId: 'actions',
	name: 'woocommerce/checkout-actions-block',
	attributes: {},
};

mockEditor.notify = () =>
	mockEditor.listeners.forEach( ( listener ) => listener() );

/**
 * Change the blocks in the editor.
 *
 * @param {Object[]} blocks Blocks of the main column.
 */
function setBlocks( blocks ) {
	mockEditor.blocks = [ ...blocks ];
	mockEditor.notify();
}

describe( 'addToNewCheckouts', () => {
	beforeEach( () => {
		mockEditor.blocks = [];
		mockEditor.listeners = [];
		mockEditor.inserted = [];
		mockEditor.isReady = true;
		mockEditor.hasOwnUndoStep = true;
		addToNewCheckouts();
	} );

	it( 'adds the locked block just before "Actions" of a new checkout', () => {
		setBlocks( [ payment, actions ] );

		expect( mockEditor.inserted ).toEqual( [
			{
				block: {
					name: TERMS,
					attributes: { lock: { remove: true, move: false } },
				},
				index: 1,
				// The merchant's selection stays where it is.
				updateSelection: false,
				// One undo removes the checkout with the block.
				hasOwnUndoStep: false,
			},
		] );
	} );

	it( 'adds the block to a pasted checkout once it takes new blocks', () => {
		mockEditor.isReady = false;
		setBlocks( [ payment, actions ] );
		expect( mockEditor.inserted ).toEqual( [] );
		expect( mockEditor.hasOwnUndoStep ).toBe( true );

		mockEditor.isReady = true;
		mockEditor.notify();
		mockEditor.notify();

		expect( mockEditor.inserted ).toHaveLength( 1 );
	} );

	it( 'checks each checkout once', () => {
		setBlocks( [ payment, actions ] );
		setBlocks( [ payment, actions ] );

		expect( mockEditor.inserted ).toHaveLength( 1 );
	} );

	it( 'leaves an existing page that has the block alone, wherever the block is', () => {
		setBlocks( [ { clientId: 'terms', name: TERMS }, payment, actions ] );
		setBlocks( [ payment, actions ] );

		expect( mockEditor.inserted ).toEqual( [] );
		// The merchant's next edit keeps its own undo step.
		expect( mockEditor.hasOwnUndoStep ).toBe( true );
	} );

	it( 'leaves a page alone when WordPress recorded that the block was deleted', () => {
		setBlocks( [
			payment,
			{
				...actions,
				attributes: { metadata: { ignoredHookedBlocks: [ TERMS ] } },
			},
		] );

		expect( mockEditor.inserted ).toEqual( [] );
		// The merchant's next edit keeps its own undo step.
		expect( mockEditor.hasOwnUndoStep ).toBe( true );
	} );

	it( 'adds the block when WordPress recorded only other blocks', () => {
		setBlocks( [
			{
				...actions,
				attributes: {
					metadata: { ignoredHookedBlocks: [ 'other/block' ] },
				},
			},
		] );

		expect( mockEditor.inserted ).toHaveLength( 1 );
	} );

	it( 'waits for a checkout', () => {
		setBlocks( [ payment ] );

		expect( mockEditor.inserted ).toEqual( [] );
	} );
} );
