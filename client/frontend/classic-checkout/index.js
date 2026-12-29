/**
 * Keeps the button's label in the agreement sentence the same as the label of the order button.
 *
 * WooCommerce changes the button in the browser when the shopper selects a payment method, and
 * announces it only through jQuery events.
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
};

jQuery( document.body ).on(
	'payment_method_selected updated_checkout',
	updateLabels
);
