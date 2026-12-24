<?php
/**
 * Stock tools: the history of every stock change, and the list behind Products → Stock.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Rest\SettingsController;

defined( 'ABSPATH' ) || exit;

/**
 * One row per change to tracked stock: sold (order), back from a cancelled, failed or refunded
 * order (returned), changed in Products → Stock (adjust), or edited on the product (edit).
 * Untracked stock has no numbers, so it has no history.
 */
final class StockLog {

	public const REASONS = array( 'order', 'returned', 'adjust', 'edit', 'other' );

	/** Rows per page. */
	private const PER_PAGE = 50;

	/** Most rows changed in one save. */
	public const MAX_CHANGES = 200;

	/**
	 * Table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_stock_log';
	}

	/**
	 * Adds a history row.
	 *
	 * @param int      $product_id Product.
	 * @param int|null $variant_id Variant.
	 * @param int      $change     Units added (negative: taken).
	 * @param int|null $after      Units after the change.
	 * @param string   $reason     One of REASONS.
	 * @param int|null $order_id   Order behind it.
	 * @param string   $note       Free text.
	 */
	public static function record( int $product_id, ?int $variant_id, int $change, ?int $after, string $reason, ?int $order_id = null, string $note = '' ): void {
		global $wpdb;
		$user = get_current_user_id();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table(),
			array(
				'product_id'      => $product_id,
				'variant_id'      => $variant_id,
				'quantity_change' => $change,
				'quantity_after'  => $after,
				'reason'          => in_array( $reason, self::REASONS, true ) ? $reason : 'other',
				'order_id'        => $order_id,
				// Who did it; a shopper's own order isn't "by" anyone on the team.
				'user_id'         => $user && 'order' !== $reason ? $user : null,
				'note'            => mb_substr( sanitize_text_field( $note ), 0, 255 ),
				'created_at'      => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Tracked quantities of a product and its variants: 'p' or 'v{id}' => units.
	 *
	 * @param int $product_id Product.
	 * @return array<string, int>
	 */
	public static function snapshot( int $product_id ): array {
		global $wpdb;
		$p = $wpdb->prefix;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out = array();
		$qty = $wpdb->get_var( $wpdb->prepare( "SELECT stock_quantity FROM {$p}zestcart_products WHERE id = %d AND manage_stock = 1 AND type <> 'variable'", $product_id ) );
		if ( null !== $qty ) {
			$out['p'] = (int) $qty;
		}
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, stock_quantity FROM {$p}zestcart_product_variants WHERE product_id = %d AND manage_stock = 1", $product_id ), ARRAY_A ) ?: array() as $v ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$out[ 'v' . $v['id'] ] = (int) $v['stock_quantity'];
		}
		// phpcs:enable
		return $out;
	}

	/**
	 * Logs what a product save changed, comparing snapshots from before and after.
	 *
	 * @param int                $product_id Product.
	 * @param array<string, int> $before     snapshot() before the save.
	 */
	public static function record_edit( int $product_id, array $before ): void {
		foreach ( self::snapshot( $product_id ) as $key => $now ) {
			$was = $before[ $key ] ?? 0;
			if ( $now !== $was ) {
				self::record( $product_id, 'p' === $key ? null : (int) substr( $key, 1 ), $now - $was, $now, 'edit' );
			}
		}
	}

	/**
	 * Removes a deleted product's history.
	 *
	 * @param int $product_id Product.
	 */
	public static function forget( int $product_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'product_id' => $product_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * "M / Black" from a variant's attributes JSON.
	 *
	 * @param string|null $json Attributes.
	 */
	private static function variant_label( ?string $json ): string {
		$a = json_decode( (string) $json, true );
		return is_array( $a ) ? implode( ' / ', array_map( 'strval', $a ) ) : '';
	}

	/**
	 * Every tracked product and variant, for the stock list.
	 *
	 * @param array<string, mixed> $args search, filter (all|low|out), page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public static function inventory( array $args ): array {
		global $wpdb;
		$p      = $wpdb->prefix;
		$where  = array( "pr.status <> 'archived'" );
		$params = array();
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(pr.name LIKE %s OR s.sku LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}
		$filter = (string) ( $args['filter'] ?? 'all' );
		if ( 'out' === $filter ) {
			$where[] = 's.quantity <= 0';
		} elseif ( 'low' === $filter ) {
			$where[] = 's.quantity <= COALESCE(pr.low_stock_threshold, 5)';
		}
		$page  = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per   = self::PER_PAGE;
		$items = "(SELECT id AS product_id, NULL AS variant_id, sku, stock_quantity AS quantity, NULL AS attributes, 0 AS position FROM {$p}zestcart_products WHERE manage_stock = 1 AND type <> 'variable'
			UNION ALL SELECT product_id, id, sku, stock_quantity, attributes, position FROM {$p}zestcart_product_variants WHERE manage_stock = 1) s";
		$sql   = "FROM {$items} JOIN {$p}zestcart_products pr ON pr.id = s.product_id WHERE " . implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- the WHERE clause is built from placeholders above.
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) $sql", $params ) : "SELECT COUNT(*) $sql" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT s.*, pr.name, pr.low_stock_threshold, pr.allow_backorders $sql ORDER BY pr.name, pr.id, s.position, s.variant_id LIMIT %d OFFSET %d", array_merge( $params, array( $per, ( $page - 1 ) * $per ) ) ),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'items' => array_map(
				static fn( $r ) => array(
					'product_id'    => (int) $r['product_id'],
					'variant_id'    => null === $r['variant_id'] ? null : (int) $r['variant_id'],
					'name'          => (string) $r['name'],
					'variant_label' => self::variant_label( $r['attributes'] ),
					'sku'           => (string) ( $r['sku'] ?? '' ),
					'quantity'      => (int) $r['quantity'],
					'threshold'     => null === $r['low_stock_threshold'] ? 5 : (int) $r['low_stock_threshold'],
					'backorders'    => (bool) $r['allow_backorders'],
				),
				$rows ?: array() // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			),
			'total' => $total,
			'pages' => (int) max( 1, ceil( $total / $per ) ),
		);
	}

	/**
	 * History, newest first, for one product or the whole store.
	 *
	 * @param array<string, mixed> $args product_id, page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, pages: int}
	 */
	public static function history( array $args ): array {
		global $wpdb;
		$p      = $wpdb->prefix;
		$t      = self::table();
		$where  = '1=1';
		$params = array();
		if ( ! empty( $args['product_id'] ) ) {
			$where    = 'l.product_id = %d';
			$params[] = (int) $args['product_id'];
		}
		$page = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per  = (int) ( $args['per_page'] ?? self::PER_PAGE );
		$per  = max( 1, min( 100, $per ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- the WHERE clause is built from placeholders above.
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$t} l WHERE $where", $params ) : "SELECT COUNT(*) FROM {$t} l" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.*, pr.name, v.attributes, o.number AS order_number, u.display_name AS user_name
				 FROM {$t} l LEFT JOIN {$p}zestcart_products pr ON pr.id = l.product_id LEFT JOIN {$p}zestcart_product_variants v ON v.id = l.variant_id
				 LEFT JOIN {$p}zestcart_orders o ON o.id = l.order_id LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id
				 WHERE $where ORDER BY l.id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per, ( $page - 1 ) * $per ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'items' => array_map(
				static fn( $r ) => array(
					'id'            => (int) $r['id'],
					'product_id'    => (int) $r['product_id'],
					'variant_id'    => null === $r['variant_id'] ? null : (int) $r['variant_id'],
					'name'          => (string) ( $r['name'] ?? '' ),
					'variant_label' => self::variant_label( $r['attributes'] ),
					'change'        => (int) $r['quantity_change'],
					'after'         => null === $r['quantity_after'] ? null : (int) $r['quantity_after'],
					'reason'        => (string) $r['reason'],
					'order_id'      => null === $r['order_id'] ? null : (int) $r['order_id'],
					'order_number'  => null === $r['order_number'] ? null : (string) $r['order_number'],
					'user'          => null === $r['user_name'] ? null : (string) $r['user_name'],
					'note'          => (string) $r['note'],
					'created_at'    => \ZestCart\Support\Time::iso( $r['created_at'] ),
				),
				$rows ?: array() // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			),
			'total' => $total,
			'pages' => (int) max( 1, ceil( $total / $per ) ),
		);
	}

	/**
	 * Applies several changes from the stock list. Each row stands alone: one that fails doesn't
	 * stop the others.
	 *
	 * @param mixed  $changes [{ product_id, variant_id?, mode: set|add, quantity }].
	 * @param string $note    Why (shown in the history).
	 * @return array{updated: int, items: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function apply( $changes, string $note ) {
		$changes = array_values( (array) $changes );
		if ( ! $changes ) {
			return new WP_Error( 'zestcart_no_changes', __( 'Nothing to save.', 'zestcart' ), array( 'status' => 400 ) );
		}
		if ( count( $changes ) > self::MAX_CHANGES ) {
			/* translators: %d: most rows per save. */
			return new WP_Error( 'zestcart_too_many', sprintf( __( 'Save at most %d rows at a time.', 'zestcart' ), self::MAX_CHANGES ), array( 'status' => 400 ) );
		}
		$errors = array();
		foreach ( $changes as $i => $c ) {
			$c = (array) $c;
			if ( ! isset( $c['quantity'] ) || ! is_numeric( $c['quantity'] ) || floor( (float) $c['quantity'] ) !== (float) $c['quantity'] ) {
				$errors[ $i ] = __( 'Enter a whole number.', 'zestcart' );
			} elseif ( ( ! isset( $c['mode'] ) || 'add' !== $c['mode'] ) && (int) $c['quantity'] < 0 ) {
				$errors[ $i ] = __( 'Stock can’t be set below 0.', 'zestcart' );
			}
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_stock',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		$items   = array();
		$updated = 0;
		$note    = mb_substr( trim( sanitize_text_field( $note ) ), 0, 255 );
		foreach ( $changes as $c ) {
			$c       = (array) $c;
			$variant = empty( $c['variant_id'] ) ? null : absint( $c['variant_id'] );
			$mode    = isset( $c['mode'] ) && 'add' === $c['mode'] ? 'add' : 'set';
			$r       = Stock::adjust( absint( $c['product_id'] ?? 0 ), $variant, $mode, (int) $c['quantity'], $note );
			$items[] = array(
				'product_id' => absint( $c['product_id'] ?? 0 ),
				'variant_id' => $variant,
				'ok'         => null !== $r,
				'quantity'   => $r['after'] ?? null,
			);
			if ( $r && $r['after'] !== $r['before'] ) {
				++$updated;
			}
		}
		return array(
			'updated' => $updated,
			'items'   => $items,
		);
	}

	/**
	 * GET /stock, POST /stock, GET /stock/history. Store managers only.
	 */
	public static function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/stock',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn( WP_REST_Request $r ) => new WP_REST_Response(
						self::inventory(
							array(
								'search' => (string) $r['search'],
								'filter' => (string) $r['filter'],
								'page'   => (int) $r['page'],
							)
						)
					),
					'permission_callback' => $can,
					'args'                => array(
						'search' => array( 'type' => 'string' ),
						'filter' => array(
							'type' => 'string',
							'enum' => array( 'all', 'low', 'out' ),
						),
						'page'   => array( 'type' => 'integer' ),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => static function ( WP_REST_Request $r ) {
						$res = self::apply( $r['changes'] ?? array(), (string) ( $r['note'] ?? '' ) );
						return is_wp_error( $res ) ? $res : new WP_REST_Response( $res );
					},
					'permission_callback' => $can,
					'args'                => array(
						'changes' => array(
							'type'     => 'array',
							'required' => true,
						),
						'note'    => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/stock/history',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn( WP_REST_Request $r ) => new WP_REST_Response(
					self::history(
						array(
							'product_id' => (int) $r['product_id'],
							'page'       => (int) $r['page'],
							'per_page'   => (int) ( $r['per_page'] ?? 0 ) ?: 50, // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
						)
					)
				),
				'permission_callback' => $can,
				'args'                => array(
					'product_id' => array( 'type' => 'integer' ),
					'page'       => array( 'type' => 'integer' ),
					'per_page'   => array( 'type' => 'integer' ),
				),
			)
		);
	}
}
