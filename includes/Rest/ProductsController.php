<?php
/**
 * REST: products.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Catalog\Downloads;
use ZestCart\Catalog\ProductRepository;
use ZestCart\Catalog\ProductValidator;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * /zestcart/v1/products and /zestcart/v1/products/{id}
 *
 * Writes take the full product (including the full variant list); variants
 * missing from the payload are removed.
 */
final class ProductsController {

	/**
	 * Storage.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * Constructor.
	 *
	 * @param ProductRepository $products Storage.
	 */
	public function __construct( ProductRepository $products ) {
		$this->products = $products;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );

		register_rest_route(
			SettingsController::NAMESPACE,
			'/products/files',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_file' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/products',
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
						'status'   => array(
							'type'    => 'string',
							'enum'    => array_merge( array( 'any' ), ProductValidator::STATUSES ),
							'default' => 'any',
						),
						'type'     => array(
							'type' => 'string',
							'enum' => ProductValidator::TYPES,
						),
						'category' => array(
							'description' => 'Category ID or slug; includes its subcategories.',
							'type'        => 'string',
							'default'     => '',
						),
						'tag'      => array(
							'description' => 'Tag ID or slug.',
							'type'        => 'string',
							'default'     => '',
						),
						'brand'    => array(
							'description' => 'Brand ID or slug.',
							'type'        => 'string',
							'default'     => '',
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'orderby'  => array(
							'type'    => 'string',
							'enum'    => array( 'created_at', 'updated_at', 'name', 'price', 'stock' ),
							'default' => 'created_at',
						),
						'order'    => array(
							'type'    => 'string',
							'enum'    => array( 'asc', 'desc' ),
							'default' => 'desc',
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
			'/products/(?P<id>\d+)',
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
	 * GET /products — paged list with X-WP-Total / X-WP-TotalPages headers.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->products->list( $request->get_params() );
		$per    = (int) $request['per_page'];

		$response = new WP_REST_Response(
			array(
				'items'  => $result['items'],
				'counts' => $result['counts'],
			)
		);
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, $per ) ) ) );
		return $response;
	}

	/**
	 * GET /products/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ) {
		$product = $this->products->find( (int) $request['id'] );
		if ( ! $product ) {
			return $this->not_found();
		}
		$product['panels'] = zestcart()->panels->render( 'product.sidebar', $product );
		/**
		 * Filters a product as the admin REST API returns it.
		 *
		 * @param array           $product Product.
		 * @param WP_REST_Request $request Request.
		 */
		return new WP_REST_Response( apply_filters( 'zestcart_rest_product', $product, $request ) );
	}

	/**
	 * POST /products.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		return $this->write( $request, null );
	}

	/**
	 * PUT/PATCH /products/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $this->products->find( $id ) ) {
			return $this->not_found();
		}
		return $this->write( $request, $id );
	}

	/**
	 * DELETE /products/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function destroy( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $this->products->find( $id ) ) {
			return $this->not_found();
		}
		$this->products->delete( $id );
		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * Validates and saves, returning the stored product.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int|null        $id      Product to update.
	 * @return WP_REST_Response|WP_Error
	 */
	private function write( WP_REST_Request $request, ?int $id ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send the product as a JSON object.', 'zestcart' ), array( 'status' => 400 ) );
		}

		$clean = ( new ProductValidator() )->validate( $body );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$saved = $this->products->save( $clean, $id );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return new WP_REST_Response( $this->products->find( $saved ), null === $id ? 201 : 200 );
	}

	/**
	 * 404 error.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'zestcart_not_found', __( 'Product not found.', 'zestcart' ), array( 'status' => 404 ) );
	}

	/**
	 * Uploads a file for a digital product (multipart field "file"). It's attached by
	 * saving the product with the returned id in downloads.files.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function upload_file( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'zestcart_upload_failed', __( 'Choose a file to upload.', 'zestcart' ), array( 'status' => 400 ) );
		}
		$stored = Downloads::store_upload( $files['file'] );
		return is_wp_error( $stored ) ? $stored : new WP_REST_Response( $stored, 201 );
	}
}
