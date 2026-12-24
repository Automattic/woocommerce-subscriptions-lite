/**
 * The parts of the settings page's fields that PHP cannot describe, by field id.
 */

import { PlanManager } from '../plans/components/plan-manager';
import { RenewalGatewayNotice } from './renewal-gateway-notice';

export const fieldParts = {
	renewal_gateway_notice: {
		isVisible: ( settings ) => !! settings.renewal_gateway_notice,
		render: RenewalGatewayNotice,
	},
	// Saves plans itself: it never reports a change to the page's form.
	plans: { Edit: PlanManager },
};
