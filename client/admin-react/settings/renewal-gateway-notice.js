/**
 * RenewalGatewayNotice - warns that no enabled payment method can renew subscriptions.
 */

import { Notice } from '@wordpress/components';
import { RawHTML } from '@wordpress/element';

/**
 * @param {Object} props      Component props.
 * @param {Object} props.item Settings record; its `renewal_gateway_notice` is HTML escaped by the server.
 * @return {Object} RenewalGatewayNotice component.
 */
export function RenewalGatewayNotice( { item } ) {
	return (
		<Notice status="warning" isDismissible={ false }>
			<RawHTML>{ item.renewal_gateway_notice }</RawHTML>
		</Notice>
	);
}
