/**
 * The "Subscription terms" block on the storefront.
 */

import { registerCheckoutBlock } from '@woocommerce/blocks-checkout';
import { AgreementCheckbox } from './agreement-checkbox';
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
			<TermsAgreement
				orderButtonLabel={ orderButtonLabel }
				Checkbox={ AgreementCheckbox }
			/>
		</div>
	);
}

registerCheckoutBlock( { metadata, component: Block } );
