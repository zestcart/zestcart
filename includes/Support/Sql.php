<?php
/**
 * Placeholders for lists in prepared queries.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Builds `IN (…)` lists for `$wpdb->prepare()`: one placeholder per value, so every value is
 * passed to prepare() and none is written into the SQL.
 *
 *     $marks = Sql::marks( $ids );
 *     $wpdb->get_results( $wpdb->prepare( "SELECT … WHERE id IN ({$marks})", $ids ) );
 */
final class Sql {

	/**
	 * One placeholder per value, comma-separated ("%d,%d,%d"). An empty list gives one
	 * placeholder, so pass Sql::values( $list ) (which adds a value that matches nothing) with it.
	 *
	 * @param array<int|string, mixed> $values Values.
	 * @param string                   $type   %d (default), %s or %f.
	 */
	public static function marks( array $values, string $type = '%d' ): string {
		$type = in_array( $type, array( '%d', '%s', '%f' ), true ) ? $type : '%d';
		return implode( ',', array_fill( 0, max( 1, count( $values ) ), $type ) );
	}

	/**
	 * The values for marks(): the list itself, re-indexed, or one value that matches no row
	 * when the list is empty (0 for IDs, '' for strings).
	 *
	 * @param array<int|string, mixed> $values Values.
	 * @param string                   $type   %d (default), %s or %f.
	 * @return list<int|string|float>
	 */
	public static function values( array $values, string $type = '%d' ): array {
		if ( array() === $values ) {
			return array( '%s' === $type ? '' : 0 );
		}
		$values = array_values( $values );
		if ( '%d' === $type ) {
			return array_map( 'intval', $values );
		}
		return '%f' === $type ? array_map( 'floatval', $values ) : array_map( 'strval', $values );
	}
}
