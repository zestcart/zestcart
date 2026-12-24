<?php
/**
 * ZestCart's URL arguments.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Every URL argument ZestCart adds is named `zestcart_…`. Versions before 0.1.16 used `zc_…`;
 * those names are still read, so links in emails sent earlier (downloads, invoices, cart
 * reminders, payment returns) and older themes' search forms keep working.
 */
final class QueryArg {

	/**
	 * The argument's name in links ZestCart builds now.
	 *
	 * @param string $name Short name, such as "download".
	 */
	public static function name( string $name ): string {
		return 'zestcart_' . $name;
	}

	/**
	 * Both names: the current one first, then the one used before 0.1.16.
	 *
	 * @param string $name Short name.
	 * @return array{0: string, 1: string}
	 */
	public static function names( string $name ): array {
		return array( 'zestcart_' . $name, 'zc_' . $name );
	}

	/**
	 * Whether the argument is in the query string (under either name).
	 *
	 * @param string $name Short name.
	 */
	public static function has( string $name ): bool {
		foreach ( self::names( $name ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks presence; callers verify what the value proves.
			if ( isset( $_GET[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The argument's value from the query string, sanitized with sanitize_text_field(), or ''.
	 *
	 * @param string $name Short name.
	 */
	public static function get( string $name ): string {
		foreach ( self::names( $name ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- callers verify what the value proves (signed tokens, order keys).
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		return '';
	}
}
