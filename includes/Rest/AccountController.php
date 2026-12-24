<?php
/**
 * Store API: customer accounts.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Customers\Accounts;

defined( 'ABSPATH' ) || exit;

/**
 * POST /store/account/login · /register · /lost-password · /logout
 * GET  /store/account · PUT /store/account/details · PUT /store/account/addresses
 *
 * Writes need the store nonce; the account routes also need a signed-in user
 * (cookie + X-WP-Nonce, as WordPress REST requires).
 */
final class AccountController {

	/**
	 * Accounts.
	 *
	 * @var Accounts
	 */
	private Accounts $accounts;

	/**
	 * Constructor.
	 *
	 * @param Accounts $accounts Accounts.
	 */
	public function __construct( Accounts $accounts ) {
		$this->accounts = $accounts;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns     = SettingsController::NAMESPACE;
		$write  = array( $this, 'check_nonce' );
		$signed = fn( WP_REST_Request $r ) => is_user_logged_in()
			? $this->check_nonce( $r )
			: new WP_Error( 'zestcart_not_signed_in', __( 'Please log in.', 'zestcart' ), array( 'status' => 401 ) );

		register_rest_route(
			$ns,
			'/store/account/login',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'login' ),
				'permission_callback' => $write,
			)
		);
		register_rest_route(
			$ns,
			'/store/account/register',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'register' ),
				'permission_callback' => $write,
			)
		);
		register_rest_route(
			$ns,
			'/store/account/lost-password',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'lost_password' ),
				'permission_callback' => $write,
			)
		);
		register_rest_route(
			$ns,
			'/store/account/logout',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'logout' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			$ns,
			'/store/account',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->accounts->overview( wp_get_current_user(), max( 1, (int) $r['page'] ) ) ),
				'permission_callback' => static fn() => is_user_logged_in() ? true : new WP_Error( 'zestcart_not_signed_in', __( 'Please log in.', 'zestcart' ), array( 'status' => 401 ) ),
			)
		);
		register_rest_route(
			$ns,
			'/store/account/details',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->accounts->save_details( wp_get_current_user(), (array) $r->get_json_params() ) ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			$ns,
			'/store/account/addresses',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->accounts->save_addresses( wp_get_current_user(), (array) $r->get_json_params() ) ),
				'permission_callback' => $signed,
			)
		);
		// Ask for another address-confirmation link. The account is signed in and nonce-checked; the
		// link itself goes to the address on the account, which is what makes it proof.
		register_rest_route(
			$ns,
			'/store/account/claim',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => function () {
					$sent = $this->accounts->send_claim_email( wp_get_current_user() );

					return $this->respond( is_wp_error( $sent ) ? $sent : array( 'sent' => true ) );
				},
				'permission_callback' => $signed,
			)
		);
	}

	/**
	 * Sign in.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function login( WP_REST_Request $request ): WP_REST_Response {
		if ( is_user_logged_in() ) {
			return $this->respond( array( 'signed_in' => true ) );
		}
		$ip   = \ZestCart\Support\ClientIp::get();
		$user = $this->accounts->login( (string) $request['login'], (string) $request['password'], ! empty( $request['remember'] ), $ip );
		return $this->respond( is_wp_error( $user ) ? $user : array( 'signed_in' => true ) );
	}

	/**
	 * Create an account (when the store allows sign-ups).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function register( WP_REST_Request $request ): WP_REST_Response {
		if ( ! zestcart()->settings->get( 'account_registration' ) ) {
			return $this->respond( new WP_Error( 'zestcart_registration_closed', __( 'This store isn’t taking new accounts right now.', 'zestcart' ), array( 'status' => 403 ) ) );
		}
		if ( is_user_logged_in() ) {
			return $this->respond( new WP_Error( 'zestcart_signed_in', __( 'You’re already logged in.', 'zestcart' ), array( 'status' => 409 ) ) );
		}
		$input                 = (array) $request->get_json_params();
		$input['require_name'] = true;
		$user_id               = $this->accounts->register( $input );
		return $this->respond( is_wp_error( $user_id ) ? $user_id : array( 'signed_in' => true ), 201 );
	}

	/**
	 * Email a link to choose a new password.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function lost_password( WP_REST_Request $request ): WP_REST_Response {
		$ip   = \ZestCart\Support\ClientIp::get();
		$sent = $this->accounts->lost_password( (string) $request['email'], $ip );
		return $this->respond( is_wp_error( $sent ) ? $sent : array( 'sent' => true ) );
	}

	/**
	 * Sign out.
	 */
	public function logout(): WP_REST_Response {
		wp_logout();
		return $this->respond( array( 'signed_in' => false ) );
	}

	/**
	 * Store nonce check (shared with the rest of the Store API).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function check_nonce( WP_REST_Request $request ) {
		$nonce = (string) $request->get_header( 'x_zestcart_nonce' );
		return wp_verify_nonce( $nonce, StoreController::NONCE_ACTION )
			? true
			: new WP_Error( 'zestcart_bad_nonce', __( 'Your session expired. Refresh the page and try again.', 'zestcart' ), array( 'status' => 403 ) );
	}

	/**
	 * Response with a fresh store nonce (it changes when the user signs in or out).
	 *
	 * @param mixed $data    Payload or WP_Error.
	 * @param int   $created Status for success.
	 */
	private function respond( $data, int $created = 200 ): WP_REST_Response {
		$response = is_wp_error( $data ) ? rest_convert_error_to_response( $data ) : new WP_REST_Response( $data, $created );
		$response->header( StoreController::NONCE_HEADER, wp_create_nonce( StoreController::NONCE_ACTION ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
