<?php
/**
 * Admin REST: installed extensions and their settings.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use ZestCart\Extensions\Extensions;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET  /extensions
 * PUT  /extensions/{slug}/settings
 * POST /extensions/{slug}/retry   (load again after an error)
 */
final class ExtensionsController {

	/**
	 * Registry.
	 *
	 * @var Extensions
	 */
	private Extensions $extensions;

	/**
	 * Constructor.
	 *
	 * @param Extensions $extensions Registry.
	 */
	public function __construct( Extensions $extensions ) {
		$this->extensions = $extensions;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/extensions',
			array(
				'methods'             => 'GET',
				'callback'            => fn() => new WP_REST_Response( array_values( array_map( array( $this->extensions, 'to_array' ), $this->extensions->all() ) ) ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/extensions/deprecations',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static fn() => new WP_REST_Response( \ZestCart\Support\Deprecated::seen() ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => static function () {
						delete_option( \ZestCart\Support\Deprecated::SEEN );
						return new WP_REST_Response( array() );
					},
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/extensions/(?P<slug>[a-z0-9-]+)/settings',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'save' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/extensions/(?P<slug>[a-z0-9-]+)/retry',
			array(
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $r ) {
					$this->extensions->retry( (string) $r['slug'] );
					return new WP_REST_Response( array( 'retried' => true ) );
				},
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * Saves an extension's settings.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $r ) {
		$body = $r->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send settings as a JSON object.', 'zestcart' ), array( 'status' => 400 ) );
		}
		$saved = $this->extensions->save_settings( (string) $r['slug'], $body );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$ext = $this->extensions->get( (string) $r['slug'] );
		return new WP_REST_Response( $ext ? $this->extensions->to_array( $ext ) : null );
	}
}
