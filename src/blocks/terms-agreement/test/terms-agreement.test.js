/**
 * Terms tests: the checkbox under the disclosure, and its label.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { TermsAgreement } from '../terms-agreement';

global.IS_REACT_ACT_ENVIRONMENT = true;

let mockCheckboxLabel;

jest.mock(
	'@woocommerce/settings',
	() => ( {
		getSetting: ( name ) =>
			( {
				'woocommerce-subscriptions-lite-terms-agreement_data': {
					disclosure: 'It renews.',
					agreement_sentence:
						'By selecting [order_button], you agree.',
					agreement_checkbox_label: mockCheckboxLabel,
				},
			} )[ name ],
	} ),
	{ virtual: true }
);

describe( 'TermsAgreement', () => {
	const labels = [];
	let container;
	let root;

	const Checkbox = ( { label } ) => {
		labels.push( label );
		return <div className="checkbox">{ label }</div>;
	};

	const render = ( orderButtonLabel ) =>
		act( () =>
			root.render(
				<TermsAgreement
					orderButtonLabel={ orderButtonLabel }
					Checkbox={ Checkbox }
				/>
			)
		);

	beforeEach( () => {
		labels.length = 0;
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	it( 'has the checkbox in place of the sentence with a checkbox label', () => {
		mockCheckboxLabel =
			'I agree to <a href="/terms">terms</a>: [order_button].';

		render( '<b>Pay</b> $& go' );

		const [ disclosure, checkbox, ...others ] = container.children;
		expect( disclosure.textContent ).toBe( 'It renews.' );
		expect( checkbox.className ).toBe( 'checkbox' );
		expect( checkbox.textContent ).toBe(
			'I agree to terms: <b>Pay</b> $& go.'
		);
		expect( checkbox.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/terms'
		);
		expect( others ).toEqual( [] );
	} );

	it( 'gives the checkbox a new label only when its text changes', () => {
		mockCheckboxLabel = 'I agree: [order_button].';

		render( 'Pay' );
		render( 'Pay' );
		render( 'Buy' );

		expect( labels ).toHaveLength( 3 );
		expect( labels[ 1 ] ).toBe( labels[ 0 ] );
		expect( labels[ 2 ] ).not.toBe( labels[ 0 ] );
	} );
} );
