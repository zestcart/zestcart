<?php
/**
 * REST: public Store API (cart and checkout).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Cart\CartService;
use ZestCart\Orders\CheckoutService;
use ZestCart\Orders\OrderRepository;
use ZestCart\Payments\Gateways;

defined( 'ABSPATH' ) || exit;

/**
 * /zestcart/v1/store/… — called by the storefront (and headless frontends).
 *
 * Reads are open. Writes need the `X-ZestCart-Nonce` header, which every
 * Store API response carries, so another site can't change a shopper's cart
 * or place orders through their browser.
 */
final class StoreController {

	public const NONCE_ACTION = 'zestcart_store';
	public const NONCE_HEADER = 'X-ZestCart-Nonce';

	/**
	 * Cart.
	 *
	 * @var CartService
	 */
	private CartService $cart;

	/**
	 * Checkout.
	 *
	 * @var CheckoutService
	 */
	private CheckoutService $checkout;

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Gateways.
	 *
	 * @var Gateways
	 */
	private Gateways $gateways;

	/**
	 * Constructor.
	 *
	 * @param CartService     $cart     Cart.
	 * @param CheckoutService $checkout Checkout.
	 * @param OrderRepository $orders   Orders.
	 * @param Gateways        $gateways Gateways.
	 */
	public function __construct( CartService $cart, CheckoutService $checkout, OrderRepository $orders, Gateways $gateways ) {
		$this->cart     = $cart;
		$this->checkout = $checkout;
		$this->orders   = $orders;
		$this->gateways = $gateways;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns    = SettingsController::NAMESPACE;
		$open  = '__return_true';
		$write = array( $this, 'check_nonce' );

		register_rest_route(
			$ns,
			'/store/cart',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn() => $this->respond( $this->cart->get() ),
				'permission_callback' => $open,
			)
		);

