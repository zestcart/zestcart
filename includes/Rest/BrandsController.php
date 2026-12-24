<?php
/**
 * Admin REST API for product brands: /zestcart/v1/brands.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Catalog\BrandRepository;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Brand routes. Store managers only.
 */
final class BrandsController {

	/**
	 * Brands.
	 *
	 * @var BrandRepository
	 */
	private BrandRepository $brands;

	/**
	 * Constructor.
	 *
	 * @param BrandRepository $brands Brands.
	 */
	public function __construct( BrandRepository $brands ) {
		$this->brands = $brands;
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/brands',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => new WP_REST_Response( $this->with_urls( $this->brands->all_with_counts() ) ),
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
			'/brands/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$brand = $this->brands->find( (int) $r['id'] );
						return $brand ? new WP_REST_Response( $this->with_urls( array( $brand ) )[0] ) : $this->not_found();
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
						if ( ! $this->brands->find( $id ) ) {
							return $this->not_found();
						}
						$this->brands->delete( $id );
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
	 * Creates or updates, returning the stored brand.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int|null        $id      Brand to update.
	 * @return WP_REST_Response|WP_Error
	 */
	private function write( WP_REST_Request $request, ?int $id ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send the brand as a JSON object.', 'zestcart' ), array( 'status' => 400 ) );
		}
		if ( null !== $id ) {
			$current = $this->brands->find( $id );
			if ( ! $current ) {
				return $this->not_found();
			}
			// A partial update keeps the fields it leaves out.
			$body += array_intersect_key( $current, array_flip( array( 'name', 'slug', 'description', 'image_id' ) ) );
		}
		$saved = $this->brands->save( $body, $id );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return new WP_REST_Response( $this->with_urls( array( $this->brands->find( $saved ) ) )[0], null === $id ? 201 : 200 );
	}

	/**
	 * Adds each brand's store link and logo.
	 *
	 * @param array<int, array<string, mixed>> $brands Brands.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_urls( array $brands ): array {
		return array_map(
			static function ( $t ) {
				$t['url']   = \ZestCart\Frontend\Storefront::brand_url( (string) $t['slug'] );
				$t['links'] = \ZestCart\Admin\Admin::row_links( 'brand', $t );
				$t['image'] = $t['image'] ?? BrandRepository::image( $t['image_id'] );
				return $t;
			},
			$brands
		);
	}

	/**
	 * 404 error.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'zestcart_not_found', __( 'Brand not found.', 'zestcart' ), array( 'status' => 404 ) );
	}
}
