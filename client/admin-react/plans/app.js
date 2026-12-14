/**
 * PlansApp - thin shell mounting the plan manager.
 *
 * The create/edit experience lives in ./components/plan-manager and its
 * registry-driven form/table. This component exists only as the mount target
 * loaded by the settings page.
 */

import { PlanManager } from './components/plan-manager';

export default function PlansApp() {
	return <PlanManager />;
}
