/**
 * Cart & Checkout Blocks filters for subscription lines.
 *
 * Reads the per-item and cart-level data that Lite's Store API extension
 * exposes (namespace `woocommerce-subscriptions-lite`) to:
 *   - append the billing cadence to the line price/subtotal ("<price/> / month");
 *   - relabel the order total "Total due today" when the cart has a subscription;
 *   - put the merchant's text on the order button, from the script's own data;
 *   - send back the hash of the terms shown for each line when the order is placed, so the
 *     server can refuse an order on terms that changed since.
 *
 * The cadence string is preformatted server-side (`price_cadence`) so the PHP
 * formatter is the single source of truth and the two surfaces cannot drift.
 * The frequency lives on the price (not a separate row) so the Blocks surface
 * reads the same as the classic cart. No recurring-totals panel - due-today
 * equals the recurring amount in the free tier.
 */

import { registerCheckoutFilters } from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';
import { dispatch, select, subscribe } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

import './style.scss';

const NAMESPACE = 'woocommerce-subscriptions-lite';

/**
 * The Lite per-item / cart extension payload, or null when absent.
 *
 * @param {Object} extensions Extensions object passed to the filter.
 * @return {Object|null} The namespaced payload.
 */
const liteData = ( extensions ) =>
	extensions && extensions[ NAMESPACE ] ? extensions[ NAMESPACE ] : null;

/**
 * Append the server-formatted cadence to a price-format string
 * ("<price/> / month"), or leave it unchanged for one-time lines.
 *
 * @param {string} value      Price format string containing the `<price/>` token.
 * @param {Object} extensions Cart-item extensions.
 * @return {string} The format string with the cadence appended.
 */
const appendCadence = ( value, extensions ) => {
	const data = liteData( extensions );
	const suffix = data && data.price_cadence ? data.price_cadence : '';
	return suffix ? `${ value } ${ suffix }` : value;
};

registerCheckoutFilters( NAMESPACE, {
	cartItemPrice: appendCadence,
	subtotalPriceFormat: appendCadence,
	totalLabel: ( value, extensions ) => {
		const data = liteData( extensions );
		return data && data.has_subscriptions
			? __( 'Total due today', 'woocommerce-subscriptions-lite' )
			: value;
	},
	// The server leaves the text empty when the cart has no subscription.
	placeOrderButtonLabel: ( value ) =>
		getSetting( `${ NAMESPACE }_data` )?.order_button_text || value,
} );

let sentHashes = '';

/**
 * Put the terms hash of every subscription line in the checkout request data. Runs on every
 * change of the cart store, so the request always carries what the page shows.
 */
const syncPlanTermsHashes = () => {
	const cart = select( 'wc/store/cart' )?.getCartData();
	const checkout = dispatch( 'wc/store/checkout' );
	if ( ! cart?.items || ! checkout?.setExtensionData ) {
		return;
	}

	const hashes = {};
	cart.items.forEach( ( item ) => {
		const hash = liteData( item.extensions )?.terms_hash;
		if ( hash ) {
			hashes[ item.key ] = hash;
		}
	} );

	const serialized = JSON.stringify( hashes );
	if ( serialized !== sentHashes ) {
		sentHashes = serialized;
		checkout.setExtensionData( NAMESPACE, { plan_terms_hashes: hashes } );
	}
};

subscribe( syncPlanTermsHashes, 'wc/store/cart' );
syncPlanTermsHashes();
