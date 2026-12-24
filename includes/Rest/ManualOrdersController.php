<?php
/**
 * REST: orders created in the admin.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Orders\CheckoutService;
use ZestCart\Orders\ManualOrders;
use ZestCart\Orders\OrderRepository;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * POST /orders (create) · POST /orders/quote (live totals) · POST /orders/{id}/payment-link (email it)
 */
final class ManualOrdersController {

	/**
	 * Manual orders.
	 *
	 * @var ManualOrders
	 */
	private ManualOrders $manual;

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Constructor.
	 *
	 * @param ManualOrders    $manual Manual orders.
	 * @param OrderRepository $orders Orders.
	 */
	public function __construct( ManualOrders $manual, OrderRepository $orders ) {
		$this->manual = $manual;
		$this->orders = $orders;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		$ns  = SettingsController::NAMESPACE;
		register_rest_route(
			$ns,
			'/orders',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/orders/quote',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => new WP_REST_Response( $this->manual->quote( (array) $r->get_json_params() ) ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)/payment-link',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'send_link' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * Creates an order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		$order = $this->manual->create( (array) $request->get_json_params() );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		return new WP_REST_Response(
			array(
				'id'      => $order['id'],
				'number'  => $order['number'],
				'status'  => $order['status'],
				'pay_url' => CheckoutService::payable( $order ) ? \ZestCart\Frontend\PaymentReturn::pay_url( $order ) : null,
			),
			201
		);
	}

	/**
	 * Emails the payment link (again).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_link( WP_REST_Request $request ) {
		$order = $this->orders->find( (int) $request['id'] );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		if ( ! CheckoutService::payable( $order ) ) {
			return new WP_Error( 'zestcart_not_payable', __( 'This order doesn’t need paying.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$sent = zestcart()->emails->trigger( 'payment_request', (int) $order['id'] );
		if ( ! $sent ) {
			return new WP_Error( 'zestcart_mail_failed', __( 'The email couldn’t be sent. Check that the Payment request email is switched on and your site can send email.', 'zestcart' ), array( 'status' => 502 ) );
		}
		return new WP_REST_Response( array( 'sent_to' => $order['email'] ) );
	}
}
