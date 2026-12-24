<?php
/**
 * Time helpers.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * ZestCart stores times as UTC DATETIME. APIs must say so explicitly.
 */
final class Time {

	/**
	 * UTC DATETIME string → ISO 8601 with a Z, e.g. 2026-11-18T09:30:00Z.
	 *
	 * WordPress's mysql_to_rfc3339() drops the timezone, which makes browsers
	 * read the value as local time.
	 *
	 * @param string|null $utc DATETIME in UTC.
	 */
	public static function iso( ?string $utc ): ?string {
		if ( null === $utc || '' === $utc || '0000-00-00 00:00:00' === $utc ) {
			return null;
		}
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? null : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}
}
