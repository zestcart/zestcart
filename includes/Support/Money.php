<?php
/**
 * Money helpers.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

use ZestCart\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Formats minor units for notes and emails, e.g. 129900 INR → "₹1,299.00".
 */
final class Money {

	/**
	 * Formats an amount.
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency ISO code.
	 */
	public static function format( int $minor, string $currency ): string {
		$info     = Settings::currencies()[ $currency ] ?? array( $currency, $currency . ' ', 2 );
		$decimals = (int) $info[2];
		$amount   = number_format_i18n( $minor / ( 10 ** $decimals ), $decimals );
		return ( $minor < 0 ? '−' : '' ) . $info[1] . ltrim( $amount, '-' );
	}
}
