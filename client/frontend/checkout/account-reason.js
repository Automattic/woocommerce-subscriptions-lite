/**
 * Tells a guest why the checkout asks for an account, in the contact section of the Checkout block.
 * The classic checkout prints the same text from PHP (AccountRequirement).
 */

import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

const NAMESPACE = 'woocommerce-subscriptions-lite';

export function AccountReason( { extensions } ) {
	const isGuest = useSelect(
		( select ) => ! select( 'wc/store/checkout' ).getCustomerId(),
		[]
	);

	if ( ! isGuest || ! extensions?.[ NAMESPACE ]?.has_subscriptions ) {
		return null;
	}

	return (
		<p className="wc-subscriptions-lite-account-reason">
			{ __(
				'You need an account to manage your subscription.',
				'woocommerce-subscriptions-lite'
			) }
		</p>
	);
}
