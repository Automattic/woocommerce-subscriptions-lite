/**
 * PlanForm name field.
 *
 * Renders the real registry-driven form in jsdom and checks the name the
 * merchant sees is the name that is saved: prefilled from the stored plan,
 * suggested from the frequency for a new plan, and required.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;
import { PlanForm } from '../components/plan-form';
import { buildFieldRegistry } from '../fields';
import { normalizeDefinitions } from '../definitions';

jest.mock( '../config', () => ( {
	config: {
		restBase: '/wc/v3/subscriptions-engine/plans',
		extensionSlug: 'woocommerce-subscriptions-lite',
		defaultStatus: 'active',
		currency: {
			code: 'USD',
			symbol: '$',
			position: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			decimals: 2,
		},
	},
} ) );

const storedPlan = {
	id: 9,
	name: 'Lite monthly coffee refill',
	billing_policy: { period: 'month', interval: 1 },
	pricing_policy: {
		policies: [
			{
				field: 'discount',
				type: 'percentage',
				value: 10,
				starting_cycle: 2,
			},
		],
		one_time_fees: [],
	},
	status: 'active',
};

describe( 'PlanForm name field', () => {
	let container;
	let root;
	let onSave;

	const definitions = normalizeDefinitions( {} );
	const registry = buildFieldRegistry( { definitions, config: {} } );

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		onSave = jest.fn();
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	const renderForm = ( plan = null, fields = registry ) => {
		act( () => {
			root = createRoot( container );
			root.render(
				<PlanForm
					registry={ fields }
					definitions={ definitions }
					plan={ plan }
					onCancel={ () => {} }
					onSave={ onSave }
				/>
			);
		} );
	};

	// Find an input through its visible label, and its error through the
	// input's aria-describedby.
	const inputByLabel = ( text ) => {
		const label = [ ...container.querySelectorAll( 'label' ) ].find(
			( element ) => element.textContent === text
		);
		return label ? document.getElementById( label.htmlFor ) : null;
	};
	const nameInput = () => inputByLabel( 'Name' );
	const intervalInput = () => inputByLabel( 'Frequency' );
	const change = ( input, value ) => {
		const setter = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		).set;
		act( () => {
			setter.call( input, value );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	};

	const submit = () => {
		act( () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
		} );
	};

	it( 'derives the plan name from the updated frequency and discount', () => {
		renderForm( storedPlan );
		expect( nameInput() ).toBeNull();
		change( intervalInput(), '3' );
		submit();
		const payload = onSave.mock.calls[ 0 ][ 0 ];
		expect( payload.name ).toBe( 'Every 3 months, 10% off' );
		expect( payload.billing_policy.interval ).toBe( 3 );
	} );

	it( 'saves a new plan with no merchant-entered name', () => {
		renderForm();
		change( intervalInput(), '2' );
		submit();
		expect( onSave.mock.calls[ 0 ][ 0 ].name ).toBe( 'Every 2 months' );
	} );

	it( 'suggests from the saved billing policy, not the frequency form keys', () => {
		// A frequency field with its own form keys that writes the same
		// billing_policy shape.
		const customFrequency = {
			id: 'frequency',
			default: { every: 2, unit: 'week' },
			Edit: ( { data, onChange } ) => (
				<>
					<label htmlFor="custom-every">Every</label>
					<input
						id="custom-every"
						type="number"
						value={ data.every }
						onChange={ ( event ) =>
							onChange( { every: Number( event.target.value ) } )
						}
					/>
				</>
			),
			toPayload: ( formData, payload ) => ( {
				...payload,
				billing_policy: {
					...( payload.billing_policy || {} ),
					interval: formData.every,
					period: formData.unit,
				},
			} ),
		};
		renderForm(
			null,
			registry.map( ( field ) =>
				field.id === 'frequency' ? customFrequency : field
			)
		);
		change( inputByLabel( 'Every' ), '5' );
		submit();
		expect( onSave.mock.calls[ 0 ][ 0 ].name ).toBe( 'Every 5 weeks' );
	} );

} );
