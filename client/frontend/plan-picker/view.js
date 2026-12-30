/**
 * Plan picker view module.
 *
 * The Interactivity API store behind templates/single-product/plan-picker.php:
 * the purchase-mode radios drive the plan select's visibility and disabled
 * state through the template's `data-wp-bind` directives, and the selected
 * option and plan drive the subscription label and the product's price.
 *
 * No prices are computed in the browser. The server renders every choice's
 * price HTML: a simple product's plans in the picker context, a variable
 * product's in each variation's `subscriptions_lite.plans`. This module only swaps the selected choice's
 * HTML into the price element: every price marker of a simple product, or
 * the variation price in a variable product's form. It exposes no events or
 * filters.
 *
 * It also tells the express payment agreement under the form, which lives
 * outside the picker, whether a subscription is selected: `state.subscribing`
 * holds that per product, and the agreement's `isAgreementHidden` reads it.
 */

import { getContext, getElement, store } from '@wordpress/interactivity';

import './style.scss';

/**
 * Each picker's price targets, keyed by the picker's fieldset: the elements
 * the selected choice's price is written to, each with the one-time price
 * HTML it shows on the one-time option.
 *
 * @type {WeakMap<Element, Array<{element: Element, oneTimeHtml: string}>>}
 */
const priceTargets = new WeakMap();

/**
 * The picker fieldset an element belongs to.
 *
 * @param {Element} element An element inside the picker.
 * @return {Element|null} The picker's fieldset.
 */
function getPicker( element ) {
	return element.closest( '.wc-subscriptions-lite-plan-picker' );
}

/**
 * Write the selected choice's price HTML to the picker's price targets: the
 * stored one-time HTML on the one-time option, else the selected plan's
 * server-rendered HTML (empty when another plugin hid the price).
 *
 * @param {Element} picker  The picker's fieldset.
 * @param {Object}  context The picker's context.
 */
function writePrice( picker, context ) {
	const targets = priceTargets.get( picker );
	if ( ! targets ) {
		return;
	}
	const planHtml = context.plans?.[ context.planId ]?.price_html ?? '';
	targets.forEach( ( { element, oneTimeHtml } ) => {
		element.innerHTML =
			context.mode === 'one-time' ? oneTimeHtml : planHtml;
	} );
}

/**
 * Publish whether the picker's product has a subscription selected: the
 * subscribe option, and on a variable product a variation shown.
 *
 * @param {Element} picker  The picker's fieldset.
 * @param {Object}  context The picker's context.
 */
function publishSubscribing( picker, context ) {
	const productId = picker?.getAttribute( 'data-wcsl-product-id' );
	if ( ! productId ) {
		return;
	}
	state.subscribing[ productId ] =
		context.mode !== 'one-time' &&
		( ! context.isVariable || context.variationChosen );
}

