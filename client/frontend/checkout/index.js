/**
 * Cart & Checkout Blocks filters for subscription lines.
 *
 * Reads the per-item and cart-level data that Lite's Store API extension
 * exposes (namespace `woocommerce-subscriptions-lite`) to:
 *   - append the billing cadence to the line price/subtotal ("<price/> / month");
 *   - relabel the order total "Total due today" when the cart has a subscription.
 *
 * The cadence string is preformatted server-side (`price_cadence`) so the PHP
 * formatter is the single source of truth and the two surfaces cannot drift.
 * The frequency lives on the price (not a separate row) so the Blocks surface
 * reads the same as the classic cart. No recurring-totals panel - due-today
 * equals the recurring amount in the free tier.
 */

// eslint-disable-next-line import/no-unresolved -- Provided by WooCommerce Blocks at runtime; externalized to `wc-blocks-checkout` at build, not bundled.
import { registerCheckoutFilters } from '@woocommerce/blocks-checkout';
import { __ } from '@wordpress/i18n';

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
} );

// Woo resolves the submit label before some carts finish loading. Update only
// the label text, preserving the optional amount, separator and loading icon.
const originalLabels = new WeakMap();
function checkoutLabel( button, custom ) {
	const container = button?.querySelector( '.wc-block-components-checkout-place-order-button__text' );
	const node = container && Array.from( container.childNodes ).find( child => child.nodeType === Node.TEXT_NODE && child.nodeValue.trim() );
	if ( ! node ) {
		return button?.innerText?.trim() || '';
	}
	if ( custom ) {
		if ( node.nodeValue !== custom ) {
			originalLabels.set( node, node.nodeValue );
			node.nodeValue = custom;
		}
	} else if ( originalLabels.has( node ) ) {
		node.nodeValue = originalLabels.get( node );
		originalLabels.delete( node );
	}
	return node.nodeValue.trim();
}

// Woo does not expose a slot immediately above the checkout button. Keep the
// disclosure there on re-renders and send its proof through the Store API.
function mountDisclosure() {
	const data = window.wp?.data;
	const store = data?.select( 'wc/store/cart' );
	const cart = store?.getCartData?.();
	const terms = cart?.extensions?.[ NAMESPACE ];
	const checkout = document.querySelector( '.wc-block-components-checkout-place-order-button' );
	const totals = document.querySelector( '.wp-block-woocommerce-cart-order-summary-totals-block' );
	const anchor = checkout || totals;
	if ( ! anchor ) {
		return;
	}
	const parent = anchor.parentElement;
	let wrapper = parent.querySelector( ':scope > .wcsl-block-disclosure' );
	const label = checkoutLabel( checkout, terms?.button_label );
	const markup = checkout ? terms?.agreement_html : terms?.summary_html;
	if ( ! markup ) {
		wrapper?.remove();
		return;
	}
	if ( ! wrapper ) {
		wrapper = document.createElement( 'div' );
		wrapper.className = 'wcsl-block-disclosure';
		parent.insertBefore( wrapper, anchor );
	}
	if ( wrapper.dataset.terms === markup && wrapper.dataset.button === label ) {
		return;
	}
	wrapper.dataset.terms = markup;
	wrapper.dataset.button = label;
	wrapper.innerHTML = markup; // The server escapes the order figures and filters editable HTML.
	if ( checkout ) {
		wrapper.querySelectorAll( '[data-wcsl-order-label]' ).forEach( span => { span.textContent = label; } );
		const box = wrapper.querySelector( 'input[type="checkbox"]' );
		const set = data.dispatch( 'wc/store/checkout' ).setExtensionData;
		set( NAMESPACE, { proof: terms.proof, checked: false, button: label } );
		box?.addEventListener( 'change', () => set( NAMESPACE, { proof: terms.proof, checked: box.checked, button: label } ) );
	}
}
let scheduled = false;
function scheduleMount() {
	if ( ! scheduled ) {
		scheduled = true;
		requestAnimationFrame( () => { scheduled = false; mountDisclosure(); } );
	}
}
new MutationObserver( scheduleMount ).observe( document.body, { childList: true, subtree: true } );
window.wp?.data?.subscribe( scheduleMount, 'wc/store/cart' );
scheduleMount();
