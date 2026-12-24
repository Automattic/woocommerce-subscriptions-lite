/**
 * TextWithReset tests.
 *
 * Asserts the box edits the field, and that the reset action puts the default in the box, names
 * its text, and is off while the box holds the default.
 */

// React.act is test-only and not re-exported by @wordpress/element; react
// itself is provided by the @wordpress/scripts jest environment.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot, useState } from '@wordpress/element';
import { fieldParts } from '../field-parts';
import { TextWithReset } from '../text-with-reset';

// React 18 requires an explicit opt-in for act() outside react-test-renderer.
global.IS_REACT_ACT_ENVIRONMENT = true;

jest.mock( '../../plans/components/plan-manager', () => ( {
	PlanManager: () => null,
} ) );

// As DataForm normalizes a field that PHP declares.
const field = {
	id: 'disclosure',
	label: 'Disclosure',
	description: 'Placeholders: [my_account].',
	getValue: ( { item } ) => item.disclosure,
	setValue: ( { value } ) => ( { disclosure: value } ),
};

describe( 'TextWithReset', () => {
	let container;
	let root;
	let record;

	function Form( { disclosure } ) {
		const [ data, setData ] = useState( {
			disclosure,
			default_texts: { disclosure: 'It renews.' },
		} );
		record = data;

		return (
			<TextWithReset
				data={ data }
				field={ field }
				onChange={ ( edits ) => setData( { ...data, ...edits } ) }
			/>
		);
	}

	const render = ( disclosure ) => {
		act( () => root.render( <Form disclosure={ disclosure } /> ) );
		return {
			box: container.querySelector( 'textarea' ),
			reset: container.querySelector( 'button' ),
		};
	};

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.append( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	it( 'is the editor of every text', () => {
		[
			'cancellation_instructions',
			'disclosure',
			'agreement_sentence',
		].forEach( ( id ) =>
			expect( fieldParts[ id ].Edit ).toBe( TextWithReset )
		);
	} );

	it( 'shows the default as editable text, with nothing to reset', () => {
		const { box, reset } = render( 'It renews.' );

		expect( box.value ).toBe( 'It renews.' );
		expect( container.querySelector( 'label' ).htmlFor ).toBe( box.id );
		expect( container.textContent ).toContain( field.description );
		expect( reset.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
	} );

	it( 'reports an edit', () => {
		const { box, reset } = render( 'It renews.' );

		act( () => {
			// React tracks the value through the element's own setter.
			Object.getOwnPropertyDescriptor(
				window.HTMLTextAreaElement.prototype,
				'value'
			).set.call( box, 'It renews monthly.' );
			box.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
		} );

		expect( record.disclosure ).toBe( 'It renews monthly.' );
		expect( reset.getAttribute( 'aria-disabled' ) ).not.toBe( 'true' );
	} );

	it( 'puts the default back and keeps the focus on the action', () => {
		const { box, reset } = render( 'Edited' );
		expect( reset.getAttribute( 'aria-label' ) ).toBe(
			'Reset to default: Disclosure'
		);

		reset.focus();
		act( () => reset.click() );

		expect( box.value ).toBe( 'It renews.' );
		expect( record.disclosure ).toBe( 'It renews.' );
		expect( document.activeElement ).toBe( reset );
	} );
} );