const { state } = store( 'woocommerce-subscriptions-lite/plan-picker', {
	state: {
		/** Whether a subscription is selected, by product id; unset until the picker runs. */
		subscribing: {},
		get isOneTime() {
			return getContext().mode === 'one-time';
		},
		/**
		 * Whether the express payment agreement of a product is hidden: until
		 * its picker runs, as the server painted it; then whenever no
		 * subscription is selected.
		 */
		get isAgreementHidden() {
			const { productId, initiallyHidden } = getContext();
			const subscribing = state.subscribing[ productId ];
			return subscribing === undefined
				? Boolean( initiallyHidden )
				: ! subscribing;
		},
		/**
		 * Variable products keep the whole picker hidden until a variation is
		 * chosen; simple products seed `variationChosen` true and never hide.
		 */
		get isPickerHidden() {
			const context = getContext();
			return context.isVariable && ! context.variationChosen;
		},
		/** Whether the selected plan ends after a set number of payments. */
		get isFixedLength() {
			const context = getContext();
			return context.fixedLengthPlanIds.includes( context.planId );
		},
		/**
		 * "Subscribe & save" when the selected plan makes this product (or
		 * the shown variation) cheaper, else "Subscribe".
		 */
		get subscribeLabel() {
			const context = getContext();
			return context.plans?.[ context.planId ]?.saves
				? context.labels.subscribeAndSave
				: context.labels.subscribe;
		},
	},
	actions: {
		setMode() {
			const { ref } = getElement();
			if ( ! ref.checked ) {
				return;
			}
			const context = getContext();
			context.mode = ref.value;
			writePrice( getPicker( ref ), context );
			publishSubscribing( getPicker( ref ), context );
		},
		setPlan() {
			const { ref } = getElement();
			const context = getContext();
			context.planId = ref.value;
			writePrice( getPicker( ref ), context );
		},
	},
	callbacks: {
		/**
		 * Enable the Subscribe radio once the module is running.
		 *
		 * The no-JS baseline paints the radio disabled because without this
		 * module the subscribe path cannot reveal or enable the plan select -
		 * it would be operable but inert. `disabled` is not a bound prop on
		 * the radio, so later re-renders never restore it.
		 */
		enableSubscribeRadio() {
			getElement().ref.disabled = false;
		},

		/**
		 * Simple products: find every price marker of this product (a theme
		 * may print the price more than once) and keep each one's
		 * server-painted HTML as its one-time price.
		 */
		initPriceBridge() {
			const { ref } = getElement();
			publishSubscribing( ref, getContext() );
			const productId = ref.getAttribute( 'data-wcsl-product-id' );
			if ( ! productId ) {
				return;
			}
			// The id is a server-printed integer, so it needs no escaping in the selector.
			const markers = Array.from(
				document.querySelectorAll(
					`.wc-subscriptions-lite-product-price[data-wcsl-product-id="${ productId }"]`
				)
			);
			if ( markers.length ) {
				priceTargets.set(
					ref,
					markers.map( ( element ) => ( {
						element,
						oneTimeHtml: element.innerHTML,
					} ) )
				);
			}
		},

		/**
		 * Variable products: bridge WooCommerce's variation events into the
		 * picker. `show_variation` fires once WooCommerce rendered the chosen
		 * variation in the form, on both the embedded and the AJAX variation
		 * paths; the picker shows, takes the variation's plans, and writes
		 * the selected plan's price into the variation price. When
		 * WooCommerce shows no variation price there is nothing to write, and
		 * only the label follows the plan.
		 *
		 * The variations form emits its events through jQuery, which
		 * WooCommerce always loads on variable product pages, so the bridge
		 * (guardedly) rides on window.jQuery.
		 */
		initVariationBridge() {
			const { ref } = getElement();
			const form = ref.closest( 'form.variations_form' );
			if ( ! form || typeof window.jQuery !== 'function' ) {
				return;
			}

			const context = getContext();
			const $form = window.jQuery( form );
			publishSubscribing( ref, context );

			$form.on( 'show_variation.wcslPlanPicker', ( _, variation ) => {
				context.variationChosen = true;
				context.plans = variation?.subscriptions_lite?.plans || {};
				publishSubscribing( ref, context );

				const oneTimeHtml = variation?.price_html || '';
				const element = form.querySelector(
					'.woocommerce-variation-price'
				);
				if ( ! oneTimeHtml || ! element ) {
					priceTargets.delete( ref );
					return;
				}
				priceTargets.set( ref, [ { element, oneTimeHtml } ] );
				writePrice( ref, context );
			} );

			// `reset_data` fires on a cleared selection, `hide_variation` when
			// the chosen attributes match nothing: hide the picker again and
			// forget the variation's plans and price.
			$form.on(
				'reset_data.wcslPlanPicker hide_variation.wcslPlanPicker',
				() => {
					context.variationChosen = false;
					context.plans = {};
					priceTargets.delete( ref );
					publishSubscribing( ref, context );
				}
			);

			// A variation chosen before the picker hydrated (default
			// attributes) showed without the bridge: match it again.
			// WooCommerce prints the field as "0" until a variation is chosen.
			const variationId = form.querySelector( 'input.variation_id' );
			if ( variationId && parseInt( variationId.value, 10 ) > 0 ) {
				$form.trigger( 'check_variations' );
			}

			return () => $form.off( '.wcslPlanPicker' );
		},
	},
} );
