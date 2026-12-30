/**
 * Classic checkout tests: the texts show the label of the order button, and the shopper's tick stays
 * when the order review is refreshed.
 */

const mockHandlers = {};
const mockTrigger = jest.fn();

jest.mock(
	'jquery',
	// Only these two are used; the events are WooCommerce's.
	() => ( element ) => ( {
		trigger: ( event ) => mockTrigger( element, event, element.checked ),
		on: ( events, handler ) =>
			events.split( ' ' ).forEach( ( event ) => {
				( mockHandlers[ event ] ??= [] ).push( handler );
			} ),
	} ),
	{ virtual: true }
);

require( '../index' );

const trigger = ( event ) =>
	mockHandlers[ event ].forEach( ( handler ) => handler() );

describe( 'classic checkout', () => {
	const getTexts = () =>
		[ ...document.querySelectorAll( 'p' ) ].map(
			( { textContent } ) => textContent
		);

	const render = ( button ) => {
		const label =
			'<span class="wc-subscriptions-lite-order-button-label">Place order</span>';
		document.body.innerHTML = `<p>${ label } renews.</p><p>By selecting ${ label }, you agree.</p>${ button }`;
	};

	it.each( [ 'payment_method_selected', 'updated_checkout' ] )(
		'every label follows the button on %s, as plain text',
		( event ) => {
			render(
				'<button id="place_order">Pay &lt;b&gt;now&lt;/b&gt; &amp; <i>go</i></button>'
			);

			trigger( event );

			expect( getTexts() ).toEqual( [
				'Pay <b>now</b> & go renews.',
				'By selecting Pay <b>now</b> & go, you agree.',
			] );
		}
	);

	it( 'keeps the printed label when there is no button', () => {
		render( '' );

		trigger( 'updated_checkout' );

		expect( getTexts() ).toEqual( [
			'Place order renews.',
			'By selecting Place order, you agree.',
		] );
	} );
} );

describe( 'agreement checkbox', () => {
	const getCheckbox = () =>
		document.getElementById(
			'woocommerce_subscriptions_lite_agreement_checkbox'
		);

	const print = () => {
		document.body.innerHTML =
			'<input type="checkbox" id="terms"><input type="checkbox" id="woocommerce_subscriptions_lite_agreement_checkbox">';
	};

	// WooCommerce prints this part of the page again, then announces it.
	const refresh = () => {
		print();
		trigger( 'updated_checkout' );
	};

	beforeEach( () => {
		document.body.innerHTML = '';
		trigger( 'updated_checkout' );
		print();
		mockTrigger.mockClear();
	} );

	it( 'keeps the tick through refreshes', () => {
		getCheckbox().click();

		refresh();
		expect( getCheckbox().checked ).toBe( true );
		refresh();
		expect( getCheckbox().checked ).toBe( true );
	} );

	it( 'has WooCommerce check the tick again, and leaves a checkbox without one alone', () => {
		refresh();
		expect( mockTrigger ).not.toHaveBeenCalled();

		getCheckbox().click();
		refresh();
		expect( mockTrigger.mock.calls ).toEqual( [
			[ getCheckbox(), 'validate', true ],
		] );
	} );

	it( 'stays without a tick that the shopper removed', () => {
		getCheckbox().click();
		getCheckbox().click();

		refresh();

		expect( getCheckbox().checked ).toBe( false );
	} );

	it( 'drops a tick that the browser put back on a reload', () => {
		getCheckbox().checked = true;

		trigger( 'updated_checkout' );

		expect( getCheckbox().checked ).toBe( false );
	} );

	it( 'forgets the tick when a refresh prints no checkbox', () => {
		getCheckbox().click();
		document.body.innerHTML = '';
		trigger( 'updated_checkout' );

		refresh();

		expect( getCheckbox().checked ).toBe( false );
	} );

	it( 'is not touched when a payment method is selected', () => {
		getCheckbox().checked = true;

		trigger( 'payment_method_selected' );

		expect( getCheckbox().checked ).toBe( true );
	} );

	it( 'does not follow another checkbox', () => {
		document.getElementById( 'terms' ).click();

		refresh();

		expect( getCheckbox().checked ).toBe( false );
	} );
} );
