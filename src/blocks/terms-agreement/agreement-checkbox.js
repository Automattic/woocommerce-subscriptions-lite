import { useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { checkoutStore } from '@woocommerce/block-data';
import { ValidatedCheckboxControl } from '@woocommerce/blocks-components';
import { useIsDisplayed } from './use-is-displayed';

const REQUEST_NAMESPACE = 'woocommerce-subscriptions-lite-terms-agreement';

// Not inline: the control validates again, and hides its error, when it gets a new function.
const getRequiredMessage = () =>
	__(
		'Please agree to the recurring charges to place your order.',
		'woocommerce-subscriptions-lite'
	);

/**
 * The checkbox, with its tick and the data it adds to the checkout request. Both go when it goes.
 *
 * @param {Object}  props       Props.
 * @param {Element} props.label Label.
 * @return {Element} Checkbox.
 */
function DisplayedCheckbox( { label } ) {
	const [ isChecked, setIsChecked ] = useState( false );
	const { setExtensionData } = useDispatch( checkoutStore );

	useEffect( () => {
		setExtensionData( REQUEST_NAMESPACE, { checkbox_checked: isChecked } );
	}, [ isChecked, setExtensionData ] );

	// A value left behind would refuse an order from a page without the checkbox. `true` replaces the data.
	useEffect(
		() => () => {
			setExtensionData( REQUEST_NAMESPACE, {}, true );
		},
		[ setExtensionData ]
	);

	return (
		<ValidatedCheckboxControl
			id="woocommerce_subscriptions_lite_agreement_checkbox"
			label={ label }
			checked={ isChecked }
			onChange={ setIsChecked }
			required
			customValidityMessage={ getRequiredMessage }
		/>
	);
}

/**
 * The agreement checkbox of the storefront. It is required only while the block is displayed: the
 * wrapper is always there, so that it can be measured.
 *
 * @param {Object}  props       Props.
 * @param {Element} props.label Label. A new element validates the checkbox again and hides its error.
 * @return {Element} Wrapper with the checkbox.
 */
export function AgreementCheckbox( { label } ) {
	const [ setElement, isDisplayed ] = useIsDisplayed();

	return (
		<div
			ref={ setElement }
			className="wc-subscriptions-lite-agreement-checkbox"
		>
			{ isDisplayed && <DisplayedCheckbox label={ label } /> }
		</div>
	);
}
