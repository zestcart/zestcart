<?php
/**
 * Stock changes.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Reduces and restores stock with conditional UPDATEs, so two shoppers can
 * never both buy the last unit: the second UPDATE matches no row and fails.
 *
 * Call inside the order transaction.
 */
final class Stock {

	/**
	 * Stock events waiting for the surrounding transaction to commit.
	 *
	 * @var array<int, array{product_id: int, variant_id: int|null, delta: int, reason: string, order_id: int|null, note: string}>
	 */
	private static array $pending = array();

	/**
	 * Why stock is changing, for the history: set by the caller before reduce() / restore().
	 *
	 * @var array{reason: string, order_id: int|null, note: string}
	 */
	private static array $context = array(
		'reason'   => 'other',
		'order_id' => null,
		'note'     => '',
	);

	/**
	 * Says why the next stock changes happen (StockLog::REASONS), for the history.
	 *
	 * @param string   $reason   One of StockLog::REASONS.
	 * @param int|null $order_id The order behind it.
	 * @param string   $note     Free text.
	 */
	public static function context( string $reason, ?int $order_id = null, string $note = '' ): void {
		self::$context = array(
			'reason'   => $reason,
			'order_id' => $order_id,
			'note'     => $note,
		);
	}

	/**
	 * Queues an event with the current context.
	 *
	 * @param int      $product_id Product.
	 * @param int|null $variant_id Variant.
	 * @param int      $delta      Change.
	 */
	private static function queue( int $product_id, ?int $variant_id, int $delta ): void {
		self::$pending[] = array_merge(
			self::$context,
			array(
				'product_id' => $product_id,
				'variant_id' => $variant_id,
				'delta'      => $delta,
			)
		);
	}

