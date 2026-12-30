<?php
/**
 * Reports: sales over time, products, customers and tax, for a date range.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Reports;

use DateTimeImmutable;
use ZestCart\Orders\OrderStatus;
use ZestCart\Support\Currencies;
use ZestCart\Support\Sql;

defined( 'ABSPATH' ) || exit;

/**
 * Counts orders that are paid or being handled (OrderStatus::counted(): processing,
 * completed, on hold), by the date they were placed, in the store's timezone.
 *
 * Money is in the store currency: each order converts at the rate it was placed at,
 * so the SQL sums `amount / exchange_rate` per currency and Currencies::sum_in_base()
 * fixes the decimal places.
 *
 * - Gross sales: item prices × quantity, before discounts.
 * - Net sales: gross − discounts − refunds, excluding tax (when prices include tax, the
 *   items' tax is taken out). Delivery isn't part of it.
 * - Total: what customers paid, tax and delivery included, minus refunds.
 * Refunds count on the date of the order they belong to.
 * - Profit: net sales of items that had a cost price when ordered, minus that cost. Each order
 *   item keeps the product's cost from the moment it was ordered (zestcart_order_items.unit_cost,
 *   always in the store currency), so changing a cost later doesn't rewrite the past.
 */
final class Reports {

	public const INTERVALS = array( 'day', 'week', 'month' );
	public const TYPES     = array( 'sales', 'products', 'profit', 'customers', 'tax' );

