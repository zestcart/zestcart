<?php
/**
 * The zestcart.io catalog on ZestCart → Plugins and Themes, to browse only.
 *
 * ZestCart never downloads or installs code: this reads the catalog's names, summaries, prices
 * and icons (data, not code) and links each item to its page on zestcart.io. Installing stays
 * with the ZestCart Add-on Manager, or with a zip uploaded in WordPress.
 *
 * It's off until the store owner turns it on, as the readme's "External services" says.
 *
 * @package ZestCart
 */

namespace ZestCart\Extensions;

use ZestCart\Plugin;
use ZestCart\Rest\SettingsController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Catalog showcase.
 */
final class Showcase {

	public const OPTION   = 'zestcart_showcase';
	public const CACHE    = 'zestcart_showcase_catalog';
	public const API      = 'https://zestcart.io/wp-json/zestcart-licensing/v1';
	public const MANAGER  = 'zestcart-addon-manager';
	private const TTL     = 12 * HOUR_IN_SECONDS;
	private const PERIODS = array( 'day', 'week', 'month', 'year' );

	/**
	 * GET / PUT /addons/showcase.
	 */
	public static function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/addons/showcase',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn( WP_REST_Request $r ) => new WP_REST_Response( self::state( ! empty( $r['refresh'] ) ) ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => static function ( WP_REST_Request $r ) {
						$on = (bool) rest_sanitize_boolean( (string) $r['enabled'] );
						update_option( self::OPTION, $on ? 1 : 0, false );
						if ( ! $on ) {
							delete_site_transient( self::CACHE );
						}
						return new WP_REST_Response( self::state() );
					},
					'permission_callback' => $can,
					'args'                => array(
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Whether the store owner has turned the catalog on.
	 */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION, 0 );
	}

	/**
	 * What the screen needs: on or off, the items (marked installed / active here), and where the
	 * Add-on Manager stands on this site.
	 *
	 * @param bool $refresh Ask zestcart.io now instead of using the 12-hour copy.
	 * @return array<string, mixed>
	 */
	public static function state( bool $refresh = false ): array {
		$out = array(
			'enabled' => self::enabled(),
			'items'   => array(),
			'error'   => '',
			'manager' => self::manager(),
			'browse'  => self::site() . '/add-ons/',
		);
		if ( ! $out['enabled'] ) {
			return $out;
		}
		$items = self::catalog( $refresh );
		if ( is_wp_error( $items ) ) {
			$out['error'] = $items->get_error_message();
			return $out;
		}
		$out['items'] = array_map( array( self::class, 'mark' ), $items );
		return $out;
	}

	/**
	 * The catalog's base address (a test site can point ZESTCART_CATALOG_URL at a local copy).
	 */
	private static function api(): string {
		return rtrim( defined( 'ZESTCART_CATALOG_URL' ) ? (string) ZESTCART_CATALOG_URL : self::API, '/' );
	}

	/**
	 * The catalog's site (scheme and host), for the browse link and to check item links.
	 */
	private static function site(): string {
		$parts = wp_parse_url( self::api() );
		$host  = (string) ( $parts['host'] ?? 'zestcart.io' );
		return ( 'http' === ( $parts['scheme'] ?? '' ) ? 'http' : 'https' ) . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * Every listed item for this ZestCart, cleaned (cached 12 hours; a stale copy beats an error).
	 *
	 * @param bool $refresh Ask now.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function catalog( bool $refresh = false ) {
		$cached = get_site_transient( self::CACHE );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		// Only ZestCart's version is sent, so the catalog can leave out items that need a newer one.
		// The user agent names ZestCart instead of WordPress's default, which includes the site's address.
		$res  = wp_safe_remote_get(
			self::api() . '/catalog?zestcart=' . rawurlencode( ZESTCART_VERSION ),
			array(
				'timeout'    => 8,
				'user-agent' => 'ZestCart/' . ZESTCART_VERSION,
				'headers'    => array( 'Accept' => 'application/json' ),
			)
		);
		$body = is_wp_error( $res ) ? null : json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) || ! isset( $body['items'] ) || ! is_array( $body['items'] ) ) {
			return is_array( $cached ) ? $cached : new WP_Error( 'zestcart_showcase', __( 'The zestcart.io catalog isn’t available right now. Try again in a few minutes.', 'zestcart' ) );
		}
		$items = array_values( array_filter( array_map( array( self::class, 'clean' ), $body['items'] ) ) );
		set_site_transient( self::CACHE, $items, self::TTL );
		return $items;
	}

	/**
	 * Keeps the fields this screen shows, as plain text and checked links. Anything to do with
	 * downloads (package addresses, checksums) is dropped: ZestCart doesn't download.
	 *
	 * @param mixed $raw Item from zestcart.io.
	 * @return array<string, mixed>|null
	 */
	public static function clean( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$slug = (string) ( $raw['slug'] ?? '' );
		$type = (string) ( $raw['type'] ?? '' );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', $slug ) || ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}
		$text  = static fn( $v, int $max ): string => mb_substr( sanitize_text_field( html_entity_decode( is_scalar( $v ) ? (string) $v : '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), 0, $max );
		$price = null;
		if ( 'paid' === ( $raw['tier'] ?? '' ) && is_array( $raw['price'] ?? null ) ) {
			$amount   = (int) ( $raw['price']['amount'] ?? 0 );
			$currency = strtoupper( (string) ( $raw['price']['currency'] ?? '' ) );
			$period   = (string) ( $raw['price']['period'] ?? '' );
			if ( $amount > 0 && preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				$price = array(
					'amount'   => $amount,
					'currency' => $currency,
					'period'   => in_array( $period, self::PERIODS, true ) ? $period : null,
				);
			}
		}
		return array(
			'slug'     => $slug,
			'type'     => $type,
			'name'     => $text( $raw['name'] ?? '', 80 ),
			'summary'  => $text( $raw['summary'] ?? '', 300 ),
			'category' => $text( $raw['category'] ?? '', 60 ),
			'tier'     => 'paid' === ( $raw['tier'] ?? '' ) ? 'paid' : 'free',
			'price'    => $price,
			'version'  => $text( $raw['version'] ?? '', 20 ),
			'icon'     => self::link( $raw['icon'] ?? '' ),
			'url'      => self::link( $raw['url'] ?? '' ),
		);
	}

	/**
	 * An address on the catalog's own site, or '' for anything else.
	 *
	 * @param mixed $url Address.
	 */
	private static function link( $url ): string {
		$url = esc_url_raw( is_string( $url ) ? $url : '' );
		return '' !== $url && str_starts_with( $url, self::site() . '/' ) ? $url : '';
	}

	/**
	 * Adds installed / active for this site.
	 *
	 * @param array<string, mixed> $item Clean item.
	 * @return array<string, mixed>
	 */
	private static function mark( array $item ): array {
		if ( 'theme' === $item['type'] ) {
			$theme             = wp_get_theme( $item['slug'] );
			$item['installed'] = $theme->exists();
			$item['active']    = get_stylesheet() === $item['slug'];
			return $item;
		}
		$file              = self::plugin_file( $item['slug'] );
		$item['installed'] = '' !== $file;
		$item['active']    = '' !== $file && is_plugin_active( $file );
		return $item;
	}

	/**
	 * A plugin's file (folder/main.php) by folder name, or '' when it isn't installed.
	 *
	 * @param string $slug Folder.
	 */
	private static function plugin_file( string $slug ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( str_starts_with( $file, $slug . '/' ) ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * The Add-on Manager here: missing, installed (with a link that activates it) or active.
	 *
	 * @return array{status: string, activate: string}
	 */
	private static function manager(): array {
		$file = self::plugin_file( self::MANAGER );
		if ( '' === $file ) {
			return array(
				'status'   => 'missing',
				'activate' => '',
			);
		}
		if ( is_plugin_active( $file ) ) {
			return array(
				'status'   => 'active',
				'activate' => '',
			);
		}
		return array(
			'status'   => 'installed',
			'activate' => current_user_can( 'activate_plugins' )
				? add_query_arg(
					array(
						'action'   => 'activate',
						'plugin'   => rawurlencode( $file ),
						'_wpnonce' => wp_create_nonce( 'activate-plugin_' . $file ),
					),
					admin_url( 'plugins.php' )
				)
				: '',
		);
	}
}
