<?php
/**
 * Admin REST API for product tags: /zestcart/v1/tags.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Catalog\TagRepository;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Tag routes. Store managers only.
 */
final class TagsController {

	/**
	 * Tags.
	 *
	 * @var TagRepository
	 */
	private TagRepository $tags;

	/**
	 * Constructor.
	 *
	 * @param TagRepository $tags Tags.
	 */
	public function __construct( TagRepository $tags ) {
		$this->tags = $tags;
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/tags',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => new WP_REST_Response( $this->with_urls( $this->tags->all_with_counts() ) ),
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
			'/tags/merge',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'merge' ),
				'permission_callback' => $can,
				'args'                => array(
					'from' => array(
						'description' => 'Tag IDs to merge away.',
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'required'    => true,
					),
					'into' => array(
						'description' => 'Tag ID that keeps their products.',
						'type'        => 'integer',
						'required'    => true,
					),
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/tags/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$tag = $this->tags->find( (int) $r['id'] );
						return $tag ? new WP_REST_Response( $tag ) : $this->not_found();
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
						if ( ! $this->tags->find( $id ) ) {
							return $this->not_found();
						}
						$this->tags->delete( $id );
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
	 * Creates or updates, returning the stored tag.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int|null        $id      Tag to update.
	 * @return WP_REST_Response|WP_Error
	 */
	private function write( WP_REST_Request $request, ?int $id ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send the tag as a JSON object.', 'zestcart' ), array( 'status' => 400 ) );
		}
		if ( null !== $id ) {
			$current = $this->tags->find( $id );
			if ( ! $current ) {
				return $this->not_found();
			}
			// A partial update keeps the fields it leaves out.
			$body += array_intersect_key( $current, array_flip( array( 'name', 'slug', 'description' ) ) );
		}
		$saved = $this->tags->save( $body, $id );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return new WP_REST_Response( $this->tags->find( $saved ), null === $id ? 201 : 200 );
	}

	/**
	 * POST /tags/merge — moves the products of `from` onto `into` and deletes `from`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function merge( WP_REST_Request $request ) {
		$done = $this->tags->merge( (array) $request['from'], (int) $request['into'] );
		return is_wp_error( $done ) ? $done : new WP_REST_Response( $this->with_urls( $this->tags->all_with_counts() ) );
	}

	/**
	 * Adds each tag's store link.
	 *
	 * @param array<int, array<string, mixed>> $tags Tags.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_urls( array $tags ): array {
		return array_map(
			static function ( $t ) {
				$t['url']   = \ZestCart\Frontend\Storefront::tag_url( (string) $t['slug'] );
				$t['links'] = \ZestCart\Admin\Admin::row_links( 'tag', $t );
				return $t;
			},
			$tags
		);
	}

	/**
	 * 404 error.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'zestcart_not_found', __( 'Tag not found.', 'zestcart' ), array( 'status' => 404 ) );
	}
}
