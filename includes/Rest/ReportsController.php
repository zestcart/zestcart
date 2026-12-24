<?php
/**
 * Admin REST: reports and their CSV downloads.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_REST_Request;
use WP_REST_Response;
use ZestCart\Plugin;
use ZestCart\Reports\Reports;
use ZestCart\Support\Currencies;

defined( 'ABSPATH' ) || exit;

/**
 * GET /reports/{sales|products|customers|tax}?from=Y-m-d&to=Y-m-d&interval=day|week|month
 * GET /reports/{type}/export → CSV file (same parameters).
 */
final class ReportsController {

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$args = array(
			'from'     => array(
				'type'    => 'string',
				'pattern' => '^\d{4}-\d{2}-\d{2}$',
			),
			'to'       => array(
				'type'    => 'string',
				'pattern' => '^\d{4}-\d{2}-\d{2}$',
			),
			'interval' => array(
				'type' => 'string',
				'enum' => Reports::INTERVALS,
			),
		);
		$can  = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/reports/(?P<type>sales|products|profit|customers|tax)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get' ),
				'permission_callback' => $can,
				'args'                => $args,
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/reports/(?P<type>sales|products|profit|customers|tax)/export',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'export' ),
				'permission_callback' => $can,
				'args'                => $args,
			)
		);
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_csv' ), 10, 2 );
	}

	/**
	 * The range from the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function range( WP_REST_Request $request ): array {
		return Reports::range( (string) $request['from'], (string) $request['to'], (string) $request['interval'] );
	}

	/**
	 * A report.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function get( WP_REST_Request $request ): WP_REST_Response {
		$r    = $this->range( $request );
		$type = (string) $request['type'];
		$data = match ( $type ) {
			'sales'     => Reports::sales( $r ),
			'products'  => Reports::products( $r ),
			'profit'    => Reports::profit( $r ),
			'customers' => Reports::customers( $r ),
			default     => Reports::tax( $r ),
		};
		return new WP_REST_Response(
			array_merge(
				array(
					'range'    => array(
						'from'      => $r['from'],
						'to'        => $r['to'],
						'interval'  => $r['interval'],
						'days'      => $r['days'],
						'prev_from' => $r['prev_from'],
						'prev_to'   => $r['prev_to'],
					),
					'currency' => Currencies::base(),
				),
				$data
			)
		);
	}

	/**
	 * A report as a CSV download.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function export( WP_REST_Request $request ): WP_REST_Response {
		$r        = $this->range( $request );
		$type     = (string) $request['type'];
		$response = new WP_REST_Response( Reports::to_csv( Reports::csv_rows( $type, $r ) ) );
		$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$response->header( 'Content-Disposition', sprintf( 'attachment; filename="zestcart-%s-%s-to-%s.csv"', $type, $r['from'], $r['to'] ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Sends CSV responses as the file itself rather than a JSON string.
	 *
	 * @param bool  $served Whether the request was already served.
	 * @param mixed $result Response.
	 */
	public function serve_csv( $served, $result ): bool {
		if ( $served || ! $result instanceof WP_REST_Response || 0 !== strpos( (string) ( $result->get_headers()['Content-Type'] ?? '' ), 'text/csv' ) ) {
			return (bool) $served;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file body, not HTML.
		return true;
	}
}
