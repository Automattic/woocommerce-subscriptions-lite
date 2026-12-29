/**
 * The checkout script sends back the hash of the terms each line shows, and puts the merchant's
 * text on the order button.
 */

const mockSetExtensionData = jest.fn();
let mockItems = [];
let mockSettings = {};
let onCartChange;

jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( { registerCheckoutFilters: jest.fn() } ),
	{ virtual: true }
);
jest.mock(
	'@woocommerce/settings',
	() => ( { getSetting: ( name ) => mockSettings[ name ] } ),
	{ virtual: true }
);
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

describe( 'order button label', () => {
	it( "is the merchant's text, or stays as it is without one", () => {
		require( '../index' );
		const {
			registerCheckoutFilters,
		} = require( '@woocommerce/blocks-checkout' );
		const [ [ , { placeOrderButtonLabel } ] ] =
			registerCheckoutFilters.mock.calls;

		mockSettings = {
			[ `${ NAMESPACE }_data` ]: { order_button_text: 'Buy now' },
		};
		expect( placeOrderButtonLabel( 'Place Order' ) ).toBe( 'Buy now' );

		mockSettings = { [ `${ NAMESPACE }_data` ]: { order_button_text: '' } };
		expect( placeOrderButtonLabel( 'Place Order' ) ).toBe( 'Place Order' );
	} );
} );
