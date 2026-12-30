/**
 * The "Subscription terms" block on the storefront, and the merchant's text on the order button.
 */

import {
	registerCheckoutBlock,
	registerCheckoutFilters,
} from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';
import { AgreementCheckbox } from './agreement-checkbox';
import metadata from './block.json';
import { TermsAgreement } from './terms-agreement';
import { useIsDisplayed } from './use-is-displayed';
import { useOrderButtonLabel } from './use-order-button-label';
import './style.scss';

/**
 * The terms, with the checkbox only while they are displayed: a shopper cannot tick a hidden one.
 *
 * It measures the disclosure, because the block's own element has no width with `display: contents`.
 * A disclosure that a theme styles as `inline` or `contents` has none either, and then shows without
 * the checkbox.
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
registerCheckoutFilters( 'woocommerce-subscriptions-lite-terms-agreement', {
	// The server leaves the text empty when the cart has no subscription.
	placeOrderButtonLabel: ( label ) =>
		getSetting( 'woocommerce-subscriptions-lite-terms-agreement_data' )
			.order_button_text || label,
} );
