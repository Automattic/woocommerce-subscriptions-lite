/**
 * Plan picker store tests: the label and the price swap, driven through the
 * store's actions and callbacks with a stubbed Interactivity API.
 */

import { getContext, getElement, store } from '@wordpress/interactivity';

// The build externalizes the module (an import map at runtime), so it is not installed.
jest.mock(
	'@wordpress/interactivity',
	() => ( {
		getContext: jest.fn(),
		getElement: jest.fn(),
		// The real store returns the merged store; its state is what the module's getters read.
		store: jest.fn( ( namespace, definition ) => definition ),
	} ),
	{ virtual: true }
);
jest.mock( '../style.scss', () => ( {} ) );

require( '../view' );

const { state, actions, callbacks } = store.mock.calls[ 0 ][ 1 ];

const labels = { subscribe: 'Subscribe', subscribeAndSave: 'Subscribe & save' };

/**
 * Run a store member with the given context and element.
 *
 * @param {Function} member  Store getter, action or callback.
 * @param {Object}   context Picker context.
 * @param {Element}  ref     Element the directive is on.
 * @return {*} The member's result.
 */
function run( member, context, ref ) {
	getContext.mockReturnValue( context );
	getElement.mockReturnValue( { ref } );
	return member();
}

describe( 'simple product', () => {
	let picker;
	let marker;
	let other;
	let repeated;
	let context;

	beforeEach( () => {
		document.body.innerHTML = `
			<span class="wc-subscriptions-lite-product-price" data-wcsl-product-id="7">one-time</span>
			<span class="wc-subscriptions-lite-product-price" data-wcsl-product-id="8">other</span>
			<span class="wc-subscriptions-lite-product-price" data-wcsl-product-id="7">one-time again</span>
			<fieldset class="wc-subscriptions-lite-plan-picker" data-wcsl-product-id="7">
				<input type="radio" value="one-time" />
				<input type="radio" value="subscribe" />
				<select><option value="1"></option><option value="2"></option></select>
			</fieldset>`;
		picker = document.querySelector( 'fieldset' );
		[ marker, other, repeated ] = document.querySelectorAll(
			'.wc-subscriptions-lite-product-price'
		);
		context = {
			mode: 'one-time',
			isVariable: false,
			variationChosen: true,
			plans: {
				1: { price_html: 'plan one', saves: true },
				2: { price_html: 'plan two', saves: false },
			},
			planId: '1',
			labels,
		};
		run( callbacks.initPriceBridge, context, picker );
	} );

	it( 'shows the selected plan price and restores the one-time price', () => {
		const subscribe = picker.querySelector( '[value="subscribe"]' );
		subscribe.checked = true;
		run( actions.setMode, context, subscribe );
		expect( marker.innerHTML ).toBe( 'plan one' );

		const select = picker.querySelector( 'select' );
		select.value = '2';
		run( actions.setPlan, context, select );
		expect( marker.innerHTML ).toBe( 'plan two' );
		expect( repeated.innerHTML ).toBe( 'plan two' );
		expect( other.innerHTML ).toBe( 'other' );

		const oneTime = picker.querySelector( '[value="one-time"]' );
		oneTime.checked = true;
		run( actions.setMode, context, oneTime );
		expect( marker.innerHTML ).toBe( 'one-time' );
		expect( repeated.innerHTML ).toBe( 'one-time again' );
	} );

	it( 'ignores the change event of a radio that is not checked', () => {
		const subscribe = picker.querySelector( '[value="subscribe"]' );
		run( actions.setMode, context, subscribe );
		expect( context.mode ).toBe( 'one-time' );
		expect( marker.innerHTML ).toBe( 'one-time' );
	} );

	it( 'follows the plan without a price marker on the page', () => {
		document
			.querySelectorAll( '.wc-subscriptions-lite-product-price' )
			.forEach( ( element ) => element.remove() );
		const bare = document.createElement( 'fieldset' );
		bare.className = 'wc-subscriptions-lite-plan-picker';
		bare.setAttribute( 'data-wcsl-product-id', '9' );
		bare.innerHTML = '<input type="radio" value="subscribe" />';
		document.body.appendChild( bare );
		run( callbacks.initPriceBridge, context, bare );

		const subscribe = bare.querySelector( 'input' );
		subscribe.checked = true;
		expect( () =>
			run( actions.setMode, context, subscribe )
		).not.toThrow();
		expect( context.mode ).toBe( 'subscribe' );
	} );

	it( 'derives the one-time and hidden picker state', () => {
		expect( run( () => state.isOneTime, context, picker ) ).toBe( true );
		expect( run( () => state.isPickerHidden, context, picker ) ).toBe(
			false
		);
		context.mode = 'subscribe';
		expect( run( () => state.isOneTime, context, picker ) ).toBe( false );
		expect(
			run(
				() => state.isPickerHidden,
				{ isVariable: true, variationChosen: false },
				picker
			)
		).toBe( true );
	} );

	it( 'tells a fixed-length plan from one that renews until cancelled', () => {
		context.fixedLengthPlanIds = [ '2' ];
		expect( run( () => state.isFixedLength, context, picker ) ).toBe(
			false
		);
		context.planId = '2';
		expect( run( () => state.isFixedLength, context, picker ) ).toBe(
			true
		);
	} );

	it( 'enables the subscribe radio on hydration', () => {
		const subscribe = picker.querySelector( '[value="subscribe"]' );
		subscribe.disabled = true;
		run( callbacks.enableSubscribeRadio, context, subscribe );
		expect( subscribe.disabled ).toBe( false );
	} );

	it( 'follows the selected plan in the label', () => {
		expect( run( () => state.subscribeLabel, context, picker ) ).toBe(
			'Subscribe & save'
		);
		context.planId = '2';
		expect( run( () => state.subscribeLabel, context, picker ) ).toBe(
			'Subscribe'
		);
	} );

	it( 'keeps a hidden plan price hidden', () => {
		context.plans[ 1 ].price_html = '';
		const subscribe = picker.querySelector( '[value="subscribe"]' );
		subscribe.checked = true;
		run( actions.setMode, context, subscribe );
		expect( marker.innerHTML ).toBe( '' );
	} );
} );

