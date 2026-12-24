<?php
/**
 * REST: dashboard overview.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Rest;

use WP_REST_Response;
use ZestCart\Plugin;
use ZestCart\Support\Currencies;

defined( 'ABSPATH' ) || exit;

/**
 * GET /zestcart/v1/overview — the numbers on the Dashboard, read straight from ZestCart's tables.
 */
final class OverviewController {

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			SettingsController::NAMESPACE,
			'/overview',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get' ),
				'permission_callback' => static fn(): bool => current_user_can( Plugin::CAPABILITY ),
			)
		);
	}

	/**
	 * Today's sales, orders waiting to ship, low-stock products, and catalogue size.
	 */
	public function get(): WP_REST_Response {
		global $wpdb;

		$currency = (string) zestcart()->settings->get( 'currency' );
		$orders   = $wpdb->prefix . 'zestcart_orders';
		$products = $wpdb->prefix . 'zestcart_products';

		// "Today" in the site's timezone, converted to the UTC range stored in the table.
		$start = get_gmt_from_date( wp_date( 'Y-m-d 00:00:00' ) );
		$end   = get_gmt_from_date( wp_date( 'Y-m-d 23:59:59' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own tables, values prepared.
		// Orders in other currencies count at the rate they were placed at.
		$sales_today = Currencies::sum_in_base(
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT currency, SUM((total - refunded_total) / exchange_rate) AS s FROM {$orders}
					 WHERE status IN ('processing','completed') AND created_at BETWEEN %s AND %s GROUP BY currency",
					$start,
					$end
				),
				ARRAY_A
			)
		);

		$to_fulfil = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$orders} WHERE status = 'processing'" );
		$on_hold   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$orders} WHERE status = 'on-hold'" );
		$awaiting  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$orders} WHERE status = 'pending' AND created_via = 'admin'" );

		$orders_today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$orders} WHERE status IN ('processing','completed','on-hold') AND created_at BETWEEN %s AND %s", $start, $end ) );
		$week_start   = get_gmt_from_date( wp_date( 'Y-m-d 00:00:00', strtotime( '-6 days' ) ) );
		$sales_week   = Currencies::sum_in_base(
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT currency, SUM((total - refunded_total) / exchange_rate) AS s FROM {$orders}
					 WHERE status IN ('processing','completed') AND created_at BETWEEN %s AND %s GROUP BY currency",
					$week_start,
					$end
				),
				ARRAY_A
			)
		);

		$low_rows  = $wpdb->get_results(
			"SELECT id, name, stock_quantity FROM {$products}
			 WHERE status = 'active' AND manage_stock = 1
			 AND stock_quantity <= COALESCE(low_stock_threshold, 5)
			 ORDER BY stock_quantity ASC, name LIMIT 5",
			ARRAY_A
		);
		$low_stock = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$products}
			 WHERE status = 'active' AND manage_stock = 1
			 AND stock_quantity <= COALESCE(low_stock_threshold, 5)"
		);

		$late_payments = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zestcart_order_meta m JOIN {$orders} o ON o.id = m.object_id WHERE m.meta_key = '_late_payment' AND o.status = 'cancelled'" );

		$product_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$products} WHERE status <> 'archived'" );
		$order_count   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$orders}" );
		// phpcs:enable

		$recent = zestcart()->orders->list(
			array(
				'per_page' => 6,
				'status'   => 'any',
			)
		)['items'];

		return new WP_REST_Response(
			array(
				'panels'        => zestcart()->panels->render( 'dashboard.cards' ),
				'currency'      => $currency,
				'sales_today'   => $sales_today,
				'to_fulfil'     => $to_fulfil,
				'low_stock'     => $low_stock,
				'low_items'     => array_map(
					static fn( $r ) => array(
						'id'    => (int) $r['id'],
						'name'  => $r['name'],
						'stock' => (int) $r['stock_quantity'],
					),
					$low_rows ?: array() // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
				),
				'orders_today'  => $orders_today,
				'sales_week'    => $sales_week,
				'on_hold'       => $on_hold,
				'awaiting'      => $awaiting,
				'late_payments' => $late_payments,
				'product_count' => $product_count,
				'order_count'   => $order_count,
				'recent'        => array_map(
					static fn( $o ) => array(
						'id'         => $o['id'],
						'number'     => $o['number'],
						'status'     => $o['status'],
						'customer'   => '' !== $o['customer'] ? $o['customer'] : $o['email'],
						'total'      => $o['total'],
						'currency'   => $o['currency'],
						'created_at' => $o['created_at'],
					),
					$recent
				),
				'checklist'     => \ZestCart\Admin\Onboarding::checklist(),
				'onboarding'    => \ZestCart\Admin\Onboarding::state(),
			)
		);
	}
}