		register_rest_route(
			$ns,
			'/store/cart/items',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond(
					$this->cart->add( (int) $r['product_id'], $r['variant_id'] ? (int) $r['variant_id'] : null, (int) $r['quantity'], is_array( $r['data'] ) ? $r['data'] : array() )
				),
				'permission_callback' => $write,
				'args'                => array(
					'product_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'variant_id' => array(
						'type'    => array( 'integer', 'null' ),
						'default' => null,
					),
					'quantity'   => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => 999,
					),
					'data'       => array(
						'description' => 'Extra data for add-ons (for example a chosen amount); ignored unless an add-on accepts it.',
						'type'        => 'object',
						'default'     => array(),
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/store/cart/offer',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->cart->add_offer( sanitize_key( (string) $r['offer'] ) ) ),
				'permission_callback' => $write,
				'args'                => array(
					'offer' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/store/cart/items/(?P<key>[a-f0-9]{12})',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->cart->update( (string) $r['key'], (int) $r['quantity'] ) ),
					'permission_callback' => $write,
					'args'                => array(
						'quantity' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
							'maximum'  => 999,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->cart->remove( (string) $r['key'] ) ),
					'permission_callback' => $write,
				),
			)
		);

		register_rest_route(
			$ns,
			'/store/cart/shipping-address',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond(
					$this->cart->set_destination(
						array(
							'country'  => (string) $r['country'],
							'state'    => (string) $r['state'],
							'postcode' => (string) $r['postcode'],
							'city'     => (string) $r['city'],
						)
					)
				),
				'permission_callback' => $write,
				'args'                => array(
					'country'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'state'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'postcode' => array(
						'type'    => 'string',
						'default' => '',
					),
					'city'     => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/store/cart/shipping-rate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->cart->choose_rate( (string) $r['rate_id'] ) ),
				'permission_callback' => $write,
				'args'                => array(
					'rate_id' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/store/cart/email',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->cart->set_email( (string) $r['email'], ! empty( $r['consent'] ) ) ),
				'permission_callback' => $write,
				'args'                => array(
					'email' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/store/cart/coupons',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_coupon' ),
				'permission_callback' => $write,
				'args'                => array(
					'code' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/store/cart/coupons/(?P<code>[A-Za-z0-9_-]{1,50})',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->cart->remove_coupon( (string) $r['code'] ) ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			$ns,
			'/store/payment-methods',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn() => $this->respond(
					array_values( array_map( static fn( $g ) => $g->to_array(), $this->gateways->enabled( \ZestCart\Support\Currencies::current() ) ) )
				),
				'permission_callback' => $open,
			)
		);

		register_rest_route(
			$ns,
			'/store/checkout',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'checkout' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			$ns,
			'/store/orders/(?P<key>' . \ZestCart\Orders\OrderRepository::KEY_PATTERN . ')/pay',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->respond( $this->checkout->pay( (string) $r['key'], (string) $r['payment_method'] ) ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			$ns,
			'/store/orders/(?P<key>' . \ZestCart\Orders\OrderRepository::KEY_PATTERN . ')',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'order' ),
				'permission_callback' => $open,
			)
		);
	}

	/**
	 * POST /store/cart/coupons. Wrong guesses are limited per visitor so codes can't be brute-forced.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function add_coupon( WP_REST_Request $request ): WP_REST_Response {
		$ip       = \ZestCart\Support\ClientIp::get();
		$key      = 'zestcart_coupon_tries_' . md5( $ip );
		$attempts = (int) get_transient( $key );
		if ( $attempts >= 10 ) {
			return $this->respond( new WP_Error( 'zestcart_too_many_attempts', __( 'Too many coupon attempts. Please wait a few minutes and try again.', 'zestcart' ), array( 'status' => 429 ) ) );
		}
		$result = $this->cart->add_coupon( (string) $request['code'] );
		if ( is_wp_error( $result ) && 'zestcart_coupon_invalid' === $result->get_error_code() && 404 === ( $result->get_error_data()['status'] ?? 0 ) ) {
			set_transient( $key, $attempts + 1, 10 * MINUTE_IN_SECONDS );
		}
		return $this->respond( $result );
	}

	/**
	 * POST /store/checkout.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function checkout( WP_REST_Request $request ): WP_REST_Response {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return $this->respond( new WP_Error( 'zestcart_invalid_body', __( 'Send checkout details as JSON.', 'zestcart' ), array( 'status' => 400 ) ) );
		}
		$ip     = \ZestCart\Support\ClientIp::get();
		$result = $this->checkout->place(
			$body,
			array(
				'ip'         => rest_is_ip_address( $ip ) ? $ip : '',
				'user_agent' => sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
			)
		);
		return $this->respond( $result, 201 );
	}

	/**
	 * GET /store/orders/{key} — the confirmation page's data. The key is the secret.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function order( WP_REST_Request $request ): WP_REST_Response {
		$order = $this->orders->find_by_key( (string) $request['key'] );
		if ( ! $order ) {
			return $this->respond( new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) ) );
		}
		// Only what the shopper needs to see.
		$response = $this->respond(
			array(
				'number'               => $order['number'],
				'status'               => $order['status'],
				'created_at'           => $order['created_at'],
				'currency'             => $order['currency'],
				'items'                => array_map(
					static fn( $i ) => array_intersect_key( $i, array_flip( array( 'name', 'variant_label', 'quantity', 'unit_price', 'total', 'image' ) ) ),
					$order['items']
				),
				'subtotal'             => $order['subtotal'],
				'shipping_total'       => $order['shipping_total'],
				'tax_total'            => $order['tax_total'],
				'discount_total'       => $order['discount_total'],
				'total'                => $order['total'],
				'payment_instructions' => $order['payment_instructions'],
				'email'                => $order['email'],
				'shipping'             => $order['shipping'],
			)
		);
		$response->header( 'Referrer-Policy', 'same-origin' );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Permission for writes: a valid store nonce.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function check_nonce( WP_REST_Request $request ) {
		$nonce = (string) $request->get_header( 'x_zestcart_nonce' );
		if ( wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return true;
		}
		return new WP_Error( 'zestcart_bad_nonce', __( 'Your session expired. Refresh the page and try again.', 'zestcart' ), array( 'status' => 403 ) );
	}

	/**
	 * Wraps data or an error, always attaching a fresh nonce.
	 *
	 * @param mixed $data    Payload or WP_Error.
	 * @param int   $created Status to use for a successful write (default 200).
	 */
	private function respond( $data, int $created = 200 ): WP_REST_Response {
		if ( is_wp_error( $data ) ) {
			$response = rest_convert_error_to_response( $data );
		} else {
			$response = new WP_REST_Response( $data, $created );
		}
		$response->header( self::NONCE_HEADER, wp_create_nonce( self::NONCE_ACTION ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
