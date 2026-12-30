/**
 * The parts of the settings page's fields that PHP cannot describe, by field id.
 */

import { PlanManager } from '../plans/components/plan-manager';
import { RenewalGatewayNotice } from './renewal-gateway-notice';
import { TextWithReset } from './text-with-reset';

export const fieldParts = {
	renewal_gateway_notice: {
		isVisible: ( settings ) => !! settings.renewal_gateway_notice,
		render: RenewalGatewayNotice,
	},
	// Saves plans itself: it never reports a change to the page's form.
	plans: { Edit: PlanManager },
	cancellation_instructions: { Edit: TextWithReset },
	disclosure: { Edit: TextWithReset },
	// The one in use, by the toggle as edited, before it is saved.
	agreement_sentence: {
		Edit: TextWithReset,
		isVisible: ( settings ) => ! settings.agreement_checkbox,
	},
	agreement_checkbox_label: {
		Edit: TextWithReset,
		isVisible: ( settings ) => settings.agreement_checkbox,
	},
	renewal_line: { Edit: TextWithReset },
};