describe( 'variable product', () => {
	let form;
	let picker;
	let context;
	let handlers;

	/**
	 * A jQuery stand-in that records the handlers bound on the form.
	 */
	function fakeJQuery() {
		handlers = {};
		const wrapped = {
			on( events, handler ) {
				events.split( ' ' ).forEach( ( event ) => {
					handlers[ event.split( '.' )[ 0 ] ] = handler;
				} );
				return wrapped;
			},
			off: jest.fn(),
			trigger: jest.fn(),
		};
		window.jQuery = () => wrapped;
		return wrapped;
	}

	/**
	 * Show a variation the way WooCommerce does: render its price in the
	 * form, then trigger `show_variation`.
	 *
	 * @param {Object} variation Variation payload.
	 */
	function showVariation( variation ) {
		form.querySelector( '.single_variation' ).innerHTML = `
			<div class="woocommerce-variation-price">${ variation.price_html }</div>`;
		handlers.show_variation( {}, variation );
	}

	let $form;
	let cleanup;

	/**
	 * Render the variations form and hydrate the picker in it.
	 *
	 * @param {string} variationId The form's `variation_id` value at hydration.
	 */
	function hydrate( variationId ) {
		document.body.innerHTML = `
			<form class="variations_form">
				<input class="variation_id" value="${ variationId }" />
				<div class="single_variation"></div>
				<fieldset class="wc-subscriptions-lite-plan-picker"></fieldset>
			</form>`;
		form = document.querySelector( 'form' );
		picker = document.querySelector( 'fieldset' );
		context = {
			mode: 'subscribe',
			isVariable: true,
			variationChosen: false,
			plans: {},
			planId: '1',
			labels,
		};
		$form = fakeJQuery();
		cleanup = run( callbacks.initVariationBridge, context, picker );
	}

	beforeEach( () => {
		hydrate( '0' );
	} );

	afterEach( () => {
		delete window.jQuery;
	} );

	it.each( [ '', '0' ] )(
		'does not re-check variations when variation_id is "%s"',
		( value ) => {
			hydrate( value );
			expect( $form.trigger ).not.toHaveBeenCalled();
		}
	);

	it( 're-checks variations when a variation was shown before hydration', () => {
		hydrate( '42' );
		expect( $form.trigger ).toHaveBeenCalledWith( 'check_variations' );
	} );

	it( 'unbinds its handlers on teardown', () => {
		cleanup();
		expect( $form.off ).toHaveBeenCalledWith( '.wcslPlanPicker' );
	} );

	it( 'writes the plan price into the variation price', () => {
		showVariation( {
			price_html: 'variation',
			subscriptions_lite: {
				plans: { 1: { price_html: 'variation plan', saves: true } },
			},
		} );

		expect( context.variationChosen ).toBe( true );
		expect(
			form.querySelector( '.woocommerce-variation-price' ).innerHTML
		).toBe( 'variation plan' );
		expect( run( () => state.subscribeLabel, context, picker ) ).toBe(
			'Subscribe & save'
		);
	} );

	it( 'follows the plan and the one-time option in the variation price', () => {
		showVariation( {
			price_html: 'variation',
			subscriptions_lite: {
				plans: {
					1: { price_html: 'variation plan one', saves: true },
					2: { price_html: 'variation plan two', saves: false },
				},
			},
		} );
		const price = form.querySelector( '.woocommerce-variation-price' );

		const select = document.createElement( 'select' );
		select.innerHTML =
			'<option value="1"></option><option value="2"></option>';
		picker.appendChild( select );
		select.value = '2';
		run( actions.setPlan, context, select );
		expect( price.innerHTML ).toBe( 'variation plan two' );
		expect( run( () => state.subscribeLabel, context, picker ) ).toBe(
			'Subscribe'
		);

		const oneTime = document.createElement( 'input' );
		oneTime.type = 'radio';
		oneTime.value = 'one-time';
		oneTime.checked = true;
		picker.appendChild( oneTime );
		run( actions.setMode, context, oneTime );
		expect( price.innerHTML ).toBe( 'variation' );
	} );

	it( 'writes nothing when WooCommerce shows no variation price', () => {
		form.querySelector( '.single_variation' ).innerHTML =
			'<div class="woocommerce-variation-price">untouched</div>';
		handlers.show_variation(
			{},
			{
				price_html: '',
				subscriptions_lite: {
					plans: { 1: { price_html: 'variation plan', saves: true } },
				},
			}
		);
		const price = form.querySelector( '.woocommerce-variation-price' );
		expect( price.innerHTML ).toBe( 'untouched' );

		const select = document.createElement( 'select' );
		select.innerHTML = '<option value="1"></option>';
		picker.appendChild( select );
		run( actions.setPlan, context, select );
		expect( price.innerHTML ).toBe( 'untouched' );
		expect( run( () => state.subscribeLabel, context, picker ) ).toBe(
			'Subscribe & save'
		);
	} );

	it.each( [ 'reset_data', 'hide_variation' ] )(
		'forgets the variation and its price on %s',
		( event ) => {
			showVariation( {
				price_html: 'variation',
				subscriptions_lite: {
					plans: { 1: { price_html: 'variation plan', saves: true } },
				},
			} );
			handlers[ event ]();

			expect( context.variationChosen ).toBe( false );
			expect( context.plans ).toEqual( {} );
			expect( run( () => state.subscribeLabel, context, picker ) ).toBe(
				'Subscribe'
			);

			const price = form.querySelector( '.woocommerce-variation-price' );
			price.innerHTML = 'cleared';
			const select = document.createElement( 'select' );
			select.innerHTML = '<option value="1"></option>';
			picker.appendChild( select );
			run( actions.setPlan, context, select );
			expect( price.innerHTML ).toBe( 'cleared' );
		}
	);
} );

