/**
 * Only a guest with a subscription in the cart is told why an account is needed.
 */

// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { AccountReason } from '../account-reason';

global.IS_REACT_ACT_ENVIRONMENT = true;

let mockCustomerId = 0;

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( callback ) =>
		callback( () => ( { getCustomerId: () => mockCustomerId } ) ),
} ) );

const TEXT = 'You need an account to manage your subscription.';

it.each( [
	[ 'a guest with a subscription', 0, true, TEXT ],
	[ 'a guest without one', 0, false, '' ],
	[ 'a customer with a subscription', 5, true, '' ],
] )( 'shows %s the right text', ( _, customerId, hasSubscriptions, text ) => {
	mockCustomerId = customerId;
	const container = document.createElement( 'div' );
	const root = createRoot( container );
	act( () =>
		root.render(
			<AccountReason
				extensions={ {
					'woocommerce-subscriptions-lite': {
						has_subscriptions: hasSubscriptions,
					},
				} }
			/>
		)
	);

	expect( container.textContent ).toBe( text );
	act( () => root.unmount() );
} );
