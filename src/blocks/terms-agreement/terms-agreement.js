import { escapeHTML } from '@wordpress/escape-html';
import { getSetting } from '@woocommerce/settings';

/**
 * The disclosure and the agreement sentence, as the server prepared them (safe HTML).
 *
 * @param {Object} props                  Props.
 * @param {string} props.orderButtonLabel Plain label of the order button.
 * @return {Element[]} One paragraph per text.
 */
export function TermsAgreement( { orderButtonLabel } ) {
	const texts = getSetting(
		'woocommerce-subscriptions-lite-terms-agreement_data'
	);
	const label = escapeHTML( orderButtonLabel );

	return [ 'disclosure', 'agreement_sentence' ].map( ( id ) => (
		<p
			key={ id }
			dangerouslySetInnerHTML={ {
				__html: texts[ id ].replaceAll( '[order_button]', () => label ),
			} }
		/>
	) );
}
