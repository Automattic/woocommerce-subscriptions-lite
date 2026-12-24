/**
 * TextWithReset - a text box with a "Reset to default" action.
 */

import { Button, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * @param {Object}   props                     Component props, from the settings form.
 * @param {Object}   props.data                Settings record; its `default_texts` has the default by field id.
 * @param {Object}   props.field               Field definition.
 * @param {Function} props.onChange            Called with the edited part of the record.
 * @param {boolean}  props.hideLabelFromVision Whether only screen readers get the label.
 * @return {Object} TextWithReset component.
 */
export function TextWithReset( {
	data,
	field,
	onChange,
	hideLabelFromVision,
} ) {
	const value = field.getValue( { item: data } );
	const defaultText = data.default_texts[ field.id ];
	const setText = ( text ) =>
		onChange( field.setValue( { item: data, value: text } ) );

	return (
		<div className="wc-subscriptions-lite-text-with-reset">
			<TextareaControl
				__nextHasNoMarginBottom
				label={ field.label }
				help={ field.description }
				hideLabelFromVision={ hideLabelFromVision }
				rows={ 3 }
				value={ value }
				onChange={ setText }
			/>
			<Button
				variant="link"
				aria-label={ sprintf(
					/* translators: %s: name of the text, for example "Disclosure". */
					__(
						'Reset to default: %s',
						'woocommerce-subscriptions-lite'
					),
					field.label
				) }
				disabled={ value === defaultText }
				// Keeps the keyboard focus on the button after a reset.
				accessibleWhenDisabled
				onClick={ () => setText( defaultText ) }
			>
				{ __( 'Reset to default', 'woocommerce-subscriptions-lite' ) }
			</Button>
		</div>
	);
}
