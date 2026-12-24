<?php
/**
 * REST: setup wizard and checklist.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Admin\Onboarding;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET /onboarding · POST /onboarding/{step}
 */
final class OnboardingController {

	/**
	 * Onboarding.
	 *
	 * @var Onboarding
	 */
	private Onboarding $onboarding;

	/**
	 * Constructor.
	 *
	 * @param Onboarding $onboarding Onboarding.
	 */
	public function __construct( Onboarding $onboarding ) {
		$this->onboarding = $onboarding;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/onboarding',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn() => new WP_REST_Response( $this->onboarding->overview() ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/onboarding/(?P<step>[a-z]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => function ( WP_REST_Request $r ) {
					$result = $this->onboarding->save( (string) $r['step'], (array) $r->get_json_params() );
					return is_wp_error( $result ) ? $result : new WP_REST_Response( $result );
				},
				'permission_callback' => $can,
			)
		);
	}
}
