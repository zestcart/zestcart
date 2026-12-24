<?php
/**
 * WP-CLI: `wp zestcart make …`, the add-on generator. Only in the build from zestcart.io: it
 * writes PHP files, so it is left out of the WordPress.org build (see bin/build-release.sh).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Cli;

use WP_CLI;
use ZestCart\Extensions\Extensions;
use ZestCart\Extensions\Scaffold;

defined( 'ABSPATH' ) || exit;

/**
 * Creates add-on drafts for developers.
 */
final class MakeCommand {

	/**
	 * Creates a new add-on, outside the plugins folder by default.
	 *
	 * ## OPTIONS
	 *
	 * <kind>
	 * : extension, gateway or shipping.
	 *
	 * <slug>
	 * : Folder and slug, e.g. bulk-import.
	 *
	 * [--name=<name>]
	 * : Name shown to store owners.
	 *
	 * [--screen=<section>]
	 * : Add an admin screen to a section: dashboard, orders, products, customers or settings.
	 *
	 * [--panel=<slot>]
	 * : Add a panel to a slot: order.sidebar, product.sidebar or dashboard.cards.
	 *
	 * [--author=<author>]
	 * : Author name.
	 *
	 * [--dir=<dir>]
	 * : A subfolder of uploads/zestcart/addons to create the add-on in, e.g. "client-work".
	 *   Add-ons are only ever written under uploads/zestcart/addons, the folder a plugin is
	 *   allowed to write to; copy the new add-on into wp-content/plugins yourself.
	 *
	 *
	 * ## EXAMPLES
	 *
	 *     wp zestcart make extension bulk-import --name="Bulk import" --screen=products
	 *     wp zestcart make gateway acme-pay --name="Acme Pay"
	 *     wp zestcart make shipping acme-courier --panel=order.sidebar
	 *     wp zestcart make extension bulk-import --dir=client-work
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Options.
	 */
	public static function make( array $args, array $assoc ): void {
		[ $kind, $slug ] = array_pad( $args, 2, '' );
		$files           = Scaffold::files( (string) $kind, (string) $slug, $assoc );
		if ( is_wp_error( $files ) ) {
			WP_CLI::error( $files->get_error_message() );
		}
		$parent = self::parent( (string) ( $assoc['dir'] ?? '' ) );
		if ( is_wp_error( $parent ) ) {
			WP_CLI::error( $parent->get_error_message() );
		}
		Scaffold::guard( self::default_parent() );
		if ( ! wp_mkdir_p( $parent ) ) {
			WP_CLI::error( sprintf( 'Couldn’t create %s.', $parent ) );
		}
		$dir     = $parent . '/' . $slug;
		$written = Scaffold::write( $dir, $files );
		if ( is_wp_error( $written ) ) {
			WP_CLI::error( $written->get_error_message() );
		}
		foreach ( array_keys( $files ) as $path ) {
			WP_CLI::log( '  ' . $slug . '/' . $path );
		}
		WP_CLI::success( sprintf( 'Created %1$s. Copy the %2$s folder into wp-content/plugins, activate it, then run: wp zestcart extension check %2$s', $dir, $slug ) );
	}

	/**
	 * Where a scaffold goes when --dir is not given.
	 *
	 * A plugin is not allowed to write into the plugins directory, and doing so silently would
	 * also be lost on the next update. The uploads folder is writable, per-site and backed up with
	 * the rest of the site's files; the folder is named after the plugin so it is obvious who
	 * created it.
	 */
	private static function default_parent(): string {
		return \ZestCart\Support\Storage::dir( 'addons' );
	}

	/**
	 * The folder a new add-on goes in: uploads/zestcart/addons, or a subfolder of it named by --dir.
	 *
	 * --dir is a relative path inside that folder. An absolute path, a `..` segment, or anything
	 * that resolves (symlinks followed) outside uploads/zestcart/addons is refused, so the command
	 * can only ever write there.
	 *
	 * @param string $sub --dir as given ('' for none).
	 * @return string|\WP_Error Absolute folder, without a trailing slash.
	 */
	private static function parent( string $sub ) {
		$base = self::default_parent();
		$sub  = wp_normalize_path( $sub );
		if ( '' === $sub ) {
			return $base;
		}
		$refuse = new \WP_Error( 'zestcart_scaffold_dir', sprintf( '--dir must be a folder inside %s, such as --dir=client-work (no absolute paths and no "..").', $base ) );
		if ( preg_match( '#^(/|[a-zA-Z]:)#', $sub ) ) {
			return $refuse; // Absolute.
		}
		$sub = trim( $sub, '/' );
		foreach ( explode( '/', $sub ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part || sanitize_file_name( $part ) !== $part ) {
				return $refuse;
			}
		}
		wp_mkdir_p( $base );
		$root   = Extensions::canonical( $base );
		$target = Extensions::canonical( $base . '/' . $sub );
		if ( '' === $root || '' === $target || ! str_starts_with( $target, $root ) ) {
			return $refuse;
		}
		return untrailingslashit( $target );
	}
}
