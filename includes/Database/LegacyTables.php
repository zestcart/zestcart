<?php
/**
 * Old table names for add-ons that haven't been updated yet. Only in the build from zestcart.io.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Before 0.1.16 the tables were named {prefix}zc_…. Add-ons and themes from zestcart.io now ask
 * Schema::table() for the name; an older copy that still writes the old name out keeps working,
 * because its queries are pointed at the renamed tables here. Left out of the WordPress.org
 * build, which ships no add-ons.
 */
final class LegacyTables {

	/**
	 * Hooks in.
	 */
	public static function init(): void {
		add_filter( 'query', array( self::class, 'rewrite' ), 1 );
	}

	/**
	 * Points a query that names an old table at the new one, once the tables have been renamed.
	 *
	 * @param mixed $query SQL.
	 * @return mixed The query, rewritten when it names an old table.
	 */
	public static function rewrite( $query ): mixed {
		if ( ! is_string( $query ) || ! str_contains( $query, 'zc_' ) || Migrator::installed_version() < 29 ) {
			return $query;
		}
		global $wpdb;
		static $pattern = array();
		$prefix         = (string) $wpdb->prefix;
		if ( ! isset( $pattern[ $prefix ] ) ) {
			$names = array_map( static fn( string $t ): string => preg_quote( substr( $t, strlen( Schema::PREFIX ) ), '/' ), Schema::table_names() );
			usort( $names, static fn( string $a, string $b ): int => strlen( $b ) - strlen( $a ) );
			$pattern[ $prefix ] = '/(?<![A-Za-z0-9_])' . preg_quote( $prefix, '/' ) . 'zc_(' . implode( '|', $names ) . ')(?![A-Za-z0-9_])/';
		}
		return (string) preg_replace( $pattern[ $prefix ], $prefix . Schema::PREFIX . '$1', $query );
	}
}
