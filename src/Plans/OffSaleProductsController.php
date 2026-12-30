<?php
/**
 * OffSaleProductsController - REST route that lists the products a plan's delete
 * takes off sale.
 *
 * `GET wc/v3/subscriptions-lite/plans/{id}/off-sale-products` answers
 * `{ products: [ { id, name, edit_link } ], total }` for the plan delete
 * confirmation: `products` holds the first few by name, `total` counts them all
 * ({@see ProductPlanResolver::get_off_sale_product_ids()}). An unknown or foreign
 * plan id answers no products; plans that cannot be read answer a 500.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite\Plans
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite\Plans;

use Automattic\WooCommerce\SubscriptionsLite\Package;
use RuntimeException;
use WC_Product;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lite off-sale products REST route.
 */
final class OffSaleProductsController {

	public const REST_NAMESPACE = 'wc/v3/subscriptions-lite';

	public const ROUTE = '/plans/{id}/off-sale-products';

	public const LISTED_PRODUCTS = 5;

	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hook the route registration. Called from the bootstrap on every request
	 * (REST requests are not admin requests).
	 */
	public static function register(): void {
		add_action( 'rest_api_init', [ new self(), 'register_routes' ] );
	}

	/**
	 * Register the off-sale products route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			str_replace( '{id}', '(?P<id>[\d]+)', self::ROUTE ),
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_off_sale_products' ],
				'permission_callback' => static function (): bool {
					return current_user_can( self::CAPABILITY );
				},
				'args'                => [
					'id' => [
						'description' => __( 'Plan id.', 'woocommerce-subscriptions-lite' ),
						'type'        => 'integer',
						'minimum'     => 1,
					],
				],
			]
		);
	}

	/**
	 * List the products the plan's delete takes off sale.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_off_sale_products( WP_REST_Request $request ) {
		try {
			$product_ids = ( new ProductPlanResolver() )->get_off_sale_product_ids( (int) $request->get_param( 'id' ) );
		} catch ( RuntimeException $e ) {
			wc_get_logger()->error( 'OffSaleProductsController: failed to read the plans: ' . $e->getMessage(), [ 'source' => Package::EXTENSION_SLUG ] );
			return new WP_Error( 'woocommerce_subscriptions_lite_plans_read_failed', __( 'The plans could not be read.', 'woocommerce-subscriptions-lite' ), [ 'status' => 500 ] );
		}

		$listed = [];
		if ( [] !== $product_ids ) {
			$products = wc_get_products(
				[
					'include' => $product_ids,
					'status'  => 'publish',
					'orderby' => 'title',
					'order'   => 'ASC',
					'limit'   => self::LISTED_PRODUCTS,
				]
			);
			foreach ( is_array( $products ) ? $products : [] as $product ) {
				if ( ! $product instanceof WC_Product ) {
					continue;
				}
				$listed[] = [
					'id'        => $product->get_id(),
					'name'      => $product->get_name(),
					'edit_link' => (string) get_edit_post_link( $product->get_id(), 'raw' ),
				];
			}
		}

		return new WP_REST_Response(
			[
				'products' => $listed,
				'total'    => count( $product_ids ),
			],
			200
		);
	}
}
