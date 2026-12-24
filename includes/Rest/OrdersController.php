<?php
/**
 * REST: admin orders and customers.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Customers\CustomerRepository;
use ZestCart\Orders\OrderRepository;
use ZestCart\Orders\OrderStatus;
use ZestCart\Payments\Gateways;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * /zestcart/v1/orders, /orders/{id}, /orders/{id}/status, /orders/{id}/notes, /customers
 */
final class OrdersController {

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Customers.
	 *
	 * @var CustomerRepository
	 */
	private CustomerRepository $customers;

	/**
	 * Gateways.
	 *
	 * @var Gateways
	 */
	private Gateways $gateways;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository    $orders    Orders.
	 * @param CustomerRepository $customers Customers.
	 * @param Gateways           $gateways  Gateways.
	 */
	public function __construct( OrderRepository $orders, CustomerRepository $customers, Gateways $gateways ) {
		$this->orders    = $orders;
		$this->customers = $customers;
		$this->gateways  = $gateways;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$ns  = SettingsController::NAMESPACE;
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		// Shop staff: read orders, change status, add notes and tracking, create invoices.
		$staff  = static fn(): bool => Plugin::can_handle_orders();
		$paging = array(
			'search'   => array(
				'type'    => 'string',
				'default' => '',
			),
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
		);

		register_rest_route(
			$ns,
			'/orders',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => $staff,
				'args'                => $paging + array(
					'status' => array(
						'type'    => 'string',
						'enum'    => array_merge( array( 'any' ), array_keys( OrderStatus::labels() ) ),
						'default' => 'any',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'show' ),
				'permission_callback' => $staff,
			)
		);

		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)/invoice',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'issue_invoice' ),
				'permission_callback' => $staff,
			)
		);

		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $staff,
				'args'                => array(
					'status' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array_keys( OrderStatus::labels() ),
					),
					'note'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)/notes',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'note' ),
				'permission_callback' => $staff,
				'args'                => array(
					'content'          => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 1,
					),
					'is_customer_note' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)/shipments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => function ( WP_REST_Request $r ) {
					$added = zestcart()->shipments->add( (int) $r['id'], (array) $r->get_json_params(), (bool) ( $r['notify'] ?? true ) );
					return is_wp_error( $added ) ? $added : $this->show( $r );
				},
				'permission_callback' => $staff,
				'args'                => array(
					'carrier'      => array( 'type' => 'string' ),
					'carrier_name' => array( 'type' => 'string' ),
					'number'       => array( 'type' => 'string' ),
					'url'          => array( 'type' => 'string' ),
					'notify'       => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)/shipments/(?P<shipment>[A-Za-z0-9]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => function ( WP_REST_Request $r ) {
					if ( ! zestcart()->shipments->remove( (int) $r['id'], (string) $r['shipment'] ) ) {
						return new WP_Error( 'zestcart_not_found', __( 'Shipment not found.', 'zestcart' ), array( 'status' => 404 ) );
					}
					return $this->show( $r );
				},
				'permission_callback' => $staff,
			)
		);

		register_rest_route(
			$ns,
			'/orders/(?P<id>\d+)/refunds',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'refund' ),
				'permission_callback' => $can,
				'args'                => array(
					'amount'      => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'reason'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'via_gateway' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/customers',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'customers' ),
				'permission_callback' => $can,
				'args'                => $paging,
			)
		);
	}

	/**
	 * GET /orders.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$result   = $this->orders->list( $request->get_params() );
		$response = new WP_REST_Response(
			array(
				'items'  => self::with_order_labels( array_map( array( $this, 'with_labels' ), $result['items'] ) ),
				'counts' => $result['counts'],
			)
		);
		$response->header( 'X-WP-Total', (string) $result['total'] );
		return $response;
	}

	/**
	 * GET /orders/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function show( WP_REST_Request $request ) {
		$order = $this->orders->find( (int) $request['id'] );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$order                    = $this->with_labels( $order );
		$order['next_statuses']   = OrderStatus::transitions()[ $order['status'] ] ?? array();
		$gateway                  = $this->gateways->get( (string) $order['payment_method'] );
		$order['can_refund']      = null !== $order['paid_at'] && in_array( $order['status'], array( 'processing', 'completed' ), true ) && $order['total'] > $order['refunded_total'];
		$order['gateway_refunds'] = $gateway && in_array( 'refunds', $gateway->supports(), true );
		// Shop staff handle orders but don't refund or send payment links.
		if ( ! current_user_can( \ZestCart\Plugin::CAPABILITY ) ) {
			$order['can_refund'] = false;
			$order['pay_url']    = null;
			// Nor see what the store pays for its products.
			$order['items'] = array_map(
				static function ( array $i ): array {
					unset( $i['unit_cost'] );
					return $i;
				},
				$order['items']
			);
		}
		$order['shipments'] = zestcart()->shipments->for_order( (int) $order['id'] );
		$order['labels']    = \ZestCart\Orders\OrderLabels::for_orders( array( (int) $order['id'] ) )[ (int) $order['id'] ] ?? array();
		$order['carriers']  = array_map( static fn( $c ) => $c['name'], \ZestCart\Orders\Shipments::carriers() );
		// Add-on panels for the order sidebar (they see the whole order, key included).
		$order['panels'] = zestcart()->panels->render( 'order.sidebar', $order );
		unset( $order['order_key'] );

		/**
		 * Filters an order as the admin REST API returns it.
		 *
		 * @param array           $order   Order.
		 * @param WP_REST_Request $request Request.
		 */
		return new WP_REST_Response( apply_filters( 'zestcart_rest_order', $order, $request ) );
	}

	/**
	 * POST /orders/{id}/status.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function status( WP_REST_Request $request ) {
		$result = $this->orders->set_status( (int) $request['id'], (string) $request['status'], sanitize_textarea_field( (string) $request['note'] ) );
		return is_wp_error( $result ) ? $result : $this->show( $request );
	}

	/**
	 * POST /orders/{id}/notes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function note( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $this->orders->find( $id ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$content = trim( sanitize_textarea_field( (string) $request['content'] ) );
		if ( '' === $content ) {
			return new WP_Error( 'zestcart_empty_note', __( 'Write a note first.', 'zestcart' ), array( 'status' => 422 ) );
		}
		$this->orders->add_note( $id, $content, (bool) $request['is_customer_note'], get_current_user_id() );
		return $this->show( $request );
	}

	/**
	 * POST /orders/{id}/refunds.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function refund( WP_REST_Request $request ) {
		$result = $this->orders->refund(
			(int) $request['id'],
			(int) $request['amount'],
			mb_substr( sanitize_textarea_field( (string) $request['reason'] ), 0, 500 ),
			(bool) $request['via_gateway'],
			$this->gateways
		);
		return is_wp_error( $result ) ? $result : $this->show( $request );
	}

	/**
	 * GET /customers.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function customers( WP_REST_Request $request ): WP_REST_Response {
		$result   = $this->customers->list( $request->get_params() );
		$response = new WP_REST_Response( array( 'items' => $result['items'] ) );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		return $response;
	}

	/**
	 * Issues the invoice now (e.g. for an order paid before invoices were switched on).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function issue_invoice( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $this->orders->find( $id ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		if ( ! zestcart()->invoices->issue( $id, true ) ) {
			return new WP_Error( 'zestcart_invoice_not_ready', __( 'Only paid, on-hold or completed orders get an invoice.', 'zestcart' ), array( 'status' => 409 ) );
		}
		return $this->show( $request );
	}

	/**
	 * Adds each order's order labels (one query for the whole list).
	 *
	 * @param array<int, array<string, mixed>> $orders Orders.
	 * @return array<int, array<string, mixed>>
	 */
	public static function with_order_labels( array $orders ): array {
		$labels = \ZestCart\Orders\OrderLabels::for_orders( array_map( 'intval', array_column( $orders, 'id' ) ) );
		foreach ( $orders as &$o ) {
			$o['labels'] = $labels[ (int) $o['id'] ] ?? array();
		}
		unset( $o );
		return $orders;
	}

	/**
	 * Adds display labels for status and payment method.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, mixed>
	 */
	public function with_labels( array $order ): array {
		$gateway                       = $this->gateways->get( (string) $order['payment_method'] );
		$order['status_label']         = OrderStatus::labels()[ $order['status'] ] ?? $order['status'];
		$order['payment_method_title'] = $gateway ? $gateway->title() : $order['payment_method'];
		if ( isset( $order['items'] ) ) {
			$order['downloads'] = zestcart()->downloads->for_order( (int) $order['id'] );
			$order['pay_url']   = \ZestCart\Orders\CheckoutService::payable( $order ) ? \ZestCart\Frontend\PaymentReturn::pay_url( $order ) : null;
			$order['invoice']   = zestcart()->invoices->invoice( (int) $order['id'] );
			// Subscriptions this order started or renews.
			$started                = json_decode( (string) $this->orders->meta( (int) $order['id'], \ZestCart\Subscriptions\Subscriptions::PARENT_META ), true );
			$renews                 = (int) $this->orders->meta( (int) $order['id'], \ZestCart\Subscriptions\Subscriptions::RENEWAL_META );
			$order['subscriptions'] = array(
				'started' => is_array( $started ) ? array_map( 'intval', $started ) : array(),
				'renews'  => $renews ? $renews : null,
			);
			$order['documents']     = array(
				'invoice'      => \ZestCart\Documents\Invoices::admin_url( (int) $order['id'], 'invoice' ),
				'packing_slip' => \ZestCart\Documents\Invoices::admin_url( (int) $order['id'], 'packing-slip' ),
			);
		}
		return $order;
	}
}
