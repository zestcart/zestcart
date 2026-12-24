<?php
/**
 * REST: abandoned carts (admin).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Cart\AbandonedCarts;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET /abandoned-carts · GET/PUT /abandoned-carts/settings
 */
final class AbandonedCartsController {

	/**
	 * Service.
	 *
	 * @var AbandonedCarts
	 */
	private AbandonedCarts $abandoned;

	/**
	 * Constructor.
	 *
	 * @param AbandonedCarts $abandoned Service.
	 */
	public function __construct( AbandonedCarts $abandoned ) {
		$this->abandoned = $abandoned;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/abandoned-carts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => function ( WP_REST_Request $r ): WP_REST_Response {
					$list = $this->abandoned->list( max( 1, (int) $r['page'] ) );
					return new WP_REST_Response(
						array(
							'stats'    => $this->abandoned->stats( 30 ),
							'items'    => $list['items'],
							'total'    => $list['total'],
							'settings' => AbandonedCarts::settings(),
						)
					);
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/abandoned-carts/settings',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => static function ( WP_REST_Request $r ) {
					$saved = AbandonedCarts::save_settings( (array) $r->get_json_params() );
					return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved );
				},
				'permission_callback' => $can,
			)
		);
	}
}
