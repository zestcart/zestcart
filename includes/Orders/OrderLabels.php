<?php
/**
 * Order labels: the store's own markers for orders, like "VIP" or "Check address".
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

use ZestCart\Support\Sql;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Rest\SettingsController;

defined( 'ABSPATH' ) || exit;

/**
 * The label list lives in one option ([{ slug, name, tone }]); an order keeps the slugs of its
 * labels in its meta. Store managers edit the list; anyone who handles orders (Shop staff
 * included) can put labels on orders. Customers never see them.
 */
final class OrderLabels {

	public const OPTION = 'zestcart_order_labels';

	public const META = 'labels';

	/** Colours, as the admin's badge tones. */
	public const TONES = array( 'neutral', 'info', 'success', 'warning', 'danger' );

	/** Most labels. */
	public const MAX = 30;

	/**
	 * Every label.
	 *
	 * @return array<int, array{slug: string, name: string, tone: string}>
	 */
	public static function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, static fn( $l ) => is_array( $l ) && ! empty( $l['slug'] ) ) ) : array();
	}

	/**
	 * Validates and replaces the list. Removing a label takes it off every order.
	 *
	 * @param mixed $raw [{ slug?, name, tone }].
	 * @return array<int, array{slug: string, name: string, tone: string}>|WP_Error
	 */
	public static function save( $raw ) {
		$errors = array();
		$out    = array();
		$names  = array();
		$slugs  = array();
		foreach ( array_values( (array) $raw ) as $i => $l ) {
			$l    = (array) $l;
			$name = mb_substr( trim( sanitize_text_field( (string) ( $l['name'] ?? '' ) ) ), 0, 40 );
			if ( '' === $name ) {
				$errors[ "$i.name" ] = __( 'Give the label a name, for example VIP.', 'zestcart' );
				continue;
			}
			if ( isset( $names[ mb_strtolower( $name ) ] ) ) {
				$errors[ "$i.name" ] = __( 'Each label needs a different name.', 'zestcart' );
				continue;
			}
			$slug = sanitize_key( (string) ( $l['slug'] ?? '' ) );
			if ( '' === $slug || isset( $slugs[ $slug ] ) ) {
				$base = sanitize_key( str_replace( '-', '_', sanitize_title( $name ) ) );
				$base = '' !== $base ? $base : 'label';
				$slug = $base;
				for ( $n = 2; isset( $slugs[ $slug ] ); $n++ ) {
					$slug = $base . '_' . $n;
				}
			}
			$names[ mb_strtolower( $name ) ] = true;
			$slugs[ $slug ]                  = true;
			$out[]                           = array(
				'slug' => $slug,
				'name' => $name,
				'tone' => in_array( $l['tone'] ?? '', self::TONES, true ) ? $l['tone'] : 'neutral',
			);
		}
		if ( count( $out ) > self::MAX ) {
			/* translators: %d: maximum number of labels. */
			$errors['labels'] = sprintf( __( 'Use at most %d labels.', 'zestcart' ), self::MAX );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_labels',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		$removed = array_diff( array_column( self::all(), 'slug' ), array_column( $out, 'slug' ) );
		update_option( self::OPTION, $out, false );
		foreach ( $removed as $slug ) {
			self::remove_everywhere( $slug );
		}
		return $out;
	}

	/**
	 * Takes a deleted label off every order.
	 *
	 * @param string $slug Label.
	 */
	private static function remove_everywhere( string $slug ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, meta_value FROM {$wpdb->prefix}zestcart_order_meta WHERE meta_key = %s AND meta_value LIKE %s", self::META, '%' . $wpdb->esc_like( '"' . $slug . '"' ) . '%' ), ARRAY_A );
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$slugs = array_values( array_diff( (array) json_decode( (string) $row['meta_value'], true ), array( $slug ) ) );
			zestcart()->orders->update_meta( (int) $row['object_id'], self::META, (string) wp_json_encode( $slugs ) );
		}
	}

	/**
	 * Labels for several orders in one query, in the list's order.
	 *
	 * @param int[] $order_ids Orders.
	 * @return array<int, array<int, array{slug: string, name: string, tone: string}>> Order ID => labels.
	 */
	public static function for_orders( array $order_ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );
		$out = array_fill_keys( $ids, array() );
		if ( ! $ids ) {
			return $out;
		}
		$marks = Sql::marks( $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, meta_value FROM {$wpdb->prefix}zestcart_order_meta WHERE meta_key = %s AND object_id IN ({$marks})", array_merge( array( self::META ), $ids ) ), ARRAY_A );
		$all  = self::all();
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$slugs                          = (array) json_decode( (string) $row['meta_value'], true );
			$out[ (int) $row['object_id'] ] = array_values( array_filter( $all, static fn( $l ) => in_array( $l['slug'], $slugs, true ) ) );
		}
		return $out;
	}

	/**
	 * Replaces an order's labels. Unknown slugs are ignored.
	 *
	 * @param int      $order_id Order.
	 * @param string[] $slugs    Labels.
	 * @return array<int, array{slug: string, name: string, tone: string}> The order's labels now.
	 */
	public static function set_for_order( int $order_id, array $slugs ): array {
		$known = array_column( self::all(), 'slug' );
		$keep  = array_values( array_intersect( $known, array_map( 'sanitize_key', array_map( 'strval', $slugs ) ) ) );
		zestcart()->orders->update_meta( $order_id, self::META, (string) wp_json_encode( $keep ) );
		return self::for_orders( array( $order_id ) )[ $order_id ] ?? array();
	}

	/**
	 * GET /order-labels (anyone who handles orders), PUT (store managers), and
	 * PUT /orders/{id}/labels (anyone who handles orders).
	 */
	public static function register_routes(): void {
		register_rest_route(
			SettingsController::NAMESPACE,
			'/order-labels',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => new WP_REST_Response( self::all() ),
					'permission_callback' => array( Plugin::class, 'can_handle_orders' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => static function ( WP_REST_Request $r ) {
						$saved = self::save( $r['labels'] ?? array() );
						return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved );
					},
					'permission_callback' => static fn(): bool => current_user_can( Plugin::CAPABILITY ),
					'args'                => array(
						'labels' => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE,
			'/orders/(?P<id>\d+)/labels',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => static function ( WP_REST_Request $r ) {
					if ( ! zestcart()->orders->find( (int) $r['id'] ) ) {
						return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
					}
					return new WP_REST_Response( self::set_for_order( (int) $r['id'], (array) ( $r['labels'] ?? array() ) ) );
				},
				'permission_callback' => array( Plugin::class, 'can_handle_orders' ),
				'args'                => array(
					'labels' => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'string' ),
						'required' => true,
					),
				),
			)
		);
	}
}
