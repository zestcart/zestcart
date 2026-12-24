<?php
/**
 * REST: shipping zones and tax rates (admin).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Shipping\ShippingService;
use ZestCart\Support\Address;
use ZestCart\Support\Countries;
use ZestCart\Tax\TaxService;

defined( 'ABSPATH' ) || exit;

/**
 * GET/PUT /shipping, GET/PUT /tax
 */
final class ShippingTaxController {

	/**
	 * Shipping.
	 *
	 * @var ShippingService
	 */
	private ShippingService $shipping;

	/**
	 * Tax.
	 *
	 * @var TaxService
	 */
	private TaxService $tax;

	/**
	 * Constructor.
	 *
	 * @param ShippingService $shipping Shipping.
	 * @param TaxService      $tax      Tax.
	 */
	public function __construct( ShippingService $shipping, TaxService $tax ) {
		$this->shipping = $shipping;
		$this->tax      = $tax;
	}

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/shipping',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_shipping' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'put_shipping' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/tax',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_tax' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'put_tax' ),
					'permission_callback' => $can,
				),
			)
		);
	}

	/**
	 * Zones, "Everywhere else", method types, and the lists the editor needs.
	 */
	public function get_shipping(): WP_REST_Response {
		return new WP_REST_Response(
			$this->shipping->config() + array(
				'types'     => array_values( array_map( static fn( $t ) => $t->to_array(), $this->shipping->types()->all() ) ),
				'countries' => Countries::all(),
				'states'    => Address::states(),
			)
		);
	}

	/**
	 * Saves zones and methods.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function put_shipping( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send JSON.', 'zestcart' ), array( 'status' => 400 ) );
		}
		$result = $this->shipping->save( $body );
		return is_wp_error( $result ) ? $result : $this->get_shipping();
	}

	/**
	 * Tax rates with percentages, plus classes.
	 */
	public function get_tax(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'rates'   => array_map(
					static function ( array $r ): array {
						$r['rate'] = $r['rate'] / 10000;
						return $r;
					},
					$this->tax->rows()
				),
				'classes' => TaxService::class_labels(),
				'gst'     => array(
					'gstin'  => \ZestCart\Tax\IndiaGst::gstin(),
					'active' => \ZestCart\Tax\IndiaGst::active(),
					'rate'   => \ZestCart\Tax\IndiaGst::RATE,
				),
			)
		);
	}

	/**
	 * Saves tax rates.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function put_tax( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ( ! isset( $body['gstin'] ) && ( ! isset( $body['rates'] ) || ! is_array( $body['rates'] ) ) ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return new WP_Error( 'zestcart_invalid_body', __( 'Send { rates: [...] }.', 'zestcart' ), array( 'status' => 400 ) );
		}
		if ( isset( $body['gstin'] ) ) {
			$saved = \ZestCart\Tax\IndiaGst::save( (string) $body['gstin'] );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			if ( ! isset( $body['rates'] ) ) {
				return $this->get_tax();
			}
		}
		$result = $this->tax->save( (array) $body['rates'] );
		return is_wp_error( $result ) ? $result : $this->get_tax();
	}
}
