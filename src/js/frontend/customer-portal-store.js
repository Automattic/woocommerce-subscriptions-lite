/**
 * Customer-portal Interactivity API store.
 *
 * The server seeds the cancellation dialog, the timing of cancellation and
 * translated failure messages. Refresh the subscription after a successful POST.
 *
 * The store namespace is part of the public extension contract: a premium
 * overlay imports this same store to add actions without forking the renderer.
 */

import { store, getElement } from '@wordpress/interactivity';

// Import the portal stylesheet so @wordpress/scripts compiles the SCSS, adds
// vendor prefixes, and emits the stylesheet (style-customer-portal.css) plus
// its RTL variant into build/modules/. The portal asset loader enqueues the
// compiled CSS; the JS module itself carries no runtime style dependency.
import './style.scss';

const STORE_NAMESPACE = 'woocommerce-subscriptions-lite/customer-portal';

/**
 * Send the cancellation request using the customer's REST nonce.
 *
 * @param {Object} currentState The store state.
 * @return {Promise<void>} Resolves on success and rejects on failure.
 */
function cancelSubscription( currentState ) {
	return fetch(
		`${ currentState.restBase }${ currentState.contractId }/action`,
		{
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': currentState.nonce,
			},
			body: JSON.stringify( {
				action: 'cancel',
				extension_slug: currentState.extensionSlug,
				action_args: { at_period_end: currentState.atPeriodEnd },
			} ),
		}
	).then( ( response ) => {
		if ( ! response.ok ) {
			return response.json().then(
				// Only Lite's own errors carry customer copy; engine errors fall back to the base message.
				( payload ) =>
					Promise.reject(
						new Error(
							payload &&
							String( payload.code || '' ).startsWith(
								'woocommerce_subscriptions_lite_'
							)
								? payload.message
								: ''
						)
					),
				() => Promise.reject( new Error( '' ) )
			);
		}
	} );
}

const { state } = store( STORE_NAMESPACE, {
	actions: {
		/**
		 * Open the cancel confirmation dialog. Remembers the trigger so focus
		 * returns to it on close.
		 */
		openCancelModal() {
			const dialog = document.querySelector(
				'dialog.wc-subscriptions-lite-cancel-modal'
			);
			if ( ! dialog || typeof dialog.showModal !== 'function' ) {
				return;
			}
			// Remember the trigger (the clicked button) so focus returns to it
			// when the dialog closes.
			const element = getElement();
			dialog.__triggerEl = ( element && element.ref ) || null;
			state.error = '';
			state.modalOpen = true;
			dialog.showModal();
		},

		/**
		 * Close the cancel dialog and return focus to the trigger.
		 */
		closeCancelModal() {
			const dialog = document.querySelector(
				'dialog.wc-subscriptions-lite-cancel-modal'
			);
			state.modalOpen = false;
			if ( ! dialog ) {
				return;
			}
			if ( typeof dialog.close === 'function' && dialog.open ) {
				dialog.close();
			}
			const trigger = dialog.__triggerEl;
			dialog.__triggerEl = null;
			if ( trigger && typeof trigger.focus === 'function' ) {
				trigger.focus();
			}
		},

		/**
		 * Submit the cancel. Forwards the server-resolved `atPeriodEnd` mode.
		 */
		*submitCancel() {
			if ( state.submitting ) {
				return;
			}
			state.submitting = true;
			state.error = '';
			try {
				yield cancelSubscription( state );
				window.location.reload();
			} catch ( error ) {
				state.submitting = false;
				state.error = formatError( error && error.message );
			}
		},
	},
	callbacks: {
		/**
		 * Mirror native dialog dismissal (ESC / backdrop) back into state so the
		 * store and the DOM agree, and return focus to the trigger.
		 */
		onDialogClose() {
			state.modalOpen = false;
			const dialog = document.querySelector(
				'dialog.wc-subscriptions-lite-cancel-modal'
			);
			if ( ! dialog ) {
				return;
			}
			const trigger = dialog.__triggerEl;
			dialog.__triggerEl = null;
			if ( trigger && typeof trigger.focus === 'function' ) {
				trigger.focus();
			}
		},
	},
} );

/**
 * Combine the cancellation message with any customer-facing server detail.
 *
 * @param {string} detail Server-supplied detail (may be empty).
 * @return {string} The error message.
 */
function formatError( detail ) {
	const copy = state.i18n || {};
	const base = copy.cancelError || '';
	const suffix = copy.errorSuffix || '';
	const message = detail ? `${ base } ${ detail }` : base;
	return suffix ? `${ message } ${ suffix }` : message;
}
