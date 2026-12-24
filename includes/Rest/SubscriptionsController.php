<?php
/**
 * REST: subscriptions for the store (admin) and for the subscriber (My account).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use ZestCart\Plugin;
use ZestCart\Subscriptions\Subscriptions;

defined( 'ABSPATH' ) || exit;

/**
 * Admin (manage_zestcart):
 *   GET  /subscriptions?status&search&page
 *   GET  /subscriptions/{id}
 *   POST /subscriptions/{id}/{pause|resume|cancel|cancel-at-period-end|keep|renew-now|next-payment}
 *   GET|PUT /subscriptions/settings
 * Subscriber (signed in, store nonce):
 *   GET  /store/account/subscriptions
 *   GET  /store/account/subscriptions/{id}
 *   POST /store/account/subscriptions/{id}/{pause|resume|cancel|keep}
 */
final class SubscriptionsController {

	/**
	 * Service.
	 *
	 * @var Subscriptions
	 */
	private Subscriptions $subs;

	/**
	 * Constructor.
	 *
	 * @param Subscriptions $subs Service.
	 */
	public function __construct( Subscriptions $subs ) {
		$this->subs = $subs;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$ns    = SettingsController::NAMESPACE;
		$admin = static fn(): bool => current_user_can( Plugin::CAPABILITY );

		register_rest_route(
			$ns,
			'/subscriptions/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static fn() => rest_ensure_response( Subscriptions::settings() ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => static fn( WP_REST_Request $r ) => rest_ensure_response( Subscriptions::save_settings( (array) $r->get_json_params() ) ),
					'permission_callback' => $admin,
				),
			)
		);
		register_rest_route(
			$ns,
			'/subscriptions',
			array(
				'methods'             => 'GET',
				'callback'            => fn( WP_REST_Request $r ) => rest_ensure_response(
					$this->subs->list(
						array(
							'status'   => (string) $r['status'],
							'search'   => (string) $r['search'],
							'page'     => (int) $r['page'],
							'per_page' => 20,
						)
					)
				),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			$ns,
			'/subscriptions/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $r ) {
					$sub = $this->subs->find( (int) $r['id'] );
					return $sub ? rest_ensure_response( $this->public( $this->subs->with_history( $sub ) ) + array( 'switch_options' => $this->subs->switch_options( $sub ) ) ) : new WP_Error( 'zestcart_not_found', __( 'Subscription not found.', 'zestcart' ), array( 'status' => 404 ) );
				},
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			$ns,
			'/subscriptions/(?P<id>\d+)/(?P<action>pause|resume|cancel|cancel-at-period-end|keep|renew-now|next-payment)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'admin_action' ),
				'permission_callback' => $admin,
			)
		);

		// Switch to another plan (another variant of the product).
		register_rest_route(
			$ns,
			'/subscriptions/(?P<id>\d+)/switch',
			array(
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $r ) {
					return $this->respond( $this->subs->switch_to( (int) $r['id'], (int) $r['variant_id'], wp_get_current_user()->display_name ) );
				},
				'permission_callback' => $admin,
				'args'                => array(
					'variant_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);

		$account = fn( WP_REST_Request $r ) => is_user_logged_in()
			? ( new AccountController( zestcart()->accounts ) )->check_nonce( $r )
			: new WP_Error( 'zestcart_not_signed_in', __( 'Please log in.', 'zestcart' ), array( 'status' => 401 ) );
		register_rest_route(
			$ns,
			'/store/account/subscriptions',
			array(
				'methods'             => 'GET',
				'callback'            => function () {
					$cid = $this->customer_id();
					return $this->respond(
						$cid ? array_map(
							array( $this, 'public' ),
							$this->subs->list(
								array(
									'customer_id' => $cid,
									'per_page'    => 100,
								)
							)['items']
						) : array()
					);
				},
				'permission_callback' => static fn() => is_user_logged_in() ? true : new WP_Error( 'zestcart_not_signed_in', __( 'Please log in.', 'zestcart' ), array( 'status' => 401 ) ),
			)
		);
		register_rest_route(
			$ns,
			'/store/account/subscriptions/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => function ( WP_REST_Request $r ) {
					$sub = $this->own( (int) $r['id'] );
					return $this->respond( is_wp_error( $sub ) ? $sub : $this->public( $this->subs->with_history( $sub ), true ) );
				},
				'permission_callback' => static fn() => is_user_logged_in() ? true : new WP_Error( 'zestcart_not_signed_in', __( 'Please log in.', 'zestcart' ), array( 'status' => 401 ) ),
			)
		);
		register_rest_route(
			$ns,
			'/store/account/subscriptions/(?P<id>\d+)/switch',
			array(
				'methods'             => 'POST',
				'callback'            => function ( WP_REST_Request $r ) {
					$sub = $this->own( (int) $r['id'] );
					if ( is_wp_error( $sub ) ) {
						return $sub;
					}
					if ( ! \ZestCart\Subscriptions\Subscriptions::settings()['customer_switch'] ) {
						return new WP_Error( 'zestcart_cannot_switch', __( 'Please contact us to change this subscription.', 'zestcart' ), array( 'status' => 403 ) );
					}
					// An upgrade is paid first: pay_url is where to pay when the saved card didn't.
					$done = $this->subs->request_switch( (int) $sub['id'], (int) $r['variant_id'], __( 'the customer', 'zestcart' ) );
					return $this->respond( is_wp_error( $done ) ? $done : $this->public( $done['subscription'] ) + array( 'pay_url' => $done['pay_url'] ) );
				},
				'permission_callback' => $account,
				'args'                => array(
					'variant_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/store/account/subscriptions/(?P<id>\d+)/(?P<action>pause|resume|cancel|keep|stay)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'customer_action' ),
				'permission_callback' => $account,
			)
		);
	}

	/**
	 * Store actions.
	 *
	 * @param WP_REST_Request $r Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function admin_action( WP_REST_Request $r ) {
		$id = (int) $r['id'];
		$by = wp_get_current_user()->display_name;
		switch ( (string) $r['action'] ) {
			case 'pause':
				$out = $this->subs->pause( $id, $by );
				break;
			case 'resume':
				$out = $this->subs->resume( $id, $by );
				break;
			case 'cancel':
				$out = $this->subs->cancel( $id, false, $by );
				break;
			case 'cancel-at-period-end':
				$out = $this->subs->cancel( $id, true, $by );
				break;
			case 'keep':
				$out = $this->subs->keep( $id, $by );
				break;
			case 'next-payment':
				$out = $this->subs->set_next_payment( $id, (string) $r['date'], $by );
				break;
			default:
				$out = $this->subs->renew_now( $id, $by );
		}
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		$sub = $this->subs->find( $id );
		return rest_ensure_response( $sub ? $this->public( $this->subs->with_history( $sub ) ) : null );
	}

	/**
	 * Subscriber actions, within what the store allows.
	 *
	 * @param WP_REST_Request $r Request.
	 */
	public function customer_action( WP_REST_Request $r ): WP_REST_Response {
		$sub = $this->own( (int) $r['id'] );
		if ( is_wp_error( $sub ) ) {
			return $this->respond( $sub );
		}
		$s      = Subscriptions::settings();
		$action = (string) $r['action'];
		$by     = __( 'the customer', 'zestcart' );
		if ( ( in_array( $action, array( 'pause', 'resume' ), true ) && ! $s['customer_pause'] ) || ( 'cancel' === $action && ! $s['customer_cancel'] ) ) {
			return $this->respond( new WP_Error( 'zestcart_not_allowed', __( 'Please contact us to change this subscription.', 'zestcart' ), array( 'status' => 403 ) ) );
		}
		switch ( $action ) {
			case 'pause':
				$out = $this->subs->pause( $sub['id'], $by );
				break;
			case 'resume':
				$out = $this->subs->resume( $sub['id'], $by );
				break;
			case 'keep':
				$out = $this->subs->keep( $sub['id'], $by );
				break;
			case 'stay':
				// The subscription saver's offer, taken instead of cancelling.
				$out = $this->subs->accept_saver( $sub['id'] );
				break;
			default:
				// Why they left, if they said (from the cancel panel).
				$reason = mb_substr( trim( sanitize_text_field( (string) ( $r['reason'] ?? '' ) ) ), 0, 200 );
				if ( '' !== $reason ) {
					/* translators: %s: the customer's reason. */
					$this->subs->add_note( $sub['id'], sprintf( __( 'Cancellation reason: %s', 'zestcart' ), $reason ) );
				}
				// Customers cancel at the end of what they've paid for; unpaid or paused ones end now.
				$out = $this->subs->cancel( $sub['id'], 'active' === $sub['status'], $by );
		}
		if ( is_wp_error( $out ) ) {
			return $this->respond( $out );
		}
		$fresh = $this->subs->find( $sub['id'] );
		return $this->respond( $fresh ? $this->public( $this->subs->with_history( $fresh ), true ) : null );
	}

	/**
	 * The signed-in shopper's customer ID, or 0 until they confirm their email address.
	 *
	 * `for_user()` links a WordPress user to a customer record by email, and WordPress does not
	 * verify a registration address — so until the address is confirmed this returns 0 and every
	 * subscription lookup 404s, rather than exposing a record that may belong to someone else.
	 */
	private function customer_id(): int {
		$c = zestcart()->customers->claimed_for_user( wp_get_current_user() );

		return (int) ( $c['id'] ?? 0 );
	}

	/**
	 * A subscription the signed-in shopper owns (404 otherwise, so IDs can't be probed).
	 *
	 * @param int $id ID.
	 * @return array<string, mixed>|WP_Error
	 */
	private function own( int $id ) {
		$sub = $this->subs->find( $id );
		if ( ! $sub || ! $sub['customer_id'] || (int) $sub['customer_id'] !== $this->customer_id() ) {
			return new WP_Error( 'zestcart_not_found', __( 'Subscription not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		return $sub;
	}

	/**
	 * API shape without internal fields; for subscribers, also what they may do.
	 *
	 * @param array<string, mixed> $sub      Subscription.
	 * @param bool                 $customer For the subscriber.
	 * @return array<string, mixed>
	 */
	public function public( array $sub, bool $customer = false ): array {
		foreach ( array_keys( $sub ) as $k ) {
			if ( str_starts_with( (string) $k, '_' ) ) {
				unset( $sub[ $k ] );
			}
		}
		if ( $customer ) {
			$s            = Subscriptions::settings();
			$sub['can']   = array(
				'pause'  => $s['customer_pause'] && 'active' === $sub['status'] && ! $sub['cancel_at_period_end'],
				'resume' => $s['customer_pause'] && 'paused' === $sub['status'],
				'cancel' => $s['customer_cancel'] && in_array( $sub['status'], array( 'active', 'paused', 'on-hold' ), true ) && ! $sub['cancel_at_period_end'],
				'keep'   => 'active' === $sub['status'] && $sub['cancel_at_period_end'],
			);
			$sub['notes'] = array();
			foreach ( $sub['orders'] ?? array() as $i => $o ) {
				$sub['orders'][ $i ]['pay_url'] = in_array( $o['status'], array( 'pending', 'failed' ), true ) ? \ZestCart\Frontend\PaymentReturn::pay_url( $o ) : null;
				unset( $sub['orders'][ $i ]['order_key'] );
			}
			unset( $sub['payment_method'], $sub['failed_attempts'] );
		}
		return $sub;
	}

	/**
	 * Store API response with a fresh nonce.
	 *
	 * @param mixed $data Payload or WP_Error.
	 */
	private function respond( $data ): WP_REST_Response {
		$response = is_wp_error( $data ) ? rest_convert_error_to_response( $data ) : new WP_REST_Response( $data );
		$response->header( StoreController::NONCE_HEADER, wp_create_nonce( StoreController::NONCE_ACTION ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
