/**
 * Classic checkout tests: the agreement sentence shows the label of the order button.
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

			mockHandlers[ event ]();

			expect( getTexts() ).toEqual( [
				'Pay <b>now</b> & go renews.',
				'By selecting Pay <b>now</b> & go, you agree.',
			] );
		}
	);

	it( 'keeps the printed label when there is no button', () => {
		render( '' );

		mockHandlers.updated_checkout();

		expect( getTexts() ).toEqual( [
			'Place order renews.',
			'By selecting Place order, you agree.',
		] );
	} );
} );