describe( 'express payment agreement', () => {
	let picker;
	let context;

	beforeEach( () => {
		document.body.innerHTML = `
			<fieldset class="wc-subscriptions-lite-plan-picker" data-wcsl-product-id="7">
				<input type="radio" value="one-time" />
				<input type="radio" value="subscribe" />
			</fieldset>`;
		picker = document.querySelector( 'fieldset' );
		context = {
			mode: 'one-time',
			isVariable: false,
			variationChosen: true,
			plans: {},
			planId: '1',
			labels,
			fixedLengthPlanIds: [],
		};
		state.subscribing = {};
	} );

	const agreement = ( productId, initiallyHidden ) => ( {
		productId,
		initiallyHidden,
	} );

	it( 'stays as the server painted it until the picker runs', () => {
		expect(
			run( () => state.isAgreementHidden, agreement( '7', true ) )
		).toBe( true );
		expect(
			run( () => state.isAgreementHidden, agreement( '7', false ) )
		).toBe( false );
	} );

	it( 'follows the selected option of its product once the picker runs', () => {
		run( callbacks.initPriceBridge, context, picker );
		expect(
			run( () => state.isAgreementHidden, agreement( '7', false ) )
		).toBe( true );

		const [ , subscribe ] = picker.querySelectorAll( 'input' );
		subscribe.checked = true;
		run( actions.setMode, context, subscribe );
		expect(
			run( () => state.isAgreementHidden, agreement( '7', true ) )
		).toBe( false );

		expect(
			run( () => state.isAgreementHidden, agreement( '8', true ) )
		).toBe( true );
	} );

	it( 'hides the agreement of a variable product until a variation is shown', () => {
		const handlers = {};
		window.jQuery = jest.fn( () => ( {
			on: ( events, handler ) =>
				events.split( ' ' ).forEach( ( event ) => {
					handlers[ event.split( '.' )[ 0 ] ] = handler;
				} ),
			off: jest.fn(),
			trigger: jest.fn(),
		} ) );
		document.body.innerHTML = `
			<form class="variations_form">
				<fieldset class="wc-subscriptions-lite-plan-picker" data-wcsl-product-id="9"></fieldset>
			</form>`;
		const variablePicker = document.querySelector( 'fieldset' );
		const variableContext = {
			...context,
			mode: 'subscribe',
			isVariable: true,
			variationChosen: false,
		};

		run( callbacks.initVariationBridge, variableContext, variablePicker );
		expect(
			run( () => state.isAgreementHidden, agreement( '9', true ) )
		).toBe( true );

		handlers.show_variation(
			{},
			{ price_html: '', subscriptions_lite: { plans: {} } }
		);
		expect(
			run( () => state.isAgreementHidden, agreement( '9', true ) )
		).toBe( false );

		handlers.reset_data();
		expect(
			run( () => state.isAgreementHidden, agreement( '9', false ) )
		).toBe( true );

		delete window.jQuery;
	} );
} );
