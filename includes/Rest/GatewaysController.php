<?php
/**
 * REST: payment gateway settings and webhooks.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Payments\Gateways;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Admin:  GET /payment-gateways, POST /payment-gateways/{id}
 * Public: POST /webhooks/{gateway_id} — handed to the gateway, which must verify the signature.
 */
final class GatewaysController {

	/**
	 * Gateways.
	 *
	 * @var Gateways
	 */
	private Gateways $gateways;

	/**
	 * Constructor.
	 *
	 * @param Gateways $gateways Gateways.
	 */
	public function __construct( Gateways $gateways ) {
		$this->gateways = $gateways;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns  = SettingsController::NAMESPACE;
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );

		register_rest_route(
			$ns,
			'/payment-gateways',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn() => new WP_REST_Response( $this->gateways->for_admin() ),
				'permission_callback' => $can,
			)
		);

		register_rest_route(
			$ns,
			'/payment-gateways/(?P<id>[a-z0-9_-]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => $can,
			)
		);

		register_rest_route(
			$ns,
			'/webhooks/(?P<id>[a-z0-9_-]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'webhook' ),
				// Public by design: providers call this. Each gateway verifies the provider's signature.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * POST /payment-gateways/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send settings as a JSON object.', 'zestcart' ), array( 'status' => 400 ) );
		}
		$result = $this->gateways->save( (string) $request['id'], $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $this->gateways->for_admin() as $gateway ) {
			if ( $gateway['id'] === $request['id'] ) {
				return new WP_REST_Response( $gateway );
			}
		}
		return new WP_Error( 'zestcart_not_found', __( 'Unknown payment method.', 'zestcart' ), array( 'status' => 404 ) );
	}

	/**
	 * POST /webhooks/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function webhook( WP_REST_Request $request ) {
		// From the URL only: $request['id'] would take an "id" from the JSON body first, and Stripe's
		// and PayPal's events carry one (the event ID), which made every such webhook a 404.
		$url_params = $request->get_url_params();
		$gateway    = $this->gateways->get( (string) ( $url_params['id'] ?? '' ) );
		if ( ! $gateway || ! in_array( 'webhooks', $gateway->supports(), true ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'No webhook here.', 'zestcart' ), array( 'status' => 404 ) );
		}
		return $gateway->handle_webhook( $request );
	}
}
