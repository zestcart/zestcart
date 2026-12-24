<?php
/**
 * Outbound HTTP for gateways.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over wp_remote_request() for provider APIs: JSON or form
 * bodies, basic/bearer auth, decoded responses, and error messages that
 * never include credentials.
 */
final class Http {

	/**
	 * Sends a request.
	 *
	 * @param string               $method HTTP method, e.g. GET or POST.
	 * @param string               $url    Full URL.
	 * @param array<string, mixed> $args   Options: json (array body), form (array body), bearer (token),
	 *                                     basic ([ user, password ]) and headers (extra headers).
	 * @return array{status: int, body: array<mixed>}|WP_Error WP_Error only for network failures.
	 */
	public static function request( string $method, string $url, array $args = array() ) {
		$headers = array_merge( array( 'Accept' => 'application/json' ), (array) ( $args['headers'] ?? array() ) );
		$body    = null;

		if ( isset( $args['json'] ) ) {
			$headers['Content-Type'] = 'application/json';
			$body                    = wp_json_encode( $args['json'] );
		} elseif ( isset( $args['form'] ) ) {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
			$body                    = http_build_query( $args['form'], '', '&' );
		}
		if ( isset( $args['bearer'] ) ) {
			$headers['Authorization'] = 'Bearer ' . $args['bearer'];
		} elseif ( isset( $args['basic'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( $args['basic'][0] . ':' . $args['basic'][1] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
		}

		$response = wp_remote_request(
			$url,
			array(
				'method'     => $method,
				'headers'    => $headers,
				'body'       => $body,
				'timeout'    => 25,
				'user-agent' => 'ZestCart/' . ( defined( 'ZESTCART_VERSION' ) ? ZESTCART_VERSION : 'dev' ) . '; ' . home_url(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'zestcart_http', __( 'Couldn’t reach the payment provider. Please try again.', 'zestcart' ) );
		}

		$raw = (string) wp_remote_retrieve_body( $response );
		// Some providers (Authorize.Net) start their JSON with a UTF-8 byte-order mark, which
		// json_decode() refuses.
		if ( str_starts_with( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		$decoded = json_decode( $raw, true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * Whether a response is a 2xx.
	 *
	 * @param array{status: int, body: array<mixed>}|WP_Error $response Response.
	 */
	public static function ok( $response ): bool {
		return is_array( $response ) && $response['status'] >= 200 && $response['status'] < 300;
	}
}
