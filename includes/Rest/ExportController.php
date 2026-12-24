<?php
/**
 * Admin REST: CSV exports of orders and customers.
 *
 * GET /orders/export?status=&from=&to=  → every matching order, one row each.
 * GET /customers/export                  → every customer.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Reports\Reports;
use ZestCart\Support\Currencies;

defined( 'ABSPATH' ) || exit;

/**
 * Exports for store managers. Files open in Excel, Numbers and Google Sheets (UTF-8 with a BOM);
 * cells that would run as formulas are defused. ReportsController sends them as files.
 */
final class ExportController {

	/** Orders read per database round. */
	private const BATCH = 200;

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/orders/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'orders' ),
				'permission_callback' => $can,
				'args'                => array(
					'status' => array(
						'type'    => 'string',
						'default' => 'any',
					),
					'from'   => array(
						'type'    => 'string',
						'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
						'default' => '',
					),
					'to'     => array(
						'type'    => 'string',
						'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/customers/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'customers' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * A CSV file response.
	 *
	 * @param array<int, array<int, string|int|float>> $rows Rows, header first.
	 * @param string                                   $name File name without .csv.
	 */
	private static function file( array $rows, string $name ): WP_REST_Response {
		$response = new WP_REST_Response( Reports::to_csv( $rows ) );
		$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="' . sanitize_file_name( $name ) . '.csv"' );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * An address as one cell.
	 *
	 * @param mixed $a Address.
	 */
	private static function address( $a ): string {
		if ( ! is_array( $a ) ) {
			return '';
		}
		$parts = array( $a['company'] ?? '', $a['line1'] ?? '', $a['line2'] ?? '', $a['city'] ?? '', $a['state'] ?? '', $a['postcode'] ?? '', $a['country'] ?? '' );
		return implode( ', ', array_filter( array_map( 'strval', $parts ), static fn( $p ) => '' !== trim( $p ) ) );
	}

	/**
	 * Minor units → "1234.50" in a currency.
	 *
	 * @param int    $minor    Amount.
	 * @param string $currency Currency.
	 */
	private static function money( int $minor, string $currency ): string {
		$dec = Currencies::decimals( $currency );
		return number_format( $minor / ( 10 ** $dec ), $dec, '.', '' );
	}

	/**
	 * GET /orders/export.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function orders( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		$status = (string) $request['status'];
		if ( 'any' !== $status && '' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = sanitize_key( $status );
		}
		if ( '' !== (string) $request['from'] ) {
			$where[]  = 'created_at >= %s';
			$params[] = get_gmt_from_date( $request['from'] . ' 00:00:00' );
		}
		if ( '' !== (string) $request['to'] ) {
			$where[]  = 'created_at <= %s';
			$params[] = get_gmt_from_date( $request['to'] . ' 23:59:59' );
		}
		$sql = "SELECT id FROM {$wpdb->prefix}zestcart_orders WHERE " . implode( ' AND ', $where ) . ' ORDER BY id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- conditions are fixed strings with placeholders.
		$ids = $params ? $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_col( $sql );

		$labels = \ZestCart\Orders\OrderStatus::labels();
		$rows   = array(
			array(
				__( 'Order', 'zestcart' ),
				__( 'Date', 'zestcart' ),
				__( 'Status', 'zestcart' ),
				__( 'First name', 'zestcart' ),
				__( 'Last name', 'zestcart' ),
				__( 'Email', 'zestcart' ),
				__( 'Phone', 'zestcart' ),
				__( 'Billing address', 'zestcart' ),
				__( 'Shipping address', 'zestcart' ),
				__( 'Items', 'zestcart' ),
				__( 'Coupons', 'zestcart' ),
				__( 'Payment method', 'zestcart' ),
				__( 'Payment reference', 'zestcart' ),
				__( 'Currency', 'zestcart' ),
				__( 'Subtotal', 'zestcart' ),
				__( 'Discount', 'zestcart' ),
				__( 'Delivery', 'zestcart' ),
				__( 'Tax', 'zestcart' ),
				__( 'Total', 'zestcart' ),
				__( 'Refunded', 'zestcart' ),
				__( 'Delivery method', 'zestcart' ),
				__( 'Tracking', 'zestcart' ),
				__( 'Customer note', 'zestcart' ),
			),
		);
		foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
			foreach ( $chunk as $id ) {
				$o = zestcart()->orders->find( (int) $id );
				if ( ! $o ) {
					continue;
				}
				$cur      = (string) $o['currency'];
				$billing  = (array) ( $o['billing'] ?? array() );
				$items    = array_map( static fn( $i ) => $i['name'] . ' × ' . $i['quantity'], (array) ( $o['items'] ?? array() ) );
				$coupons  = array_map( static fn( $c ) => is_array( $c ) ? (string) ( $c['code'] ?? '' ) : (string) $c, (array) ( $o['coupons'] ?? array() ) );
				$tracking = array_map( static fn( $s ) => trim( $s['carrier_name'] . ' ' . $s['number'] ), zestcart()->shipments->for_order( (int) $o['id'] ) );
				$rows[]   = array(
					(string) $o['number'],
					wp_date( 'Y-m-d H:i', (int) strtotime( (string) $o['created_at'] ) ),
					$labels[ $o['status'] ] ?? $o['status'],
					(string) ( $billing['first_name'] ?? '' ),
					(string) ( $billing['last_name'] ?? '' ),
					(string) $o['email'],
					(string) ( $billing['phone'] ?? '' ),
					self::address( $o['billing'] ?? null ),
					self::address( $o['shipping'] ?? null ),
					implode( '; ', $items ),
					implode( ', ', array_filter( $coupons ) ),
					(string) $o['payment_method'],
					(string) $o['payment_reference'],
					$cur,
					self::money( (int) $o['subtotal'], $cur ),
					self::money( (int) $o['discount_total'], $cur ),
					self::money( (int) $o['shipping_total'], $cur ),
					self::money( (int) $o['tax_total'], $cur ),
					self::money( (int) $o['total'], $cur ),
					self::money( (int) $o['refunded_total'], $cur ),
					(string) $o['shipping_method'],
					implode( '; ', $tracking ),
					(string) ( $o['customer_note'] ?? '' ),
				);
			}
		}
		$suffix = '' !== (string) $request['from'] || '' !== (string) $request['to'] ? '-' . ( $request['from'] ? $request['from'] : 'start' ) . '-to-' . ( $request['to'] ? $request['to'] : wp_date( 'Y-m-d' ) ) : '-' . wp_date( 'Y-m-d' );
		return self::file( $rows, 'zestcart-orders' . $suffix );
	}

	/**
	 * GET /customers/export.
	 */
	public function customers(): WP_REST_Response {
		global $wpdb;
		$base   = Currencies::base();
		$rows   = array(
			array(
				__( 'First name', 'zestcart' ),
				__( 'Last name', 'zestcart' ),
				__( 'Email', 'zestcart' ),
				__( 'Phone', 'zestcart' ),
				__( 'Billing address', 'zestcart' ),
				__( 'Orders', 'zestcart' ),
				/* translators: %s: currency code. */
				sprintf( __( 'Total spent (%s)', 'zestcart' ), $base ),
				__( 'Last order', 'zestcart' ),
				__( 'Customer since', 'zestcart' ),
				__( 'Account', 'zestcart' ),
				__( 'Marketing emails', 'zestcart' ),
			),
		);
		$offset = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, Universal.Operators.DisallowShortTernary.Found
			$batch = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zestcart_customers ORDER BY id LIMIT %d OFFSET %d", self::BATCH, $offset ), ARRAY_A ) ?: array();
			foreach ( $batch as $c ) {
				$rows[] = array(
					(string) $c['first_name'],
					(string) $c['last_name'],
					(string) $c['email'],
					(string) $c['phone'],
					self::address( json_decode( (string) $c['billing_address'], true ) ),
					(int) $c['order_count'],
					self::money( (int) $c['total_spent'], $base ),
					$c['last_order_at'] ? wp_date( 'Y-m-d', (int) strtotime( (string) $c['last_order_at'] . ' UTC' ) ) : '',
					wp_date( 'Y-m-d', (int) strtotime( (string) $c['created_at'] . ' UTC' ) ),
					$c['user_id'] ? __( 'Yes', 'zestcart' ) : __( 'No', 'zestcart' ),
					$c['marketing_opt_in'] ? __( 'Yes', 'zestcart' ) : __( 'No', 'zestcart' ),
				);
			}
			$offset += self::BATCH;
			$more    = count( $batch ) === self::BATCH;
		} while ( $more );
		return self::file( $rows, 'zestcart-customers-' . wp_date( 'Y-m-d' ) );
	}
}
