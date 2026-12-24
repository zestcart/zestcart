<?php
/**
 * Reviews REST API: moderation for store managers (/zestcart/v1/reviews) and, for shoppers,
 * reading and writing reviews (/zestcart/v1/store/products/{id}/reviews).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Catalog\ReviewRepository;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Review routes.
 */
final class ReviewsController {

	/** Reviews one visitor may send per hour. */
	public const HOURLY_LIMIT = 5;

	/**
	 * Reviews.
	 *
	 * @var ReviewRepository
	 */
	private ReviewRepository $reviews;

	/**
	 * Constructor.
	 *
	 * @param ReviewRepository $reviews Reviews.
	 */
	public function __construct( ReviewRepository $reviews ) {
		$this->reviews = $reviews;
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$ns  = SettingsController::NAMESPACE;
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );

		register_rest_route(
			$ns,
			'/reviews',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => $can,
				'args'                => array(
					'status'     => array(
						'type'    => 'string',
						'enum'    => array_merge( array( 'any' ), ReviewRepository::STATUSES ),
						'default' => 'any',
					),
					'product_id' => array( 'type' => 'integer' ),
					'rating'     => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 5,
					),
					'search'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'page'       => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/reviews/batch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'batch' ),
				'permission_callback' => $can,
				'args'                => array(
					'ids'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
						'maxItems' => 100,
					),
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'approve', 'reject', 'pending', 'delete' ),
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/reviews/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$review = $this->reviews->find( (int) $r['id'] );
						return $review ? new WP_REST_Response( $review ) : $this->not_found();
					},
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$body = (array) $r->get_json_params();
						$done = $this->reviews->update( (int) $r['id'], array_intersect_key( $body, array_flip( array( 'status', 'reply' ) ) ) );
						return is_wp_error( $done ) ? $done : new WP_REST_Response( $done );
					},
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$id = (int) $r['id'];
						return $this->reviews->delete( $id ) ? new WP_REST_Response(
							array(
								'deleted' => true,
								'id'      => $id,
							)
						) : $this->not_found();
					},
					'permission_callback' => $can,
				),
			)
		);

		// Shoppers.
		register_rest_route(
			$ns,
			'/store/products/(?P<id>\d+)/reviews',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'public_list' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit' ),
					'permission_callback' => array( $this, 'check_nonce' ),
				),
			)
		);
	}

	/**
	 * GET /reviews.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$result   = $this->reviews->list( $request->get_params() );
		$response = new WP_REST_Response(
			array(
				'items'  => $result['items'],
				'counts' => $result['counts'],
			)
		);
		$response->header( 'X-WP-Total', (string) $result['total'] );
		return $response;
	}

	/**
	 * POST /reviews/batch — approve, reject, hold or delete several reviews.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function batch( WP_REST_Request $request ): WP_REST_Response {
		$status = array(
			'approve' => 'approved',
			'reject'  => 'rejected',
			'pending' => 'pending',
		);
		$done   = 0;
		foreach ( array_unique( array_map( 'intval', (array) $request['ids'] ) ) as $id ) {
			if ( 'delete' === $request['action'] ) {
				$done += (int) $this->reviews->delete( $id );
			} elseif ( ! is_wp_error( $this->reviews->update( $id, array( 'status' => $status[ $request['action'] ] ) ) ) ) {
				++$done;
			}
		}
		return new WP_REST_Response( array( 'updated' => $done ) );
	}

	/**
	 * GET /store/products/{id}/reviews — approved reviews and the summary.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function public_list( WP_REST_Request $request ): WP_REST_Response {
		$id      = (int) $request['id'];
		$product = zestcart()->products->find( $id );
		if ( ! $product || 'active' !== $product['status'] ) {
			return rest_convert_error_to_response( $this->not_found() );
		}
		$page = $this->reviews->published( $id, (int) $request['page'] );
		return new WP_REST_Response( array( 'summary' => $this->reviews->summary( $id ) ) + $page );
	}

	/**
	 * POST /store/products/{id}/reviews — a shopper's review.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function submit( WP_REST_Request $request ): WP_REST_Response {
		$body = (array) $request->get_json_params();
		// A hidden field people never fill in; bots do. Pretend it worked.
		if ( '' !== trim( (string) ( $body['website'] ?? '' ) ) ) {
			return $this->store_response(
				array(
					'status'  => 'pending',
					'message' => __( 'Thanks! Your review will appear once it’s approved.', 'zestcart' ),
				),
				201
			);
		}
		$key   = 'zestcart_review_rate_' . md5( self::visitor() );
		$count = (int) get_transient( $key );
		if ( $count >= self::HOURLY_LIMIT ) {
			return $this->store_response( new WP_Error( 'zestcart_review_limit', __( 'You’ve sent several reviews in a short time. Please try again later.', 'zestcart' ), array( 'status' => 429 ) ) );
		}

		$review = $this->reviews->submit( (int) $request['id'], $body, get_current_user_id() );
		if ( is_wp_error( $review ) ) {
			return $this->store_response( $review );
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		$live = 'approved' === $review['status'];
		return $this->store_response(
			array(
				'status'  => $review['status'],
				'review'  => $live ? $this->reviews->public_view( $review ) : null,
				'message' => $live ? __( 'Thanks! Your review is now live.', 'zestcart' ) : __( 'Thanks! Your review will appear once it’s approved.', 'zestcart' ),
			),
			201
		);
	}

	/**
	 * Shoppers' writes need the store nonce (as the cart does).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function check_nonce( WP_REST_Request $request ) {
		if ( wp_verify_nonce( (string) $request->get_header( 'x_zestcart_nonce' ), StoreController::NONCE_ACTION ) ) {
			return true;
		}
		return new WP_Error( 'zestcart_bad_nonce', __( 'Your session expired. Refresh the page and try again.', 'zestcart' ), array( 'status' => 403 ) );
	}

	/**
	 * A storefront response with a fresh nonce, never cached.
	 *
	 * @param mixed $data   Payload or WP_Error.
	 * @param int   $status Success status.
	 */
	private function store_response( $data, int $status = 200 ): WP_REST_Response {
		$response = is_wp_error( $data ) ? rest_convert_error_to_response( $data ) : new WP_REST_Response( $data, $status );
		$response->header( StoreController::NONCE_HEADER, wp_create_nonce( StoreController::NONCE_ACTION ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Who's sending (signed-in user, else IP address) for the rate limit. Not stored.
	 */
	private static function visitor(): string {
		$user = get_current_user_id();
		if ( $user ) {
			return 'user:' . $user;
		}
		return 'ip:' . \ZestCart\Support\ClientIp::get();
	}

	/**
	 * 404 error.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'zestcart_not_found', __( 'Review not found.', 'zestcart' ), array( 'status' => 404 ) );
	}
}
