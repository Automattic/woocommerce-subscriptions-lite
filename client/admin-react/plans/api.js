import apiFetch from '@wordpress/api-fetch';
import { config } from './config';

function withQuery( path, query ) {
	const params = new URLSearchParams();
	Object.entries( query ).forEach( ( [ key, value ] ) => {
		if ( value !== undefined && value !== null && value !== '' ) {
			params.set( key, String( value ) );
		}
	} );
	const queryString = params.toString();
	return queryString ? `${ path }?${ queryString }` : path;
}

export async function fetchPlans( query ) {
	const response = await apiFetch( {
		// Use the extension slug from the config by default, but allow for overriding.
		path: withQuery( config.restBase, {
			extension_slug: config.extensionSlug,
			...query,
		} ),
		parse: false,
	} );
	const data = await response.json();

	return {
		data,
		totalItems: Number( response.headers.get( 'X-WP-Total' ) || 0 ),
		totalPages: Number( response.headers.get( 'X-WP-TotalPages' ) || 0 ),
	};
}

export function createPlan( payload ) {
	return apiFetch( {
		path: config.restBase,
		method: 'POST',
		data: { extension_slug: config.extensionSlug, ...payload },
	} );
}

export function updatePlan( id, payload ) {
	return apiFetch( {
		path: `${ config.restBase }/${ id }`,
		method: 'PATCH',
		data: { extension_slug: config.extensionSlug, ...payload },
	} );
}

/**
 * Delete a plan permanently. The engine has no trash for plans, so the request
 * is forced.
 *
 * @param {number} id Plan id.
 * @return {Promise<{deleted: boolean, previous: Object}>} The delete response.
 */
export function deletePlan( id ) {
	return apiFetch( {
		path: withQuery( `${ config.restBase }/${ id }`, {
			extension_slug: config.extensionSlug,
			force: true,
		} ),
		method: 'DELETE',
	} );
}

/**
 * Read the products a plan's delete takes off sale (a Lite route).
 *
 * @param {number} id Plan id.
 * @return {Promise<{products: Array<{id: number, name: string, edit_link: string}>, total: number}>} The first products by name and the count of all.
 */
export function fetchOffSaleProducts( id ) {
	return apiFetch( {
		path: config.offSaleProductsPath.replace( '{id}', String( id ) ),
	} );
}

/**
 * Save the Lite plan display order (a Lite route; the engine stores no order).
 *
 * @param {Array<number>} ids Plan ids in display order.
 * @return {Promise<{ids: Array<number>}>} The saved order.
 */
export function reorderPlans( ids ) {
	return apiFetch( {
		path: config.orderPath,
		method: 'POST',
		data: { ids },
	} );
}
