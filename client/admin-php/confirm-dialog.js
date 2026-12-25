/**
 * Confirmation dialog for the subscription action forms (Suspend, Cancel).
 *
 * The server prints one empty `<dialog>` per page and puts the copy on each form
 * that needs a confirmation: `data-wcsl-confirm` is the prompt and
 * `data-wcsl-confirm-button` the label of the button that confirms it. The native
 * dialog traps focus, closes on Escape and returns focus to the link that opened it.
 *
 * Self-gates on the dialog, so other admin-php screens do no work.
 */

/**
 * Ask in `dialog` before any form with a prompt is submitted.
 *
 * @param {HTMLDialogElement} dialog The page's confirmation dialog.
 */
function initDialog( dialog ) {
	const message = dialog.querySelector( '[data-wcsl-confirm-message]' );
	const backButton = dialog.querySelector( '[data-wcsl-confirm-back]' );
	const submitButton = dialog.querySelector( '[data-wcsl-confirm-submit]' );
	let pendingForm = null;

	document.querySelectorAll( 'form[data-wcsl-confirm]' ).forEach( ( form ) =>
		form.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			pendingForm = form;
			message.textContent = form.dataset.wcslConfirm;
			submitButton.textContent = form.dataset.wcslConfirmButton;
			dialog.showModal();
		} )
	);

	backButton.addEventListener( 'click', () => dialog.close() );
	submitButton.addEventListener( 'click', () => {
		dialog.close();
		// submit() fires no submit event, so the form does not ask again.
		pendingForm.submit();
	} );
}

function init() {
	const dialog = document.querySelector( '.wc-subs-lite-confirm-dialog' );
	if ( dialog ) {
		initDialog( dialog );
	}
}

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
