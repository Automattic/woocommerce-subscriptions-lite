/**
 * The "Subscription terms" block on the storefront, and the merchant's text on the order button.
 */

import {
	registerCheckoutBlock,
	registerCheckoutFilters,
} from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';
import metadata from './block.json';
import { TermsAgreement } from './terms-agreement';
import { useOrderButtonLabel } from './use-order-button-label';
import './style.scss';

function Block( { className, extensions } ) {
	const orderButtonLabel = useOrderButtonLabel();

	if ( ! extensions[ 'woocommerce-subscriptions-lite' ]?.has_subscriptions ) {
		return null;
	}

	return (
		<div className={ className }>
			<TermsAgreement orderButtonLabel={ orderButtonLabel } />
		</div>
	);
}

registerCheckoutBlock( { metadata, component: Block } );
registerCheckoutFilters( 'woocommerce-subscriptions-lite-terms-agreement', {
	// The server leaves the text empty when the cart has no subscription.
	placeOrderButtonLabel: ( label ) =>
		getSetting( 'woocommerce-subscriptions-lite-terms-agreement_data' )
			.order_button_text || label,
} );
