/**
 * The checkout script sends back the hash of the terms each line shows.
 */

const mockSetExtensionData = jest.fn();
let mockItems = [];
let onCartChange;

jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( {
		registerCheckoutBlock: jest.fn(),
		registerCheckoutFilters: jest.fn(),
	} ),
	{ virtual: true }
);
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );
jest.mock( '../account-reason', () => ( {} ) );
jest.mock( '../recurring-totals', () => ( {} ) );
jest.mock( '@wordpress/data', () => ( {
	select: () => ( { getCartData: () => ( { items: mockItems } ) } ),
	dispatch: () => ( { setExtensionData: mockSetExtensionData } ),
	subscribe: ( listener ) => {
		onCartChange = listener;
	},
} ) );

const NAMESPACE = 'woocommerce-subscriptions-lite';
const line = ( key, hash ) => ( {
	key,
	extensions: { [ NAMESPACE ]: hash ? { terms_hash: hash } : [] },
} );

describe( 'plan terms hashes', () => {
	it( 'follow the lines the page shows, and are set only when they change', () => {
		mockItems = [ line( 'plan', 'month' ), line( 'one-time' ) ];
		require( '../index' );

		expect( mockSetExtensionData ).toHaveBeenLastCalledWith( NAMESPACE, {
			plan_terms_hashes: { plan: 'month' },
		} );

		onCartChange();
		expect( mockSetExtensionData ).toHaveBeenCalledTimes( 1 );

		mockItems = [ line( 'plan', 'year' ), line( 'one-time' ) ];
		onCartChange();
		expect( mockSetExtensionData ).toHaveBeenLastCalledWith( NAMESPACE, {
			plan_terms_hashes: { plan: 'year' },
		} );
	} );
} );
