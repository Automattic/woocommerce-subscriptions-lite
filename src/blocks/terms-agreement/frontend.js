/**
 * The "Subscription terms" block on the storefront.
 */

import { registerCheckoutBlock } from '@woocommerce/blocks-checkout';
import { AgreementCheckbox } from './agreement-checkbox';
import metadata from './block.json';
import { TermsAgreement } from './terms-agreement';
import { useIsDisplayed } from './use-is-displayed';
import { useOrderButtonLabel } from './use-order-button-label';
import './style.scss';

/**
 * The terms, with the checkbox only while they are displayed: a shopper cannot tick a hidden one.
 *
 * It measures the disclosure, which has a width in every layout that shows it. The block's own
 * element has none with `display: contents`.
 *
 * @param {Object} props           Props.
 * @param {string} props.className Classes of the block.
 * @return {Element} Terms.
 */
function StorefrontTerms( { className } ) {
	const orderButtonLabel = useOrderButtonLabel();
	const [ setDisclosureElement, isDisplayed ] = useIsDisplayed();

	return (
		<div className={ className }>
			<TermsAgreement
				orderButtonLabel={ orderButtonLabel }
				disclosureRef={ setDisclosureElement }
				Checkbox={ isDisplayed ? AgreementCheckbox : null }
			/>
		</div>
	);
}

function Block( { className, extensions } ) {
	if ( ! extensions[ 'woocommerce-subscriptions-lite' ]?.has_subscriptions ) {
		return null;
	}

	return <StorefrontTerms className={ className } />;
}

registerCheckoutBlock( { metadata, component: Block } );
