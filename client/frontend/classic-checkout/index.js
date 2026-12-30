/**
 * Keeps the subscription terms up to date with the page:
 *   - the button's label in the texts is the label of the order button. WooCommerce changes the
 *     button in the browser when the shopper selects a payment method;
 *   - the shopper's tick in the agreement checkbox stays when WooCommerce prints this part of the
 *     checkout again.
 *
 * WooCommerce announces both only through jQuery events.
 */

import jQuery from 'jquery';

// AgreementCheck::CHECKBOX_ID in PHP.
const CHECKBOX_ID = 'woocommerce_subscriptions_lite_agreement_checkbox';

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

// Whether the shopper ticked the checkbox on this page.
let isTicked = false;

/**
 * Put the shopper's tick back in the new checkbox. In both directions: a tick that the browser put
 * back on a reload goes. Without a checkbox the tick is forgotten.
 */
const restoreTick = () => {
	const checkbox = document.getElementById( CHECKBOX_ID );
	if ( ! checkbox ) {
		isTicked = false;
		return;
	}

	checkbox.checked = isTicked;
	if ( isTicked ) {
		// WooCommerce marked the new checkbox as invalid when the refresh returned an error.
		jQuery( checkbox ).trigger( 'validate' );
	}
};

// On the document: the checkbox is replaced on each refresh.
document.addEventListener( 'change', ( { target } ) => {
	if ( target.id === CHECKBOX_ID ) {
		isTicked = target.checked;
	}
} );

jQuery( document.body ).on(
	'payment_method_selected updated_checkout',
	updateLabels
);
jQuery( document.body ).on( 'updated_checkout', restoreTick );
