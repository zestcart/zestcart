<?php
/**
 * Deprecations: old hook and function names keep working, with a notice, for a full major version.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * When a public hook is renamed, ZestCart keeps firing the old name for add-ons that
 * still use it (through WordPress's apply_filters_deprecated / do_action_deprecated, so
 * WP_DEBUG sites get a notice) until the next major version. Every use is also recorded
 * and listed in Settings → Extensions, so store owners and developers see what to update.
 * Policy: docs/stability.md.
 */
final class Deprecated {

	public const SEEN = 'zestcart_deprecations_seen';

	/**
	 * Renamed hooks: old => [ new, version deprecated, filter|action ]. Empty until 1.0 ships.
	 *
	 * @var array<string, array{0: string, 1: string, 2: string}>
	 */
	private static array $hooks = array();

	/**
	 * Records uses (once per request).
	 *
	 * @var array<string, bool>
	 */
	private static array $noted = array();

	/**
	 * Hooks.
	 */
	public static function init(): void {
		foreach ( self::$hooks as $old => [ $new_hook, $version, $type ] ) {
			self::bridge( $old, $new_hook, $version, $type );
		}
		add_action( 'deprecated_hook_run', array( self::class, 'note_hook' ), 10, 4 );
		add_action( 'deprecated_function_run', array( self::class, 'note_function' ), 10, 3 );
	}

	/**
	 * Keeps an old hook name working (used for renames, and by tests).
	 *
	 * @param string $old     Old hook name.
	 * @param string $new_hook New hook name.
	 * @param string $version Version that deprecated it.
	 * @param string $type    filter or action.
	 */
	public static function hook( string $old, string $new_hook, string $version, string $type = 'filter' ): void {
		self::$hooks[ $old ] = array( $new_hook, $version, $type );
		self::bridge( $old, $new_hook, $version, $type );
	}

	/**
	 * Wires the old name to the new one. Runs last on the new hook, so the old one sees
	 * the value after everything else and can still change it.
	 *
	 * @param string $old     Old hook.
	 * @param string $new_hook New hook.
	 * @param string $version Version.
	 * @param string $type    filter or action.
	 */
	private static function bridge( string $old, string $new_hook, string $version, string $type ): void {
		if ( 'action' === $type ) {
			add_action(
				$new_hook,
				static function ( ...$args ) use ( $old, $new_hook, $version ): void {
					if ( has_action( $old ) ) {
						do_action_deprecated( $old, $args, $version, $new_hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a renamed zestcart_* hook.
					}
				},
				PHP_INT_MAX,
				99
			);
			return;
		}
		add_filter(
			$new_hook,
			static function ( $value, ...$args ) use ( $old, $new_hook, $version ) {
				return has_filter( $old ) ? apply_filters_deprecated( $old, array_merge( array( $value ), $args ), $version, $new_hook ) : $value; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a renamed zestcart_* hook.
			},
			PHP_INT_MAX,
			99
		);
	}

	/**
	 * Marks a public function or method as deprecated (call it first thing inside it).
	 *
	 * @param string $name        Function or Class::method.
	 * @param string $version     Version that deprecated it.
	 * @param string $replacement What to use instead.
	 */
	public static function function( string $name, string $version, string $replacement = '' ): void {
		_deprecated_function( esc_html( $name ), esc_html( $version ), esc_html( $replacement ) );
	}

	/**
	 * WordPress reports a deprecated hook: record ours.
	 *
	 * @param string $hook        Hook.
	 * @param string $replacement Replacement.
	 * @param string $version     Version.
	 * @param string $message     Message.
	 */
	public static function note_hook( string $hook, string $replacement, string $version, string $message ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( 0 === strpos( $hook, 'zestcart_' ) ) {
			self::note( 'hook', $hook, $replacement, $version );
		}
	}

	/**
	 * WordPress reports a deprecated function: record ours.
	 *
	 * @param string $name        Function.
	 * @param string $replacement Replacement.
	 * @param string $version     Version.
	 */
	public static function note_function( string $name, string $replacement, string $version ): void {
		if ( false !== stripos( $name, 'zestcart' ) ) {
			self::note( 'function', $name, $replacement, $version );
		}
	}

	/**
	 * Stores one use (name, what replaces it, when it was last seen).
	 *
	 * @param string $kind        hook or function.
	 * @param string $name        Name.
	 * @param string $replacement Replacement.
	 * @param string $version     Version.
	 */
	private static function note( string $kind, string $name, string $replacement, string $version ): void {
		if ( isset( self::$noted[ $name ] ) ) {
			return;
		}
		self::$noted[ $name ] = true;
		$seen                 = get_option( self::SEEN, array() );
		$seen                 = is_array( $seen ) ? $seen : array();
		$seen[ $name ]        = array(
			'kind'        => $kind,
			'name'        => $name,
			'replacement' => $replacement,
			'version'     => $version,
			'last_seen'   => gmdate( 'Y-m-d H:i:s' ),
		);
		update_option( self::SEEN, $seen, false );
	}

	/**
	 * What add-ons on this site still use, for Settings → Extensions.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function seen(): array {
		$seen = get_option( self::SEEN, array() );
		return is_array( $seen ) ? array_values( $seen ) : array();
	}
}
