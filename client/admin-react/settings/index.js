/**
 * Lite's page on WooCommerce's Modernized Settings screen.
 */

import { dispatch } from '@wordpress/data';
import { fieldParts } from './field-parts';

/**
 * Add the page's entity, which the screen looks up before it renders the page,
 * and hand the field parts to the fields module (./fields-module.js).
 *
 * PHP prints the entity (src/Admin/SettingsPage.php).
 */
export function registerSettingsPage() {
	const settings = window.wcSubscriptionsLiteSettings;
	if ( ! settings ) {
		return;
	}

	settings.fieldParts = fieldParts;

	const { entity } = settings;
	dispatch( 'core' ).addEntities( [
		{ ...entity, key: 'id', getTitle: () => entity.label },
	] );
}
