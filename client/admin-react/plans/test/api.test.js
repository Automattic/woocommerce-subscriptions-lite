/**
 * Plans REST client tests.
 */

import apiFetch from '@wordpress/api-fetch';
import { deletePlan, fetchOffSaleProducts, reorderPlans } from '../api';
import { config } from '../config';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'reorderPlans', () => {
	it( 'posts the ids to the Lite order route', async () => {
		apiFetch.mockResolvedValueOnce( { ids: [ 2, 1 ] } );

		await expect( reorderPlans( [ 2, 1 ] ) ).resolves.toEqual( {
			ids: [ 2, 1 ],
		} );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: config.orderPath,
			method: 'POST',
			data: { ids: [ 2, 1 ] },
		} );
		expect( config.orderPath ).toBe(
			'/wc/v3/subscriptions-lite/plans/reorder'
		);
	} );
} );

describe( 'deletePlan', () => {
	it( 'force-deletes the plan on the engine plan route', async () => {
		apiFetch.mockResolvedValueOnce( { deleted: true } );

		await expect( deletePlan( 7 ) ).resolves.toEqual( { deleted: true } );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wc/v3/subscriptions-engine/plans/7?extension_slug=woocommerce-subscriptions-lite&force=true',
			method: 'DELETE',
		} );
	} );
} );

describe( 'fetchOffSaleProducts', () => {
	it( 'reads the Lite off-sale products route of the plan', async () => {
		const response = {
			products: [ { id: 3, name: 'Coffee', edit_link: '/edit/3' } ],
			total: 1,
		};
		apiFetch.mockResolvedValueOnce( response );

		await expect( fetchOffSaleProducts( 7 ) ).resolves.toEqual( response );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wc/v3/subscriptions-lite/plans/7/off-sale-products',
		} );
	} );
} );
