/**
 * Classic checkout tests: the agreement sentence shows the label of the order button.
 */

describe( 'classic checkout', () => {
	let handlers;

	const getSentence = () => document.querySelector( 'p' ).textContent;

	const render = ( button ) => {
		document.body.innerHTML = `
			<p>By selecting <span class="wc-subscriptions-lite-order-button-label">Place order</span>, you agree.</p>
			${ button }`;
	};

	beforeAll( () => {
		handlers = {};
		// Only on() is used; the events are WooCommerce's.
		window.jQuery = () => ( {
			on: ( events, handler ) =>
				events.split( ' ' ).forEach( ( event ) => {
					handlers[ event ] = handler;
				} ),
		} );
		require( '../index' );
	} );

	afterAll( () => {
		delete window.jQuery;
	} );

	it.each( [ 'payment_method_selected', 'updated_checkout' ] )(
		'follows the button on %s',
		( event ) => {
			render( '<button id="place_order">Pay <b>&</b> go</button>' );

			handlers[ event ]();

			expect( getSentence() ).toBe( 'By selecting Pay & go, you agree.' );
		}
	);

	it( 'keeps the printed label when there is no button', () => {
		render( '' );

		handlers.updated_checkout();

		expect( getSentence() ).toBe( 'By selecting Place order, you agree.' );
	} );
} );
