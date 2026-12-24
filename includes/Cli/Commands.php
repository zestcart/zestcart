<?php
/**
 * WP-CLI: `wp zestcart extension …` (and `wp zestcart make …` where MakeCommand ships).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Cli;

use WP_CLI;
use ZestCart\Extensions\Extensions;

defined( 'ABSPATH' ) || exit;

/**
 * Developer tools for building ZestCart add-ons.
 */
final class Commands {

	/**
	 * Registers the commands.
	 */
	public static function register(): void {
		// The add-on generator isn't in the WordPress.org build (it writes PHP files); zestcart.io's build has it.
		if ( class_exists( MakeCommand::class ) ) {
			WP_CLI::add_command( 'zestcart make', array( MakeCommand::class, 'make' ), array( 'shortdesc' => 'Create a ready-to-run ZestCart add-on: wp zestcart make <extension|gateway|shipping> <slug>.' ) );
		}
		WP_CLI::add_command( 'zestcart extension list', array( self::class, 'list_extensions' ), array( 'shortdesc' => 'List ZestCart extensions and whether they run.' ) );
		WP_CLI::add_command( 'zestcart extension check', array( self::class, 'check' ), array( 'shortdesc' => 'Check an add-on’s manifest and PHP files: wp zestcart extension check <slug-or-folder>.' ) );
	}

	/**
	 * Lists extensions.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Options.
	 */
	public static function list_extensions( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$rows = array();
		foreach ( zestcart()->extensions->all() as $ext ) {
			$rows[] = array(
				'slug'     => $ext['slug'],
				'name'     => $ext['name'],
				'version'  => $ext['version'],
				'status'   => $ext['status'],
				'problems' => implode( ' | ', $ext['problems'] ),
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'slug', 'name', 'version', 'status', 'problems' ) );
	}

	/**
	 * Checks an add-on: its manifest (as ZestCart reads it) and that every PHP file parses.
	 * Exits with an error when anything needs fixing, so it fits in CI.
	 *
	 * ## OPTIONS
	 *
	 * <extension>
	 * : Slug of an installed extension, or a folder holding zestcart.json.
	 *
	 * @param array<int, string> $args Positional.
	 */
	public static function check( array $args ): void {
		$target = (string) ( $args[0] ?? '' );
		$dir    = is_dir( $target ) ? $target : null;
		if ( ! $dir ) {
			$ext = zestcart()->extensions->get( $target );
			$dir = $ext ? (string) $ext['dir'] : null;
		}
		if ( ! $dir || ! is_readable( $dir . '/zestcart.json' ) ) {
			WP_CLI::error( sprintf( 'No zestcart.json found for "%s".', $target ) );
		}
		$problems = array();
		$m        = zestcart()->extensions->read( $dir . '/zestcart.json' );
		foreach ( $m['problems'] as $p ) {
			$problems[] = 'zestcart.json: ' . $p;
		}

		// Every PHP file must parse (checked in this process: nothing is run or executed).
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		$count = 0;
		foreach ( $files as $file ) {
			$path = wp_normalize_path( (string) $file );
			if ( '.php' !== substr( $path, -4 ) || false !== strpos( $path, '/vendor/' ) || false !== strpos( $path, '/node_modules/' ) ) {
				continue;
			}
			++$count;
			try {
				token_get_all( (string) file_get_contents( $path ), TOKEN_PARSE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			} catch ( \ParseError $e ) {
				$problems[] = sprintf( 'PHP syntax error in %s on line %d: %s', $path, $e->getLine(), $e->getMessage() );
			}
		}

		WP_CLI::log( sprintf( '%s %s: %s, %d PHP files, %d settings, %d screens.', $m['name'], $m['version'], $m['status'], $count, count( $m['settings'] ), count( $m['admin']['screens'] ?? array() ) ) );
		foreach ( $m['permissions'] as $p ) {
			WP_CLI::log( '  can: ' . \ZestCart\Extensions\Extensions::permission_label( $p ) );
		}
		if ( $problems ) {
			foreach ( $problems as $p ) {
				WP_CLI::warning( $p );
			}
			WP_CLI::error( sprintf( '%d problem(s) to fix.', count( $problems ) ) );
		}
		WP_CLI::success( 'Ready.' );
	}
}
