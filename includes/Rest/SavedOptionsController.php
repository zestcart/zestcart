<?php
/**
 * Admin REST API for saved variant options: /zestcart/v1/saved-options.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Catalog\SavedOptions;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET returns the list; PUT replaces it. Store managers only.
 */
final class SavedOptionsController {

	/**
	 * Saved options.
	 *
	 * @var SavedOptions
	 */
	private SavedOptions $options;

	/**
	 * Constructor.
	 *
	 * @param SavedOptions $options Saved options.
	 */
	public function __construct( SavedOptions $options ) {
		$this->options = $options;
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/saved-options',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn() => new WP_REST_Response( $this->options->all() ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => function ( WP_REST_Request $r ) {
						$saved = $this->options->save( $r['options'] ?? array() );
						return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved );
					},
					'permission_callback' => $can,
					'args'                => array(
						'options' => array(
							'description' => 'The whole list: [{ id?, name, values: [] }].',
							'type'        => 'array',
							'required'    => true,
						),
					),
				),
			)
		);
	}
}
