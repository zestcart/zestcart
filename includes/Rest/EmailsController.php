<?php
/**
 * REST: email settings, preview and test sends (admin).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Emails\Mailer;
use ZestCart\Emails\Template;
use ZestCart\Orders\OrderRepository;
use ZestCart\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET /emails · PUT /emails/settings · POST /emails/{id} ·
 * GET /emails/{id}/preview · POST /emails/{id}/test
 */
final class EmailsController {

	/**
	 * Mailer.
	 *
	 * @var Mailer
	 */
	private Mailer $mailer;

	/**
	 * Orders (for previews).
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Constructor.
	 *
	 * @param Mailer          $mailer Mailer.
	 * @param OrderRepository $orders Orders.
	 */
	public function __construct( Mailer $mailer, OrderRepository $orders ) {
		$this->mailer = $mailer;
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
			'/emails',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/emails/settings',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'save_settings' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/emails/(?P<id>[a-z0-9_]+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/emails/(?P<id>[a-z0-9_]+)/preview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/emails/(?P<id>[a-z0-9_]+)/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * Every email plus the shared settings.
	 */
	public function index(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'settings'          => Template::settings(),
				'layout_overridden' => \ZestCart\Support\Templates::overridden( 'emails/layout.php' ),
				'emails'            => array_values( array_map( static fn( $e ) => $e->to_array(), $this->mailer->all() ) ),
			)
		);
	}

	/**
	 * Saves sender, colour and footer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_settings( WP_REST_Request $request ) {
		$saved = Template::save_settings( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved );
	}

	/**
	 * Saves one email's settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ) {
		$email = $this->mailer->get( (string) $request['id'] );
		if ( ! $email ) {
			return new WP_Error( 'zestcart_not_found', __( 'Email not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$saved = $email->save( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $email->to_array() );
	}

	/**
	 * The email as it would look for the latest order (or a sample one).
	 * Unsaved field values can be passed in `values` to preview while editing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( WP_REST_Request $request ) {
		$built = $this->build( $request );
		return is_wp_error( $built ) ? $built : new WP_REST_Response( $built );
	}

	/**
	 * Sends the preview to an address (default: the signed-in user).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function test( WP_REST_Request $request ) {
		$to = sanitize_email( (string) ( $request['to'] ?? wp_get_current_user()->user_email ) );
		if ( ! is_email( $to ) ) {
			return new WP_Error(
				'zestcart_invalid_email',
				__( 'Enter a valid email address.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => array( 'to' => __( 'Enter a valid email address.', 'zestcart' ) ),
				)
			);
		}
		$built = $this->build( $request );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		$built['subject'] = '[' . __( 'Test', 'zestcart' ) . '] ' . $built['subject'];
		if ( ! $this->mailer->send( array( $to ), $built ) ) {
			return new WP_Error( 'zestcart_mail_failed', __( 'WordPress couldn’t send the email. Check your site’s email setup (an SMTP plugin usually fixes this).', 'zestcart' ), array( 'status' => 502 ) );
		}
		return new WP_REST_Response( array( 'sent_to' => $to ) );
	}

	/**
	 * Builds an email for preview, using unsaved values when given.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{subject: string, html: string, text: string, sample: bool}|WP_Error
	 */
	private function build( WP_REST_Request $request ) {
		$email = $this->mailer->get( (string) $request['id'] );
		if ( ! $email ) {
			return new WP_Error( 'zestcart_not_found', __( 'Email not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$order  = null;
		$latest = $this->orders->list(
			array(
				'per_page' => 1,
				'status'   => 'any',
			)
		)['items'][0] ?? null;
		if ( $latest ) {
			$order = $this->orders->find( (int) $latest['id'] );
		}
		$sample = null === $order;
		$order  = $order ?? $this->sample_order();

		$values = $request['values'];
		if ( is_string( $values ) ) {
			$values = json_decode( $values, true );
		}
		$filter = null;
		if ( is_array( $values ) ) {
			$option = 'zestcart_email_' . $email->id();
			$filter = static fn( $saved ) => array_merge( is_array( $saved ) ? $saved : array(), array_intersect_key( $values, array_flip( array( 'subject', 'heading', 'intro' ) ) ) );
			add_filter( "option_{$option}", $filter );
			add_filter( "default_option_{$option}", $filter );
		}
		$args = array(
			'amount' => (int) $order['total'],
			'reason' => __( 'Item returned', 'zestcart' ),
			'note'   => __( 'Your parcel left our warehouse today. Tracking: ZC123456789IN', 'zestcart' ),
		);
		if ( $email instanceof \ZestCart\Emails\CartReminder ) {
			$args = array(
				'items'           => array_map(
					static fn( $i ) => array(
						'name'          => $i['name'],
						'variant_label' => $i['variant_label'],
						'quantity'      => $i['quantity'],
						'unit_price'    => $i['unit_price'],
						'image'         => $i['image'],
					),
					$order['items']
				),
				'subtotal'        => (int) $order['subtotal'],
				'currency'        => (string) $order['currency'],
				'recover_url'     => home_url( '/' ),
				'unsubscribe_url' => home_url( '/' ),
				'coupon'          => 'cart_reminder_3' === $email->id() && \ZestCart\Cart\AbandonedCarts::settings()['coupon'] ? array(
					'code'    => 'BACK-SAMPLE1',
					'label'   => '10%',
					'expires' => wp_date( (string) get_option( 'date_format' ), time() + 7 * DAY_IN_SECONDS ),
				) : null,
			);
		}
		if ( $email instanceof \ZestCart\Emails\StockEmail ) {
			$product = $order['items'][0] ?? array();
			$args    = array(
				'product_name' => (string) ( $product['name'] ?? __( 'Sample product', 'zestcart' ) ),
				'sku'          => (string) ( $product['sku'] ?? '' ),
				'stock'        => 'low_stock' === $email->id() ? 3 : 0,
				'edit_url'     => admin_url( 'admin.php?page=zestcart-products' ),
			);
		}
		$built = $email->build( $order, $args );
		if ( $filter ) {
			remove_filter( 'option_zestcart_email_' . $email->id(), $filter );
			remove_filter( 'default_option_zestcart_email_' . $email->id(), $filter );
		}
		return $built + array( 'sample' => $sample );
	}

	/**
	 * A believable order for previews before the first sale.
	 *
	 * @return array<string, mixed>
	 */
	private function sample_order(): array {
		$currency = (string) zestcart()->settings->get( 'currency' );
		$address  = array(
			'first_name' => 'Asha',
			'last_name'  => 'Rao',
			'company'    => '',
			'line1'      => '12 Ridge Road',
			'line2'      => '',
			'city'       => 'Pune',
			'state'      => 'MH',
			'postcode'   => '411001',
			'country'    => 'IN',
			'phone'      => '',
			'email'      => 'asha@example.com',
		);
		return array(
			'id'                   => 0,
			'number'               => '1001',
			'status'               => 'processing',
			'email'                => 'asha@example.com',
			'currency'             => $currency,
			'subtotal'             => 249800,
			'discount_total'       => 0,
			'shipping_total'       => 0,
			'tax_total'            => 0,
			'total'                => 249800,
			'refunded_total'       => 0,
			'payment_method'       => 'cod',
			'shipping_method'      => __( 'Standard delivery', 'zestcart' ),
			'customer_note'        => '',
			'created_at'           => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'items'                => array(
				array(
					'name'          => __( 'Sample product', 'zestcart' ),
					'variant_label' => '',
					'unit_price'    => 124900,
					'quantity'      => 2,
					'subtotal'      => 249800,
					'total'         => 249800,
				),
			),
			'billing'              => $address,
			'shipping'             => $address,
			'tax_lines'            => array(),
			'coupons'              => array(),
			'payment_instructions' => '',
			'order_key'            => '',
		);
	}
}
