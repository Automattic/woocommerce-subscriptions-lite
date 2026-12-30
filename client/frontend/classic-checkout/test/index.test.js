/**
 * Classic checkout tests: the agreement sentence shows the label of the order button, and the
 * label is sent with the order.
 */

const mockHandlers = {};

jest.mock(
	'jquery',
	// Only on() is used; the events are WooCommerce's.
	() => () => ( {
		on: ( events, handler ) =>
			events.split( ' ' ).forEach( ( event ) => {
				mockHandlers[ event ] = handler;
			} ),
	} ),
	{ virtual: true }
);

require( '../index' );

describe( 'classic checkout', () => {
	const getTexts = () =>
		[ ...document.querySelectorAll( 'p' ) ].map(
			( { textContent } ) => textContent
		);

	const getField = () =>
		document.querySelector(
			'.wc-subscriptions-lite-order-button-label-field'
		).value;

	const render = ( button ) => {
		const label =
			'<span class="wc-subscriptions-lite-order-button-label">Place order</span>';
		const field =
			'<input type="hidden" name="_wcsl_order_button_label" class="wc-subscriptions-lite-order-button-label-field" value="Place order" />';
		document.body.innerHTML = `<p>${ label } renews.</p><p>By selecting ${ label }, you agree.</p>${ field }${ button }`;
	};

	it.each( [
		'payment_method_selected',
		'updated_checkout',
		'checkout_place_order',
	] )(
		'every label and the field follow the button on %s, as plain text',
		( event ) => {
			render(
				'<button id="place_order">Pay &lt;b&gt;now&lt;/b&gt; &amp; <i>go</i></button>'
			);

			const result = mockHandlers[ event ]();

			expect( getTexts() ).toEqual( [
				'Pay <b>now</b> & go renews.',
				'By selecting Pay <b>now</b> & go, you agree.',
			] );
			expect( getField() ).toBe( 'Pay <b>now</b> & go' );
			expect( result ).not.toBe( false );
		}
	);

	it( 'keeps the printed label when there is no button', () => {
		render( '' );

		mockHandlers.updated_checkout();

		expect( getTexts() ).toEqual( [
			'Place order renews.',
			'By selecting Place order, you agree.',
		] );
		expect( getField() ).toBe( 'Place order' );
	} );
} );
