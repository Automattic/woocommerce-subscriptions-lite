import { useMemo } from '@wordpress/element';
import { escapeHTML } from '@wordpress/escape-html';
import { getSetting } from '@woocommerce/settings';

/**
 * The disclosure, with the agreement checkbox when it has a label, else with the agreement sentence.
 * The server prepared the texts as safe HTML.
 *
 * @param {Object}    props                  Props.
 * @param {string}    props.orderButtonLabel Plain label of the order button.
 * @param {Function=} props.disclosureRef    Ref for the disclosure.
 * @param {?Function} props.Checkbox         Component of the checkbox, which gets the `label`. Null to
 *                                           leave the checkbox out.
 * @return {Element} Terms.
 */
export function TermsAgreement( {
	orderButtonLabel,
	disclosureRef,
	Checkbox,
} ) {
	const texts = getSetting(
		'woocommerce-subscriptions-lite-terms-agreement_data'
	);
	const buttonHtml = escapeHTML( orderButtonLabel );
	const getHtml = ( id ) =>
		texts[ id ].replaceAll( '[order_button]', () => buttonHtml );

	const checkboxHtml = getHtml( 'agreement_checkbox_label' );
	// The same element for the same text: the checkbox hides its error when it gets a new one.
	const checkboxLabel = useMemo(
		() => <span dangerouslySetInnerHTML={ { __html: checkboxHtml } } />,
		[ checkboxHtml ]
	);

	return (
		<>
			<p
				ref={ disclosureRef }
				dangerouslySetInnerHTML={ { __html: getHtml( 'disclosure' ) } }
			/>
			{ checkboxHtml && Checkbox && <Checkbox label={ checkboxLabel } /> }
			{ ! checkboxHtml && (
				<p
					dangerouslySetInnerHTML={ {
						__html: getHtml( 'agreement_sentence' ),
					} }
				/>
			) }
		</>
	);
}
