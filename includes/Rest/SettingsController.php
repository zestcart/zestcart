<?php
/**
 * REST: settings.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use ZestCart\Plugin;
use ZestCart\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET/POST /zestcart/v1/settings
 */
final class SettingsController {

	public const NAMESPACE = 'zestcart/v1';

	/**
	 * Settings store.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings store.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/cart-drawer',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_cart_drawer' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_cart_drawer' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/currencies',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static fn() => rest_ensure_response( \ZestCart\Support\Currencies::to_array() ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_currencies' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/currencies/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'refresh_currencies' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/invoices/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_invoice_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_invoice_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/checkout-fields',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_checkout_fields' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_checkout_fields' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * Only store managers.
	 */
	public function can_manage(): bool {
		return current_user_can( Plugin::CAPABILITY );
	}

	/**
	 * Returns all settings.
	 */
	public function get(): WP_REST_Response {
		return new WP_REST_Response( $this->settings->all() );
	}

	/**
	 * Saves a partial update.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		// get_json_params() returns null for a non-JSON body, despite its docblock.
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send settings as a JSON object.', 'zestcart' ), array( 'status' => 400 ) );
		}

		$result = $this->settings->update( $body );
		if ( is_wp_error( $result ) ) {
			$fields = array();
			foreach ( $result->get_error_codes() as $code ) {
				$data = $result->get_error_data( $code );
				if ( is_array( $data ) && isset( $data['field'] ) ) {
					$fields[ $data['field'] ] = $result->get_error_message( $code );
				}
			}
			return new WP_Error(
				'zestcart_invalid_settings',
				__( 'Some settings need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $fields,
				)
			);
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Checkout fields with their labels.
	 */
	public function get_checkout_fields(): \WP_REST_Response {
		$core = array();
		foreach ( \ZestCart\Orders\CheckoutFields::core_fields() as $key => $def ) {
			$core[] = array(
				'key'   => $key,
				'label' => $def['label'],
				'modes' => $def['modes'],
			);
		}
		return new \WP_REST_Response( \ZestCart\Orders\CheckoutFields::get() + array( 'core_fields' => $core ) );
	}

	/**
	 * Saves checkout fields.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function put_checkout_fields( \WP_REST_Request $request ) {
		$saved = \ZestCart\Orders\CheckoutFields::save( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : $this->get_checkout_fields();
	}

	/**
	 * Invoice settings, the next number, and the checkout fields a buyer's tax number could come from.
	 */
	public function get_invoice_settings(): \WP_REST_Response {
		$fields = array();
		foreach ( \ZestCart\Orders\CheckoutFields::get()['custom'] as $f ) {
			$fields[] = array(
				'value' => $f['key'],
				'label' => $f['label'],
			);
		}
		return new \WP_REST_Response(
			\ZestCart\Documents\Invoices::settings() + array(
				'next_number'   => \ZestCart\Documents\Invoices::last_number() + 1,
				'custom_fields' => $fields,
			)
		);
	}

	/**
	 * Saves invoice settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function put_invoice_settings( \WP_REST_Request $request ) {
		$saved = \ZestCart\Documents\Invoices::save_settings( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : $this->get_invoice_settings();
	}

	/**
	 * Slide-out cart settings, with the suggested product's name.
	 */
	public function get_cart_drawer(): \WP_REST_Response {
		$s       = \ZestCart\Frontend\CartDrawer::settings();
		$product = $s['bump_product_id'] ? zestcart()->products->find( $s['bump_product_id'] ) : null;
		return new \WP_REST_Response(
			$s + array(
				'bump_product' => $product ? array(
					'id'   => (int) $product['id'],
					'name' => (string) $product['name'],
				) : null,
			)
		);
	}

	/**
	 * Saves slide-out cart settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function put_cart_drawer( \WP_REST_Request $request ) {
		$saved = \ZestCart\Frontend\CartDrawer::save( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : $this->get_cart_drawer();
	}

	/**
	 * Saves the currencies shoppers can pick.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function put_currencies( \WP_REST_Request $request ) {
		$saved = \ZestCart\Support\Currencies::save( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : rest_ensure_response( \ZestCart\Support\Currencies::to_array() );
	}

	/**
	 * Fetches exchange rates now.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_currencies() {
		$done = \ZestCart\Support\Currencies::refresh();
		return is_wp_error( $done ) ? new \WP_Error( $done->get_error_code(), $done->get_error_message(), array( 'status' => 502 ) ) : rest_ensure_response( \ZestCart\Support\Currencies::to_array() );
	}
}
