<?php
/**
 * Admin REST API for product categories: /zestcart/v1/categories.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Catalog\CategoryRepository;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Category routes. Store managers only.
 */
final class CategoriesController {

	/**
	 * Categories.
	 *
	 * @var CategoryRepository
	 */
	private CategoryRepository $categories;

	/**
	 * Constructor.
	 *
	 * @param CategoryRepository $categories Categories.
	 */
	public function __construct( CategoryRepository $categories ) {
		$this->categories = $categories;
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/categories',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => new WP_REST_Response( $this->with_urls( $this->categories->all_with_counts() ) ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->write( $r, null ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/categories/order',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'reorder' ),
				'permission_callback' => $can,
				'args'                => array(
					'items' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'id'        => array( 'type' => 'integer' ),
								'parent_id' => array( 'type' => 'integer' ),
								'position'  => array( 'type' => 'integer' ),
							),
						),
					),
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/categories/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$cat = $this->categories->find( (int) $r['id'] );
						return $cat ? new WP_REST_Response( $cat ) : $this->not_found();
					},
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->write( $r, (int) $r['id'] ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$id = (int) $r['id'];
						if ( ! $this->categories->find( $id ) ) {
							return $this->not_found();
						}
						$this->categories->delete( $id );
						return new WP_REST_Response(
							array(
								'deleted' => true,
								'id'      => $id,
							)
						);
					},
					'permission_callback' => $can,
				),
			)
		);
	}

	/**
	 * Creates or updates, returning the stored category.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int|null        $id      Category to update.
	 * @return WP_REST_Response|WP_Error
	 */
	private function write( WP_REST_Request $request, ?int $id ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send the category as a JSON object.', 'zestcart' ), array( 'status' => 400 ) );
		}
		if ( null !== $id && ! $this->categories->find( $id ) ) {
			return $this->not_found();
		}
		// A partial update keeps the fields it leaves out.
		if ( null !== $id ) {
			$body += array_intersect_key( (array) $this->categories->find( $id ), array_flip( array( 'name', 'slug', 'parent_id', 'description', 'image_id' ) ) );
		}
		$saved = $this->categories->save( $body, $id );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return new WP_REST_Response( $this->categories->find( $saved ), null === $id ? 201 : 200 );
	}

	/**
	 * PUT /categories/order — saves a drag-and-drop arrangement.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reorder( WP_REST_Request $request ) {
		$done = $this->categories->reorder( (array) $request['items'] );
		return is_wp_error( $done ) ? $done : new WP_REST_Response( $this->with_urls( $this->categories->all_with_counts() ) );
	}

	/**
	 * Adds each category's store link.
	 *
	 * @param array<int, array<string, mixed>> $categories Categories.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_urls( array $categories ): array {
		return array_map(
			static function ( $c ) {
				$c['url']   = \ZestCart\Frontend\Storefront::category_url( (string) $c['slug'] );
				$c['links'] = \ZestCart\Admin\Admin::row_links( 'category', $c );
				return $c;
			},
			$categories
		);
	}

	/**
	 * 404 error.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'zestcart_not_found', __( 'Category not found.', 'zestcart' ), array( 'status' => 404 ) );
	}
}