	/**
	 * Sets or adds to a tracked product's or variant's stock by hand (Products → Stock).
	 *
	 * @param int      $product_id Product.
	 * @param int|null $variant_id Variant, or null for the product itself.
	 * @param string   $mode       set | add (add takes a negative number to remove).
	 * @param int      $quantity   Units.
	 * @param string   $note       Why, for the history.
	 * @return array{before: int, after: int}|null Null when that stock isn't tracked.
	 */
	public static function adjust( int $product_id, ?int $variant_id, string $mode, int $quantity, string $note = '' ): ?array {
		global $wpdb;
		$table = $variant_id ? $wpdb->prefix . 'zestcart_product_variants' : $wpdb->prefix . 'zestcart_products';
		$id    = $variant_id ? $variant_id : $product_id;
		$and   = $variant_id ? $wpdb->prepare( ' AND product_id = %d', $product_id ) : " AND type <> 'variable'";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'START TRANSACTION' );
		$before = $wpdb->get_var( $wpdb->prepare( "SELECT stock_quantity FROM {$table} WHERE id = %d AND manage_stock = 1{$and} FOR UPDATE", $id ) );
		if ( null === $before ) {
			$wpdb->query( 'ROLLBACK' );
			return null;
		}
		$before = (int) $before;
		$after  = 'add' === $mode ? $before + $quantity : $quantity;
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET stock_quantity = %d WHERE id = %d", $after, $id ) );
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
		if ( $after !== $before ) {
			self::refresh_status( $product_id );
			self::context( 'adjust', null, $note );
			self::queue( $product_id, $variant_id, $after - $before );
			self::flush_events();
		}
		return array(
			'before' => $before,
			'after'  => $after,
		);
	}

	/**
	 * Takes stock for one line.
	 *
	 * @param int      $product_id Product ID.
	 * @param int|null $variant_id Variant ID.
	 * @param int      $quantity   Units.
	 * @return bool False when there isn't enough stock.
	 */
	public static function reduce( int $product_id, ?int $variant_id, int $quantity ): bool {
		global $wpdb;
		$products = $wpdb->prefix . 'zestcart_products';
		$variants = $wpdb->prefix . 'zestcart_product_variants';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our tables, values prepared.
		if ( $variant_id ) {
			$allow_backorders = (int) $wpdb->get_var( $wpdb->prepare( "SELECT allow_backorders FROM {$products} WHERE id = %d", $product_id ) );
			$updated          = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$variants} SET stock_quantity = stock_quantity - %d
					 WHERE id = %d AND product_id = %d AND manage_stock = 1 AND ( stock_quantity >= %d OR %d = 1 )",
					$quantity,
					$variant_id,
					$product_id,
					$quantity,
					$allow_backorders
				)
			);
			$tracked          = (int) $wpdb->get_var( $wpdb->prepare( "SELECT manage_stock FROM {$variants} WHERE id = %d", $variant_id ) );
		} else {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$products} SET stock_quantity = stock_quantity - %d
					 WHERE id = %d AND manage_stock = 1 AND ( stock_quantity >= %d OR allow_backorders = 1 )",
					$quantity,
					$product_id,
					$quantity
				)
			);
			$tracked = (int) $wpdb->get_var( $wpdb->prepare( "SELECT manage_stock FROM {$products} WHERE id = %d", $product_id ) );
		}
		// phpcs:enable

		if ( ! $tracked ) {
			return true; // Untracked stock never runs out.
		}
		if ( 1 !== $updated ) {
			return false;
		}
		self::refresh_status( $product_id );
		self::queue( $product_id, $variant_id, -$quantity );
		return true;
	}

	/**
	 * Puts stock back (cancelled or refunded order).
	 *
	 * @param int      $product_id Product ID.
	 * @param int|null $variant_id Variant ID.
	 * @param int      $quantity   Units.
	 */
	public static function restore( int $product_id, ?int $variant_id, int $quantity ): void {
		global $wpdb;
		$table = $variant_id ? $wpdb->prefix . 'zestcart_product_variants' : $wpdb->prefix . 'zestcart_products';
		$id    = $variant_id ? $variant_id : $product_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET stock_quantity = stock_quantity + %d WHERE id = %d AND manage_stock = 1", $quantity, $id ) );
		self::refresh_status( $product_id );
		if ( 1 === $changed ) {
			self::queue( $product_id, $variant_id, $quantity );
			self::flush_events();
		}
	}

	/**
	 * Fires queued stock hooks. Call after COMMIT.
	 */
	public static function flush_events(): void {
		global $wpdb;
		$events        = self::$pending;
		self::$pending = array();

		foreach ( $events as $e ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $e['variant_id'] ) {
				$row = $wpdb->get_row(
					$wpdb->prepare( "SELECT v.stock_quantity AS qty, p.low_stock_threshold AS threshold FROM {$wpdb->prefix}zestcart_product_variants v JOIN {$wpdb->prefix}zestcart_products p ON p.id = v.product_id WHERE v.id = %d", $e['variant_id'] ),
					ARRAY_A
				);
			} else {
				$row = $wpdb->get_row(
					$wpdb->prepare( "SELECT stock_quantity AS qty, low_stock_threshold AS threshold FROM {$wpdb->prefix}zestcart_products WHERE id = %d", $e['product_id'] ),
					ARRAY_A
				);
			}
			// phpcs:enable
			if ( ! $row ) {
				continue;
			}
			$now       = (int) $row['qty'];
			$before    = $now - $e['delta'];
			$threshold = null === $row['threshold'] ? 5 : (int) $row['threshold'];
			StockLog::record( $e['product_id'], $e['variant_id'], $e['delta'], $now, $e['reason'], $e['order_id'], $e['note'] );

			/**
			 * Fires after tracked stock changes (sale, cancellation, refund, or a change in Products → Stock).
			 *
			 * @param int      $product_id Product ID.
			 * @param int|null $variant_id Variant ID.
			 * @param int      $delta      Change (negative for a sale).
			 * @param int      $now        New quantity.
			 */
			do_action( 'zestcart_stock_changed', $e['product_id'], $e['variant_id'], $e['delta'], $now );

			if ( $now <= 0 && $before > 0 ) {
				/**
				 * Fires when tracked stock reaches zero.
				 *
				 * @param int      $product_id Product ID.
				 * @param int|null $variant_id Variant ID.
				 */
				do_action( 'zestcart_out_of_stock', $e['product_id'], $e['variant_id'] );
			} elseif ( $now <= $threshold && $before > $threshold ) {
				/**
				 * Fires when tracked stock drops to the low-stock threshold.
				 *
				 * @param int      $product_id Product ID.
				 * @param int|null $variant_id Variant ID.
				 * @param int      $now        Units left.
				 */
				do_action( 'zestcart_low_stock', $e['product_id'], $e['variant_id'], $now );
			}
		}
	}

	/**
	 * Drops queued stock hooks. Call after ROLLBACK.
	 */
	public static function discard_events(): void {
		self::$pending = array();
	}

	/**
	 * Recomputes stock_status for a product and its variants from quantities.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function refresh_status( int $product_id ): void {
		global $wpdb;
		$products = $wpdb->prefix . 'zestcart_products';
		$variants = $wpdb->prefix . 'zestcart_product_variants';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$variants} v JOIN {$products} p ON p.id = v.product_id
				 SET v.stock_status = CASE WHEN v.stock_quantity > 0 THEN 'in_stock' WHEN p.allow_backorders = 1 THEN 'backorder' ELSE 'out_of_stock' END
				 WHERE v.product_id = %d AND v.manage_stock = 1",
				$product_id
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$products}
				 SET stock_status = CASE WHEN stock_quantity > 0 THEN 'in_stock' WHEN allow_backorders = 1 THEN 'backorder' ELSE 'out_of_stock' END
				 WHERE id = %d AND manage_stock = 1 AND type <> 'variable'",
				$product_id
			)
		);
		// A variable product is in stock if any variant is.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$products} p SET p.stock_status = COALESCE(
					( SELECT CASE WHEN SUM(v.stock_status = 'in_stock') > 0 THEN 'in_stock'
						WHEN SUM(v.stock_status = 'backorder') > 0 THEN 'backorder' ELSE 'out_of_stock' END
					  FROM {$variants} v WHERE v.product_id = p.id ), p.stock_status )
				 WHERE p.id = %d AND p.type = 'variable'",
				$product_id
			)
		);
		// phpcs:enable
	}
}
