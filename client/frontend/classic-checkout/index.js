/**
 * Keeps the button's label in the agreement sentence the same as the label of the order button,
 * and sends that label with the order, for the record of what the shopper agreed to.
 *
 * WooCommerce changes the button in the browser when the shopper selects a payment method, and
 * announces it only through jQuery events. The label is read once more when the order is placed,
 * in case the button changed without an event.
 */

import jQuery from 'jquery';

const updateLabels = () => {
	const label = document.getElementById( 'place_order' )?.textContent.trim();
	if ( ! label ) {
		return;
	}

	document
		.querySelectorAll( '.wc-subscriptions-lite-order-button-label' )
		.forEach( ( element ) => {
			element.textContent = label;
		} );
	document
		.querySelectorAll( '.wc-subscriptions-lite-order-button-label-field' )
		.forEach( ( field ) => {
			field.value = label;
		} );
};

jQuery( document.body ).on(
	'payment_method_selected updated_checkout',
	updateLabels
);
// Handlers of this event run on the form only, and one returning false would stop the order.
jQuery( 'form.checkout' ).on( 'checkout_place_order', () => {
	updateLabels();
} );
