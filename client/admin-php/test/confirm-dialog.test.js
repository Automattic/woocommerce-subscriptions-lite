/**
 * Confirmation dialog on the subscription action forms.
 *
 * Suspend and Cancel ask before they submit. The dialog shows the prompt and
 * button of the form that opened it, and only its confirm button submits.
 */

const form = ( id, attributes = '' ) =>
	`<form id="${ id }" ${ attributes }><button type="submit">${ id }</button></form>`;

const PAGE = `
	${ form(
		'suspend',
		'data-wcsl-confirm="Suspend it now." data-wcsl-confirm-button="Suspend subscription"'
	) }
	${ form(
		'cancel',
		'data-wcsl-confirm="Cancel it now?" data-wcsl-confirm-button="Cancel subscription"'
	) }
	${ form( 'renew' ) }
`;

const DIALOG = `
	<dialog class="wc-subs-lite-confirm-dialog">
		<p data-wcsl-confirm-message></p>
		<button type="button" data-wcsl-confirm-back>Go back</button>
		<button type="button" data-wcsl-confirm-submit></button>
	</dialog>
`;

describe( 'confirm dialog', () => {
	let submitted;

	const load = ( html ) => {
		document.body.innerHTML = html;
		jest.isolateModules( () => require( '../confirm-dialog' ) );
	};
	const get = ( selector ) => document.querySelector( selector );
	// Fires a form's submit event; returns whether the browser goes on to submit it.
	const submit = ( id ) =>
		get( `#${ id }` ).dispatchEvent(
			new window.Event( 'submit', { bubbles: true, cancelable: true } )
		);

	beforeEach( () => {
		submitted = [];
		// jsdom has the dialog element but not its methods, and does not submit forms.
		window.HTMLDialogElement.prototype.showModal = function () {
			this.open = true;
		};
		window.HTMLDialogElement.prototype.close = function () {
			this.open = false;
		};
		jest.spyOn(
			window.HTMLFormElement.prototype,
			'submit'
		).mockImplementation( function () {
			submitted.push( this.id );
		} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete window.HTMLDialogElement.prototype.showModal;
		delete window.HTMLDialogElement.prototype.close;
		document.body.innerHTML = '';
	} );

	it( 'asks with the copy of the submitted form and submits only that form', () => {
		load( PAGE + DIALOG );

		expect( submit( 'cancel' ) ).toBe( false );
		expect( get( 'dialog' ).open ).toBe( true );
		expect( get( '[data-wcsl-confirm-message]' ).textContent ).toBe(
			'Cancel it now?'
		);
		expect( get( '[data-wcsl-confirm-submit]' ).textContent ).toBe(
			'Cancel subscription'
		);
		expect( submitted ).toEqual( [] );

		get( '[data-wcsl-confirm-submit]' ).click();

		expect( submitted ).toEqual( [ 'cancel' ] );
		expect( get( 'dialog' ).open ).toBe( false );
	} );

	it( 'submits nothing after going back, and asks again for another form', () => {
		load( PAGE + DIALOG );

		submit( 'cancel' );
		get( '[data-wcsl-confirm-back]' ).click();

		expect( get( 'dialog' ).open ).toBe( false );
		expect( submitted ).toEqual( [] );

		submit( 'suspend' );
		expect( get( '[data-wcsl-confirm-message]' ).textContent ).toBe(
			'Suspend it now.'
		);
		get( '[data-wcsl-confirm-submit]' ).click();

		expect( submitted ).toEqual( [ 'suspend' ] );
	} );

	it( 'leaves a form without a prompt to submit directly', () => {
		load( PAGE + DIALOG );

		expect( submit( 'renew' ) ).toBe( true );
		expect( get( 'dialog' ).open ).toBe( false );
	} );

	it( 'does nothing on a screen without the dialog', () => {
		load( PAGE );

		expect( submit( 'cancel' ) ).toBe( true );
	} );
} );
