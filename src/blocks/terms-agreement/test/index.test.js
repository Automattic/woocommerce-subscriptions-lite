/**
 * Editor preview tests: the block shows what the shopper sees, and nothing in it can be used.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { registerBlockType } from '@wordpress/blocks';
import { createRoot } from '@wordpress/element';

global.IS_REACT_ACT_ENVIRONMENT = true;

let mockCheckboxLabel;

jest.mock( '../add-to-new-checkouts', () => ( {
	addToNewCheckouts: () => {},
} ) );
jest.mock(
	'@wordpress/block-editor',
	() => ( { store: 'editor', useBlockProps: () => ( {} ) } ),
	{ virtual: true }
);
jest.mock( '@wordpress/blocks', () => ( { registerBlockType: jest.fn() } ), {
	virtual: true,
} );
jest.mock( '@wordpress/components', () => ( {
	Disabled: ( { children } ) => <div className="disabled">{ children }</div>,
} ) );
jest.mock( '@wordpress/data', () => ( {
	useSelect: ( mapSelect ) =>
		mapSelect( () => ( {
			getBlocksByName: () => [ 'actions' ],
			getBlockAttributes: () => ( { placeOrderButtonLabel: 'Join' } ),
		} ) ),
} ) );
jest.mock(
	'@woocommerce/blocks-components',
	() => ( {
		CheckboxControl: ( { label } ) => (
			<div className="checkbox">{ label }</div>
		),
	} ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/settings',
	() => ( {
		getSetting: () => ( {
			disclosure: 'It renews.',
			agreement_sentence: 'By selecting [order_button], you agree.',
			agreement_checkbox_label: mockCheckboxLabel,
		} ),
	} ),
	{ virtual: true }
);

require( '../index' );

const { edit: Edit } = registerBlockType.mock.calls[ 0 ][ 1 ];

describe( 'terms agreement block in the editor', () => {
	let container;
	let root;

	const render = () => act( () => root.render( <Edit /> ) );

	beforeEach( () => {
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	it( 'shows the checkbox in place of the sentence when it has a label', () => {
		mockCheckboxLabel = 'I agree: [order_button].';

		render();

		expect(
			container.querySelector( '.disabled .checkbox' ).textContent
		).toBe( 'I agree: Join.' );
		expect( container.querySelectorAll( '.disabled p' ) ).toHaveLength( 1 );
	} );

	it( 'shows the sentence without a label', () => {
		mockCheckboxLabel = '';

		render();

		expect( container.querySelector( '.checkbox' ) ).toBeNull();
		expect(
			container.querySelector( '.disabled p:last-child' ).textContent
		).toBe( 'By selecting Join, you agree.' );
	} );
} );
