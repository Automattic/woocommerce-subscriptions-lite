/**
 * RenewalGatewayNotice - warns that no enabled payment method can renew subscriptions.
 */

import { Notice } from '@wordpress/components';
import { RawHTML } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * @param {Object} props      Component props.
 * @param {Object} props.item Settings record; its `renewal_gateway_notice` is HTML escaped by the server.
 * @return {Object} RenewalGatewayNotice component.
 */
export function RenewalGatewayNotice( { item } ) {
	const message = item.renewal_gateway_notice;

	return (
		<Notice
			status="warning"
			isDismissible={ false }
			// Notice announces HTML without its tags, but with its entities as they are.
			spokenMessage={ decodeEntities( message ) }
		>
			<RawHTML>{ message }</RawHTML>
		</Notice>
	);
}
