<?php
/**
 * The visitor's IP address, for rate limits and order records.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the address the connection came from (REMOTE_ADDR) and nothing a visitor can send, such as
 * an X-Forwarded-For header, so the limits on logins, coupon guesses, reviews and checkouts can't
 * be dodged with a fake header.
 *
 * Behind a CDN or load balancer (Cloudflare, a reverse proxy) every visitor arrives from the
 * proxy's few addresses, and the limits would then be shared by all shoppers. Either configure the
 * web server to put the real address in REMOTE_ADDR (mod_remoteip, nginx real_ip, Cloudflare's
 * instructions), or return it from the `zestcart_client_ip` filter, taking the header only when
 * the request really came from your proxy:
 *
 *     add_filter( 'zestcart_client_ip', function ( $ip ) {
 *         $proxies = array( '10.0.0.5' ); // Your load balancer.
 *         if ( in_array( $ip, $proxies, true ) && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
 *             $ip = trim( explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] )[0] );
 *         }
 *         return $ip;
 *     } );
 */
final class ClientIp {

	/**
	 * The visitor's address, or '' if there's none (command line).
	 */
	public static function get(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- the connection's address, not a header.
		$remote = false !== filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
		/**
		 * Filters the visitor's IP address ZestCart uses for rate limits and order records.
		 *
		 * @param string $ip REMOTE_ADDR, checked to be an IP address.
		 */
		$ip = (string) apply_filters( 'zestcart_client_ip', $remote );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : $remote;
	}
}
