/**
 * The "Subscription terms" block on the storefront. It sends the label of the order button it
 * shows with the order, for the record of what the shopper agreed to.
 */

import { registerCheckoutBlock } from '@woocommerce/blocks-checkout';
import { dispatch } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import metadata from './block.json';
import { TermsAgreement } from './terms-agreement';
import { useOrderButtonLabel } from './use-order-button-label';
import './style.scss';

const NAMESPACE = 'woocommerce-subscriptions-lite';

function Block( { className, extensions } ) {
	const orderButtonLabel = useOrderButtonLabel();
	const hasSubscriptions = Boolean(
		extensions[ NAMESPACE ]?.has_subscriptions
	);

	useEffect( () => {
		if ( hasSubscriptions ) {
			// Merged into the namespace's data: the checkout script sets its own keys there.
			dispatch( 'wc/store/checkout' ).setExtensionData( NAMESPACE, {
				order_button_label: orderButtonLabel,
			} );
		}
	}, [ hasSubscriptions, orderButtonLabel ] );

	if ( ! hasSubscriptions ) {
		return null;
	}

	return (
		<div className={ className }>
			<TermsAgreement orderButtonLabel={ orderButtonLabel } />
		</div>
	);
}

registerCheckoutBlock( { metadata, component: Block } );
