<?php
/**
 * REST: coupons (admin).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Catalog\ProductRepository;
use ZestCart\Coupons\CouponRepository;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET/POST /coupons, GET/PUT/DELETE /coupons/{id}
 */
final class CouponsController {

	/**
	 * Coupons.
	 *
	 * @var CouponRepository
	 */
	private CouponRepository $coupons;

	/**
	 * Products (names for the include/exclude lists).
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * Constructor.
	 *
	 * @param CouponRepository  $coupons  Coupons.
	 * @param ProductRepository $products Products.
	 */
	public function __construct( CouponRepository $coupons, ProductRepository $products ) {
		$this->coupons  = $coupons;
		$this->products = $products;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/coupons',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $can,
					'args'                => array(
						'search'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/coupons/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => $can,
				),
			)
		);
	}

	/**
	 * List.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$result   = $this->coupons->list( $request->get_params() );
		$response = new WP_REST_Response( array_map( array( $this, 'shape' ), $result['items'] ) );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, (int) $request['per_page'] ) ) ) );
		return $response;
	}

	/**
	 * One coupon, with product names for its lists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ) {
		$coupon = $this->coupons->find( (int) $request['id'] );
		if ( ! $coupon ) {
			return new WP_Error( 'zestcart_not_found', __( 'Coupon not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $this->shape( $coupon, true ) );
	}

	/**
	 * Create.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		$coupon = $this->coupons->save( (array) $request->get_json_params() );
		if ( is_wp_error( $coupon ) ) {
			return $coupon;
		}

		/**
		 * Fires after a coupon is created or updated in the admin.
		 *
		 * @param array $coupon Coupon.
		 */
		do_action( 'zestcart_coupon_saved', $coupon );
		return new WP_REST_Response( $this->shape( $coupon, true ), 201 );
	}

	/**
	 * Update.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $this->coupons->find( $id ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Coupon not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$coupon = $this->coupons->save( (array) $request->get_json_params(), $id );
		if ( is_wp_error( $coupon ) ) {
			return $coupon;
		}
		/** This action is documented in includes/Rest/CouponsController.php */
		do_action( 'zestcart_coupon_saved', $coupon );
		return new WP_REST_Response( $this->shape( $coupon, true ) );
	}

	/**
	 * Delete.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function destroy( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $this->coupons->find( $id ) || ! $this->coupons->delete( $id ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Coupon not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	/**
	 * API shape: percent amounts as a percentage (12.5), others in minor units.
	 *
	 * @param array<string, mixed> $c       Coupon.
	 * @param bool                 $details Include product names.
	 * @return array<string, mixed>
	 */
	public function shape( array $c, bool $details = false ): array {
		if ( 'percent' === $c['type'] ) {
			$c['amount'] = $c['amount'] / 100;
		}
		if ( $details ) {
			$names                  = function ( array $ids ): array {
				$out = array();
				foreach ( $ids as $id ) {
					$p     = $this->products->find( (int) $id );
					$out[] = array(
						'id'   => (int) $id,
						'name' => $p ? (string) $p['name'] : sprintf( '#%d', $id ),
					);
				}
				return $out;
			};
			$c['products']          = $names( $c['product_ids'] );
			$c['excluded_products'] = $names( $c['excluded_product_ids'] );
		}
		return $c;
	}
}