	/**
	 * Normalises a request: dates (Y-m-d, store timezone), interval and the previous period.
	 *
	 * @param string $from     First day.
	 * @param string $to       Last day.
	 * @param string $interval day|week|month, or '' to pick one from the range.
	 * @return array{from: string, to: string, interval: string, days: int, start: string, end: string, offset: int, prev_from: string, prev_to: string}
	 */
	public static function range( string $from, string $to, string $interval = '' ): array {
		$tz    = wp_timezone();
		$today = new DateTimeImmutable( 'today', $tz );
		$f     = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $tz );
		$t     = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $tz );
		$t     = $t ? $t : $today;
		$f     = $f ? $f : $t->modify( '-29 days' );
		if ( $f > $t ) {
			list( $f, $t ) = array( $t, $f );
		}
		if ( $f < $t->modify( '-3 years' ) ) {
			$f = $t->modify( '-3 years' ); // Keeps a report to a sane number of buckets.
		}
		$days = (int) $f->diff( $t )->days + 1;
		if ( ! in_array( $interval, self::INTERVALS, true ) ) {
			$interval = $days <= 45 ? 'day' : ( $days <= 200 ? 'week' : 'month' );
		}
		$prev_to   = $f->modify( '-1 day' );
		$prev_from = $prev_to->modify( '-' . ( $days - 1 ) . ' days' );

		return array(
			'from'      => $f->format( 'Y-m-d' ),
			'to'        => $t->format( 'Y-m-d' ),
			'interval'  => $interval,
			'days'      => $days,
			// UTC bounds for the query, and the offset that turns stored UTC into store time.
			'start'     => gmdate( 'Y-m-d H:i:s', $f->getTimestamp() ),
			'end'       => gmdate( 'Y-m-d H:i:s', $t->modify( '+1 day' )->getTimestamp() - 1 ),
			'offset'    => $f->getOffset(),
			'prev_from' => $prev_from->format( 'Y-m-d' ),
			'prev_to'   => $prev_to->format( 'Y-m-d' ),
		);
	}

	/**
	 * The `status IN (…)` list, already escaped.
	 */
	private static function counted_sql(): string {
		return Sql::marks( OrderStatus::counted(), '%s' );
	}

	/**
	 * The values for counted_sql()'s placeholders, followed by $more.
	 *
	 * @param int   $times How many times the list appears in the query.
	 * @param mixed ...$more Values for the placeholders after it.
	 * @return list<mixed>
	 */
	private static function counted_args( int $times, ...$more ): array {
		$statuses = Sql::values( OrderStatus::counted(), '%s' );
		return array_merge( ...array_merge( array_fill( 0, $times, $statuses ), array( $more ) ) );
	}

	/**
	 * SQL for the bucket a stored UTC time falls in, with placeholders, and their values.
	 *
	 * @param string $interval day|week|month.
	 * @param int    $offset   Seconds from UTC.
	 * @param string $column   Column.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private static function bucket_sql( string $interval, int $offset, string $column ): array {
		$local = $column . ' + INTERVAL %d SECOND'; // $column is one of ours, never input.
		if ( 'month' === $interval ) {
			return array( "DATE_FORMAT($local, %s)", array( $offset, '%Y-%m-01' ) );
		}
		if ( 'week' === $interval ) {
			return array( "DATE_SUB(DATE($local), INTERVAL WEEKDAY($local) DAY)", array( $offset, $offset ) ); // Weeks start on Monday.
		}
		return array( "DATE($local)", array( $offset ) );
	}

	/**
	 * Every bucket in the range, so quiet days show as zero rather than disappearing.
	 *
	 * @param array<string, mixed> $r Range.
	 * @return array<int, string>
	 */
	private static function buckets( array $r ): array {
		$tz  = wp_timezone();
		$cur = new DateTimeImmutable( $r['from'], $tz );
		$end = new DateTimeImmutable( $r['to'], $tz );
		if ( 'week' === $r['interval'] ) {
			$cur = $cur->modify( '-' . ( (int) $cur->format( 'N' ) - 1 ) . ' days' );
		} elseif ( 'month' === $r['interval'] ) {
			$cur = $cur->modify( 'first day of this month' );
		}
		$out  = array();
		$step = array(
			'day'   => '+1 day',
			'week'  => '+1 week',
			'month' => '+1 month',
		)[ $r['interval'] ];
		for ( $n = 0; $cur <= $end && $n < 1200; $n++ ) {
			$out[] = $cur->format( 'Y-m-d' );
			$cur   = $cur->modify( $step );
		}
		return $out;
	}

	/**
	 * Sums SQL rows (grouped by currency, values already divided by the rate) into store-currency minor units.
	 *
	 * @param array<int, array<string, mixed>> $rows   Rows with `currency` and the metric columns.
	 * @param array<int, string>               $fields Metric columns.
	 * @return array<string, int>
	 */
	private static function to_base( array $rows, array $fields ): array {
		$out = array();
		foreach ( $fields as $f ) {
			$out[ $f ] = Currencies::sum_in_base(
				array_map(
					static fn( $r ) => array(
						'currency' => (string) $r['currency'],
						's'        => $r[ $f ],
					),
					$rows
				)
			);
		}
		return $out;
	}

	/**
	 * Headline numbers for a range.
	 *
	 * @param string $start UTC start.
	 * @param string $end   UTC end.
	 * @return array<string, int|float>
	 */
	private static function totals( string $start, string $end ): array {
		global $wpdb;
		$p  = $wpdb->prefix;
		$in = self::counted_sql();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and placeholders only (Sql::marks); every value is passed to prepare().
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT currency, COUNT(*) AS n, SUM(total / exchange_rate) AS total, SUM(tax_total / exchange_rate) AS tax,
				 SUM(shipping_total / exchange_rate) AS shipping, SUM(discount_total / exchange_rate) AS discount, SUM(refunded_total / exchange_rate) AS refunds
				 FROM {$p}zestcart_orders WHERE status IN ($in) AND created_at BETWEEN %s AND %s GROUP BY currency",
				self::counted_args( 1, $start, $end )
			),
			ARRAY_A
		);
		$items  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.currency, SUM(i.quantity) AS units, SUM(i.subtotal / o.exchange_rate) AS gross,
				 SUM((i.subtotal - i.discount_total - IF(o.prices_include_tax = 1, i.tax_total, 0)) / o.exchange_rate) AS goods
				 FROM {$p}zestcart_order_items i JOIN {$p}zestcart_orders o ON o.id = i.order_id
				 WHERE i.type = 'product' AND o.status IN ($in) AND o.created_at BETWEEN %s AND %s GROUP BY o.currency",
				self::counted_args( 1, $start, $end )
			),
			ARRAY_A
		);
		// phpcs:enable
		$m     = self::to_base( $orders, array( 'total', 'tax', 'shipping', 'discount', 'refunds' ) );
		$g     = self::to_base( $items, array( 'gross', 'goods' ) );
		$count = (int) array_sum( array_column( $orders, 'n' ) );
		return array(
			'orders'    => $count,
			'items'     => (int) array_sum( array_column( $items, 'units' ) ),
			'gross'     => $g['gross'],
			'discounts' => $m['discount'],
			'refunds'   => $m['refunds'],
			'net'       => $g['goods'] - $m['refunds'],
			'shipping'  => $m['shipping'],
			'tax'       => $m['tax'],
			'total'     => $m['total'] - $m['refunds'],
			'average'   => $count ? (int) round( ( $m['total'] - $m['refunds'] ) / $count ) : 0,
		);
	}

	/**
	 * Sales: headline numbers (with the previous period) and one row per day/week/month.
	 *
	 * @param array<string, mixed> $r Range from self::range().
	 * @return array<string, mixed>
	 */
	public static function sales( array $r ): array {
		global $wpdb;
		$p                        = $wpdb->prefix;
		$in                       = self::counted_sql();
		[ $bucket, $bucket_args ] = self::bucket_sql( $r['interval'], (int) $r['offset'], 'o.created_at' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and placeholders only (Sql::marks); every value is passed to prepare().
		$orders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT $bucket AS b, o.currency, COUNT(*) AS n, SUM(o.total / o.exchange_rate) AS total, SUM(o.tax_total / o.exchange_rate) AS tax,
				 SUM(o.shipping_total / o.exchange_rate) AS shipping, SUM(o.discount_total / o.exchange_rate) AS discount, SUM(o.refunded_total / o.exchange_rate) AS refunds
				 FROM {$p}zestcart_orders o WHERE o.status IN ($in) AND o.created_at BETWEEN %s AND %s GROUP BY b, o.currency",
				array_merge( $bucket_args, self::counted_args( 1, $r['start'], $r['end'] ) )
			),
			ARRAY_A
		);
		$items  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT $bucket AS b, o.currency, SUM(i.quantity) AS units, SUM(i.subtotal / o.exchange_rate) AS gross,
				 SUM((i.subtotal - i.discount_total - IF(o.prices_include_tax = 1, i.tax_total, 0)) / o.exchange_rate) AS goods
				 FROM {$p}zestcart_order_items i JOIN {$p}zestcart_orders o ON o.id = i.order_id
				 WHERE i.type = 'product' AND o.status IN ($in) AND o.created_at BETWEEN %s AND %s GROUP BY b, o.currency",
				array_merge( $bucket_args, self::counted_args( 1, $r['start'], $r['end'] ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		$by = static function ( array $rows ): array {
			$out = array();
			foreach ( $rows as $row ) {
				$out[ (string) $row['b'] ][] = $row;
			}
			return $out;
		};
		$o  = $by( $orders );
		$i  = $by( $items );

		$rows = array();
		foreach ( self::buckets( $r ) as $b ) {
			$m      = self::to_base( $o[ $b ] ?? array(), array( 'total', 'tax', 'shipping', 'discount', 'refunds' ) );
			$g      = self::to_base( $i[ $b ] ?? array(), array( 'gross', 'goods' ) );
			$rows[] = array(
				'date'      => $b,
				'orders'    => (int) array_sum( array_column( $o[ $b ] ?? array(), 'n' ) ),
				'items'     => (int) array_sum( array_column( $i[ $b ] ?? array(), 'units' ) ),
				'gross'     => $g['gross'],
				'discounts' => $m['discount'],
				'refunds'   => $m['refunds'],
				'net'       => $g['goods'] - $m['refunds'],
				'shipping'  => $m['shipping'],
				'tax'       => $m['tax'],
				'total'     => $m['total'] - $m['refunds'],
			);
		}

		$prev = self::range( $r['prev_from'], $r['prev_to'], $r['interval'] );
		return array(
			'totals'   => self::totals( $r['start'], $r['end'] ),
			'previous' => self::totals( $prev['start'], $prev['end'] ),
			'rows'     => $rows,
		);
	}

	/**
	 * Products: units sold and net sales per product (variants rolled up), best sellers first.
	 *
	 * @param array<string, mixed> $r     Range.
	 * @param int                  $limit Rows (0 for all, e.g. for CSV).
	 * @return array<string, mixed>
	 */
	public static function products( array $r, int $limit = 50 ): array {
		global $wpdb;
		$p  = $wpdb->prefix;
		$in = self::counted_sql();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and placeholders only (Sql::marks); every value is passed to prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.product_id, o.currency, MAX(i.name) AS name, MAX(pr.sku) AS sku, MAX(pr.name) AS current_name, SUM(i.quantity) AS units,
				 COUNT(DISTINCT o.id) AS orders, SUM((i.subtotal - i.discount_total - IF(o.prices_include_tax = 1, i.tax_total, 0)) / o.exchange_rate) AS net
				 FROM {$p}zestcart_order_items i JOIN {$p}zestcart_orders o ON o.id = i.order_id LEFT JOIN {$p}zestcart_products pr ON pr.id = i.product_id
				 WHERE i.type = 'product' AND o.status IN ($in) AND o.created_at BETWEEN %s AND %s
				 GROUP BY i.product_id, o.currency",
				self::counted_args( 1, $r['start'], $r['end'] )
			),
			ARRAY_A
		);
		// phpcs:enable
		$products = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['product_id'] ?? 'x' );
			if ( ! isset( $products[ $key ] ) ) {
				$products[ $key ] = array(
					'product_id' => null === $row['product_id'] ? null : (int) $row['product_id'],
					'name'       => (string) ( $row['current_name'] ?? $row['name'] ),
					'sku'        => (string) ( $row['sku'] ?? '' ),
					'units'      => 0,
					'orders'     => 0,
					'net'        => 0,
				);
			}
			$products[ $key ]['units']  += (int) $row['units'];
			$products[ $key ]['orders'] += (int) $row['orders'];
			$products[ $key ]['net']    += Currencies::sum_in_base(
				array(
					array(
						'currency' => (string) $row['currency'],
						's'        => $row['net'],
					),
				)
			);
		}
		$products = array_values( $products );
		usort( $products, static fn( $a, $b ) => array( $b['net'], $b['units'] ) <=> array( $a['net'], $a['units'] ) );
		$net = (int) array_sum( array_column( $products, 'net' ) );
		foreach ( $products as $k => $row ) {
			$products[ $k ]['share'] = $net > 0 ? round( $row['net'] / $net * 100, 1 ) : 0.0;
		}
		return array(
			'totals' => array(
				'products' => count( $products ),
				'units'    => (int) array_sum( array_column( $products, 'units' ) ),
				'net'      => $net,
			),
			'rows'   => $limit > 0 ? array_slice( $products, 0, $limit ) : $products,
		);
	}

	/**
	 * Profit: per product, net sales against the cost of what was sold. Items ordered without a
	 * cost price are counted apart, so they never look like pure profit. Partial refunds aren't
	 * taken off (fully refunded orders don't count at all).
	 *
	 * @param array<string, mixed> $r     Range.
	 * @param int                  $limit Rows (0 for all).
	 * @return array<string, mixed>
	 */
	public static function profit( array $r, int $limit = 50 ): array {
		global $wpdb;
		$p     = $wpdb->prefix;
		$in    = self::counted_sql();
		$goods = '(i.subtotal - i.discount_total - IF(o.prices_include_tax = 1, i.tax_total, 0)) / o.exchange_rate';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and placeholders only (Sql::marks); every value is passed to prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.product_id, o.currency, MAX(i.name) AS name, MAX(pr.sku) AS sku, MAX(pr.name) AS current_name,
				 SUM(i.quantity) AS units, SUM(IF(i.unit_cost IS NULL, i.quantity, 0)) AS uncosted,
				 SUM(IF(i.unit_cost IS NULL, 0, $goods)) AS costed_net, SUM(IF(i.unit_cost IS NULL, $goods, 0)) AS uncosted_net,
				 SUM(IF(i.unit_cost IS NULL, 0, i.quantity * i.unit_cost)) AS cost
				 FROM {$p}zestcart_order_items i JOIN {$p}zestcart_orders o ON o.id = i.order_id LEFT JOIN {$p}zestcart_products pr ON pr.id = i.product_id
				 WHERE i.type = 'product' AND o.status IN ($in) AND o.created_at BETWEEN %s AND %s
				 GROUP BY i.product_id, o.currency",
				self::counted_args( 1, $r['start'], $r['end'] )
			),
			ARRAY_A
		);
		// phpcs:enable
		$base     = static fn( array $row, string $f ): int => Currencies::sum_in_base(
			array(
				array(
					'currency' => (string) $row['currency'],
					's'        => $row[ $f ],
				),
			)
		);
		$products = array();
		foreach ( $rows as $row ) {
			$key = (string) ( $row['product_id'] ?? 'x' );
			if ( ! isset( $products[ $key ] ) ) {
				$products[ $key ] = array(
					'product_id'   => null === $row['product_id'] ? null : (int) $row['product_id'],
					'name'         => (string) ( $row['current_name'] ?? $row['name'] ),
					'sku'          => (string) ( $row['sku'] ?? '' ),
					'units'        => 0,
					'uncosted'     => 0,
					'net'          => 0,
					'uncosted_net' => 0,
					'cost'         => 0,
				);
			}
			$products[ $key ]['units']        += (int) $row['units'];
			$products[ $key ]['uncosted']     += (int) $row['uncosted'];
			$products[ $key ]['net']          += $base( $row, 'costed_net' );
			$products[ $key ]['uncosted_net'] += $base( $row, 'uncosted_net' );
			$products[ $key ]['cost']         += (int) round( (float) $row['cost'] );
		}
		foreach ( $products as $k => $row ) {
			$costed                     = $row['units'] > $row['uncosted'];
			$products[ $k ]['profit']   = $costed ? $row['net'] - $row['cost'] : null;
			$products[ $k ]['margin']   = $costed && $row['net'] > 0 ? round( ( $row['net'] - $row['cost'] ) / $row['net'] * 100, 1 ) : null;
			$products[ $k ]['has_cost'] = $costed;
		}
		$products = array_values( $products );
		// Most profit first; products with no cost price at all go last, by sales.
		usort( $products, static fn( $a, $b ) => array( $b['has_cost'], $b['profit'] ?? 0, $b['uncosted_net'] ) <=> array( $a['has_cost'], $a['profit'] ?? 0, $a['uncosted_net'] ) );
		$net  = (int) array_sum( array_column( $products, 'net' ) );
		$cost = (int) array_sum( array_column( $products, 'cost' ) );
		return array(
			'totals' => array(
				'products'     => count( $products ),
				'units'        => (int) array_sum( array_column( $products, 'units' ) ),
				'net'          => $net,
				'cost'         => $cost,
				'profit'       => $net - $cost,
				'margin'       => $net > 0 ? round( ( $net - $cost ) / $net * 100, 1 ) : null,
				'uncosted'     => (int) array_sum( array_column( $products, 'uncosted' ) ),
				'uncosted_net' => (int) array_sum( array_column( $products, 'uncosted_net' ) ),
			),
			'rows'   => $limit > 0 ? array_slice( $products, 0, $limit ) : $products,
		);
	}

	/**
	 * Customers: who ordered, how many were new, and the biggest spenders. Guests count by email.
	 *
	 * @param array<string, mixed> $r     Range.
	 * @param int                  $limit Rows (0 for all).
	 * @return array<string, mixed>
	 */
	public static function customers( array $r, int $limit = 50 ): array {
		global $wpdb;
		$p  = $wpdb->prefix;
		$in = self::counted_sql();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and placeholders only (Sql::marks); every value is passed to prepare().
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT LOWER(o.email) AS email, o.currency, COUNT(*) AS orders, SUM((o.total - o.refunded_total) / o.exchange_rate) AS spent, MAX(o.created_at) AS last_at
				 FROM {$p}zestcart_orders o WHERE o.status IN ($in) AND o.created_at BETWEEN %s AND %s AND o.email <> ''
				 GROUP BY LOWER(o.email), o.currency",
				self::counted_args( 1, $r['start'], $r['end'] )
			),
			ARRAY_A
		);
		$first = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT LOWER(email) AS email, MIN(created_at) AS first_at FROM {$p}zestcart_orders
				 WHERE status IN ($in) AND email <> '' AND LOWER(email) IN (
					SELECT DISTINCT LOWER(email) FROM {$p}zestcart_orders WHERE status IN ($in) AND created_at BETWEEN %s AND %s
				 ) GROUP BY LOWER(email)",
				self::counted_args( 2, $r['start'], $r['end'] )
			),
			OBJECT_K
		);
		// phpcs:enable

		$people = array();
		foreach ( $rows as $row ) {
			$e = (string) $row['email'];
			if ( ! isset( $people[ $e ] ) ) {
				$people[ $e ] = array(
					'email'   => $e,
					'orders'  => 0,
					'spent'   => 0,
					'last_at' => '',
				);
			}
			$people[ $e ]['orders'] += (int) $row['orders'];
			$people[ $e ]['spent']  += Currencies::sum_in_base(
				array(
					array(
						'currency' => (string) $row['currency'],
						's'        => $row['spent'],
					),
				)
			);
			$people[ $e ]['last_at'] = max( $people[ $e ]['last_at'], (string) $row['last_at'] );
		}

		$new = 0;
		foreach ( $people as $e => $person ) {
			$first_at                 = isset( $first[ $e ] ) ? (string) $first[ $e ]->first_at : '';
			$is_new                   = '' !== $first_at && $first_at >= $r['start'];
			$people[ $e ]['new']      = $is_new;
			$people[ $e ]['first_at'] = $first_at;
			$new                     += $is_new ? 1 : 0;
		}
		$people = array_values( $people );
		usort( $people, static fn( $a, $b ) => array( $b['spent'], $b['orders'] ) <=> array( $a['spent'], $a['orders'] ) );
		$people = $limit > 0 ? array_slice( $people, 0, $limit ) : $people;

		// Names from customer records where there is one.
		$names = array();
		if ( $people ) {
			$emails = array_column( $people, 'email' );
			$marks  = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT id, LOWER(email) AS email, first_name, last_name FROM {$p}zestcart_customers WHERE LOWER(email) IN ($marks)", $emails ), ARRAY_A );
			foreach ( $found as $c ) {
				$names[ $c['email'] ] = $c;
			}
		}
		foreach ( $people as $k => $person ) {
			$c                           = $names[ $person['email'] ] ?? null;
			$people[ $k ]['customer_id'] = $c ? (int) $c['id'] : null;
			$people[ $k ]['name']        = $c ? trim( $c['first_name'] . ' ' . $c['last_name'] ) : '';
			$people[ $k ]['last_at']     = \ZestCart\Support\Time::iso( $person['last_at'] );
			unset( $people[ $k ]['first_at'] );
		}

		$count = count( $rows ) ? count( array_unique( array_column( $rows, 'email' ) ) ) : 0;
		return array(
			'totals' => array(
				'customers' => $count,
				'new'       => $new,
				'returning' => $count - $new,
				'orders'    => (int) array_sum( array_column( $rows, 'orders' ) ),
			),
			'rows'   => $people,
		);
	}

	/**
	 * Tax: collected per tax (e.g. CGST 9%, SGST 9%), for filing.
	 *
	 * @param array<string, mixed> $r Range.
	 * @return array<string, mixed>
	 */
	public static function tax( array $r ): array {
		global $wpdb;
		$p  = $wpdb->prefix;
		$in = self::counted_sql();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and placeholders only (Sql::marks); every value is passed to prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.id, o.currency, o.exchange_rate, o.tax_total, m.meta_value AS tax_lines
				 FROM {$p}zestcart_orders o LEFT JOIN {$p}zestcart_order_meta m ON m.object_id = o.id AND m.meta_key = '_tax_lines'
				 WHERE o.status IN ($in) AND o.created_at BETWEEN %s AND %s AND o.tax_total > 0",
				self::counted_args( 1, $r['start'], $r['end'] )
			),
			ARRAY_A
		);
		// phpcs:enable
		$taxes = array();
		foreach ( $rows as $row ) {
			$lines = json_decode( (string) $row['tax_lines'], true );
			if ( ! is_array( $lines ) || ! $lines ) {
				$lines = array(
					array(
						'name'   => __( 'Tax', 'zestcart' ),
						'rate'   => null,
						'amount' => (int) $row['tax_total'],
					),
				);
			}
			foreach ( $lines as $l ) {
				$rate = null === ( $l['rate'] ?? null ) ? null : (float) $l['rate'];
				$key  = ( $l['name'] ?? '' ) . '|' . ( null === $rate ? '' : (string) $rate );
				if ( ! isset( $taxes[ $key ] ) ) {
					$taxes[ $key ] = array(
						'name'   => (string) ( $l['name'] ?? __( 'Tax', 'zestcart' ) ),
						'rate'   => $rate,
						'orders' => 0,
						'amount' => 0,
					);
				}
				++$taxes[ $key ]['orders'];
				$taxes[ $key ]['amount'] += Currencies::order_to_base( (int) ( $l['amount'] ?? 0 ), (string) $row['currency'], (float) $row['exchange_rate'] );
			}
		}
		$taxes = array_values( $taxes );
		usort( $taxes, static fn( $a, $b ) => $b['amount'] <=> $a['amount'] );
		return array(
			'totals' => array(
				'tax'    => (int) array_sum( array_column( $taxes, 'amount' ) ),
				'orders' => count( $rows ),
			),
			'rows'   => $taxes,
		);
	}

	/**
	 * A report as CSV rows (header first), money as plain decimals in the store currency.
	 *
	 * @param string               $type Report type.
	 * @param array<string, mixed> $r    Range.
	 * @return array<int, array<int, string|int|float>>
	 */
	public static function csv_rows( string $type, array $r ): array {
		$base  = Currencies::base();
		$dec   = Currencies::decimals( $base );
		$money = static fn( int $v ): string => number_format( $v / ( 10 ** $dec ), $dec, '.', '' );
		$in    = static fn( string $label ): string => $label . ' (' . $base . ')';

		if ( 'products' === $type ) {
			$out = array( array( __( 'Product', 'zestcart' ), 'SKU', __( 'Units sold', 'zestcart' ), __( 'Orders', 'zestcart' ), $in( __( 'Net sales', 'zestcart' ) ), __( 'Share %', 'zestcart' ) ) );
			foreach ( self::products( $r, 0 )['rows'] as $p ) {
				$out[] = array( $p['name'], $p['sku'], $p['units'], $p['orders'], $money( $p['net'] ), $p['share'] );
			}
			return $out;
		}
		if ( 'profit' === $type ) {
			$out = array( array( __( 'Product', 'zestcart' ), 'SKU', __( 'Units sold', 'zestcart' ), $in( __( 'Net sales', 'zestcart' ) ), $in( __( 'Cost', 'zestcart' ) ), $in( __( 'Profit', 'zestcart' ) ), __( 'Margin %', 'zestcart' ), __( 'Units without a cost price', 'zestcart' ), $in( __( 'Sales without a cost price', 'zestcart' ) ) ) );
			foreach ( self::profit( $r, 0 )['rows'] as $p ) {
				$out[] = array( $p['name'], $p['sku'], $p['units'], $money( $p['net'] ), $money( $p['cost'] ), null === $p['profit'] ? '' : $money( $p['profit'] ), $p['margin'] ?? '', $p['uncosted'], $money( $p['uncosted_net'] ) );
			}
			return $out;
		}
		if ( 'customers' === $type ) {
			$out = array( array( __( 'Name', 'zestcart' ), __( 'Email', 'zestcart' ), __( 'Orders', 'zestcart' ), $in( __( 'Spent', 'zestcart' ) ), __( 'New customer', 'zestcart' ), __( 'Last order', 'zestcart' ) ) );
			foreach ( self::customers( $r, 0 )['rows'] as $c ) {
				$out[] = array( $c['name'], $c['email'], $c['orders'], $money( $c['spent'] ), $c['new'] ? __( 'Yes', 'zestcart' ) : __( 'No', 'zestcart' ), wp_date( 'Y-m-d', (int) strtotime( (string) $c['last_at'] ) ) );
			}
			return $out;
		}
		if ( 'tax' === $type ) {
			$out = array( array( __( 'Tax', 'zestcart' ), __( 'Rate %', 'zestcart' ), __( 'Orders', 'zestcart' ), $in( __( 'Collected', 'zestcart' ) ) ) );
			foreach ( self::tax( $r )['rows'] as $t ) {
				$out[] = array( $t['name'], null === $t['rate'] ? '' : $t['rate'], $t['orders'], $money( $t['amount'] ) );
			}
			return $out;
		}
		$out = array( array( __( 'Date', 'zestcart' ), __( 'Orders', 'zestcart' ), __( 'Items sold', 'zestcart' ), $in( __( 'Gross sales', 'zestcart' ) ), $in( __( 'Discounts', 'zestcart' ) ), $in( __( 'Refunds', 'zestcart' ) ), $in( __( 'Net sales', 'zestcart' ) ), $in( __( 'Delivery', 'zestcart' ) ), $in( __( 'Tax', 'zestcart' ) ), $in( __( 'Total', 'zestcart' ) ) ) );
		foreach ( self::sales( $r )['rows'] as $row ) {
			$out[] = array( $row['date'], $row['orders'], $row['items'], $money( $row['gross'] ), $money( $row['discounts'] ), $money( $row['refunds'] ), $money( $row['net'] ), $money( $row['shipping'] ), $money( $row['tax'] ), $money( $row['total'] ) );
		}
		return $out;
	}

	/**
	 * Rows → CSV text. Cells that a spreadsheet would run as a formula are quoted with a leading apostrophe.
	 *
	 * @param array<int, array<int, string|int|float>> $rows Rows.
	 */
	public static function to_csv( array $rows ): string {
		$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory buffer for fputcsv.
		if ( ! $fh ) {
			return '';
		}
		fwrite( $fh, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- BOM so Excel reads UTF-8 (₹, names).
		foreach ( $rows as $row ) {
			$row = array_map(
				static function ( $v ) {
					if ( is_string( $v ) && '' !== $v && ! is_numeric( $v ) && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
						return "'" . $v;
					}
					return $v;
				},
				$row
			);
			fputcsv( $fh, $row, ',', '"', '' );
		}
		rewind( $fh );
		$csv = (string) stream_get_contents( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $csv;
	}
}
