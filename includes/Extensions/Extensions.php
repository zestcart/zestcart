<?php
/**
 * Extensions: plugins that declare themselves with a zestcart.json manifest.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Extensions;

use Throwable;
use WP_Error;
use ZestCart\Support\Fields;

defined( 'ABSPATH' ) || exit;

/**
 * An extension is an ordinary WordPress plugin with a `zestcart.json` next to its main
 * file. Its plugin file only needs the WordPress header; its code lives in the
 * manifest's `bootstrap` file, which ZestCart loads after its own services are ready,
 * and only when the manifest is valid and the store meets `requires`. An extension that
 * throws while loading is switched off for the request and its error is shown in
 * Settings → Extensions, so one bad extension can't take the store down.
 *
 * Manifest (version 1):
 *   manifest     1
 *   slug         a-z, 0-9, dashes (3–40); unique
 *   name, version, description, author, author_url
 *   text_domain  translates the manifest's own text (name, description, screen titles,
 *                settings labels) with the add-on's translations; defaults to the
 *                plugin header's Text Domain
 *   requires     { zestcart: "1.0", php: "8.1", wp: "6.7" } minimum versions
 *   bootstrap    PHP file inside the plugin, e.g. "src/bootstrap.php"
 *   permissions  what it touches, shown to the store owner (see PERMISSIONS)
 *   settings     declared fields (Support\Fields); core validates, stores and draws them
 *   admin        { script: "build/admin.js", screens: [ { id, section, title, icon } ] }:
 *                a script loaded on ZestCart admin pages (it registers screens and slot
 *                components through window.zestcart) and the screens it adds to core sections
 */
final class Extensions {

	public const MANIFEST    = 'zestcart.json';
	public const ERRORS      = 'zestcart_extension_errors';
	public const SECTIONS    = array( 'dashboard', 'orders', 'products', 'customers', 'settings' );
	public const PERMISSIONS = array( 'orders:read', 'orders:write', 'products:read', 'products:write', 'customers:read', 'customers:write', 'payments', 'shipping', 'emails', 'storefront', 'settings', 'network' );

	/**
	 * Discovered extensions, keyed by slug.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $list = null;

	/**
	 * Slugs that loaded.
	 *
	 * @var array<string, bool>
	 */
	private array $loaded = array();

	/**
	 * Finds manifests in active plugins (and any directory added with the
	 * `zestcart_extension_paths` filter).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		if ( null !== $this->list ) {
			return $this->list;
		}
		// Folders of the active plugins (network-active ones too), as WordPress itself lists them.
		$files = wp_get_active_and_valid_plugins();
		if ( is_multisite() ) {
			$files = array_merge( $files, wp_get_active_network_plugins() );
		}
		$dirs = array();
		foreach ( $files as $file ) {
			// Single-file plugins sit directly in the plugins folder and can't carry a manifest.
			if ( false !== strpos( plugin_basename( (string) $file ), '/' ) ) {
				$dirs[] = dirname( (string) $file );
			}
		}
		/**
		 * Adds directories that hold a zestcart.json (e.g. an extension inside a must-use plugin).
		 *
		 * @param array<int, string> $dirs Directories.
		 */
		$dirs = (array) apply_filters( 'zestcart_extension_paths', array_values( array_unique( $dirs ) ) );

		$errors     = get_option( self::ERRORS, array() );
		$errors     = is_array( $errors ) ? $errors : array();
		$this->list = array();
		foreach ( $dirs as $dir ) {
			$file = rtrim( (string) $dir, '/' ) . '/' . self::MANIFEST;
			if ( ! is_readable( $file ) ) {
				continue;
			}
			$ext = $this->read( $file );
			if ( isset( $this->list[ $ext['slug'] ] ) ) {
				/* translators: %s: directory. */
				$ext['problems'][] = sprintf( __( 'Another extension already uses this slug (%s).', 'zestcart' ), basename( (string) $this->list[ $ext['slug'] ]['dir'] ) );
				$ext['status']     = 'invalid';
				$ext['slug']      .= '~' . basename( (string) $dir );
			}
			if ( 'active' === $ext['status'] && isset( $errors[ $ext['slug'] ] ) && $errors[ $ext['slug'] ]['version'] === $ext['version'] ) {
				$ext['status']     = 'error';
				$ext['problems'][] = (string) $errors[ $ext['slug'] ]['message'];
			}
			$this->list[ $ext['slug'] ] = $ext;
		}
		ksort( $this->list );
		return $this->list;
	}

	/**
	 * Reads and checks one manifest.
	 *
	 * @param string $file Path to zestcart.json.
	 * @return array<string, mixed>
	 */
	public function read( string $file ): array {
		$dir      = dirname( $file );
		$raw      = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$m        = is_array( $raw ) ? $raw : array();
		$problems = array();
		$blocking = false;
		if ( ! is_array( $raw ) ) {
			$problems[] = __( 'zestcart.json isn’t valid JSON.', 'zestcart' );
			$blocking   = true;
		}
		if ( 1 !== (int) ( $m['manifest'] ?? 1 ) ) {
			$problems[] = __( 'This extension needs a newer ZestCart (manifest version).', 'zestcart' );
			$blocking   = true;
		}
		$slug = (string) ( $m['slug'] ?? '' );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', $slug ) ) {
			$problems[] = __( 'The slug must be 3–40 lowercase letters, numbers or dashes.', 'zestcart' );
			$blocking   = true;
			$slug       = sanitize_title( basename( $dir ) );
		}
		$version = (string) ( $m['version'] ?? '' );
		if ( ! preg_match( '/^\d+\.\d+(\.\d+)?([-+][0-9A-Za-z.-]+)?$/', $version ) ) {
			$problems[] = __( 'The version must look like 1.0.0.', 'zestcart' );
			$blocking   = true;
		}

		// Requirements.
		$requires     = array_map( 'strval', is_array( $m['requires'] ?? null ) ? $m['requires'] : array() );
		$have         = array(
			'zestcart' => ZESTCART_VERSION,
			'php'      => PHP_VERSION,
			'wp'       => (string) get_bloginfo( 'version' ),
		);
		$names        = array(
			'zestcart' => 'ZestCart',
			'php'      => 'PHP',
			'wp'       => 'WordPress',
		);
		$incompatible = false;
		foreach ( $names as $k => $label ) {
			if ( isset( $requires[ $k ] ) && '' !== $requires[ $k ] && version_compare( $have[ $k ], $requires[ $k ], '<' ) ) {
				/* translators: 1: software, 2: version needed, 3: version installed. */
				$problems[]   = sprintf( __( 'Needs %1$s %2$s or newer (this site has %3$s).', 'zestcart' ), $label, $requires[ $k ], $have[ $k ] );
				$incompatible = true;
			}
		}

		// Code to load.
		$bootstrap = (string) ( $m['bootstrap'] ?? '' );
		$path      = '';
		if ( '' !== $bootstrap ) {
			$real = realpath( $dir . '/' . ltrim( $bootstrap, '/' ) );
			$base = realpath( $dir );
			if ( ! $real || ! $base || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) || '.php' !== substr( $real, -4 ) ) {
				/* translators: %s: file. */
				$problems[] = sprintf( __( 'The bootstrap file “%s” is missing or outside the extension.', 'zestcart' ), $bootstrap );
				$blocking   = true;
			} else {
				$path = $real;
			}
		}

		// Permissions (declared; shown to the owner and checked in Market review).
		$permissions = array();
		foreach ( (array) ( $m['permissions'] ?? array() ) as $p ) {
			if ( in_array( (string) $p, self::PERMISSIONS, true ) ) {
				$permissions[] = (string) $p;
			} else {
				/* translators: %s: permission. */
				$problems[] = sprintf( __( 'Unknown permission “%s” (ignored).', 'zestcart' ), (string) $p );
			}
		}

		// Admin script and screens.
		$admin = array(
			'script'  => '',
			'style'   => '',
			'screens' => array(),
		);
		$raw   = is_array( $m['admin'] ?? null ) ? $m['admin'] : array();
		if ( ! empty( $raw['script'] ) ) {
			$real = realpath( $dir . '/' . ltrim( (string) $raw['script'], '/' ) );
			$base = realpath( $dir );
			if ( ! $real || ! $base || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) || '.js' !== substr( $real, -3 ) ) {
				/* translators: %s: file. */
				$problems[] = sprintf( __( 'The admin script “%s” is missing or outside the extension.', 'zestcart' ), (string) $raw['script'] );
				$blocking   = true;
			} else {
				$admin['script'] = substr( $real, strlen( $base ) + 1 );
			}
		}
		if ( ! empty( $raw['style'] ) ) {
			$real = realpath( $dir . '/' . ltrim( (string) $raw['style'], '/' ) );
			$base = realpath( $dir );
			if ( ! $real || ! $base || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) || '.css' !== substr( $real, -4 ) ) {
				/* translators: %s: file. */
				$problems[] = sprintf( __( 'The admin stylesheet “%s” is missing or outside the extension.', 'zestcart' ), (string) $raw['style'] );
			} else {
				$admin['style'] = substr( $real, strlen( $base ) + 1 );
			}
		}
		foreach ( (array) ( $raw['screens'] ?? array() ) as $screen ) {
			$sid     = (string) ( $screen['id'] ?? '' );
			$section = (string) ( $screen['section'] ?? '' );
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,39}$/', $sid ) || ! in_array( $section, self::SECTIONS, true ) || '' === trim( (string) ( $screen['title'] ?? '' ) ) ) {
				/* translators: %s: screen id. */
				$problems[] = sprintf( __( 'Screen “%s” needs an id, a title and a section (dashboard, orders, products, customers or settings).', 'zestcart' ), $sid );
				$blocking   = true;
				continue;
			}
			$admin['screens'][] = array(
				'id'      => $sid,
				'section' => $section,
				'title'   => sanitize_text_field( (string) $screen['title'] ),
				'icon'    => sanitize_key( (string) ( $screen['icon'] ?? 'box' ) ),
			);
		}
		if ( $admin['screens'] && '' === $admin['script'] ) {
			$problems[] = __( 'Screens need an admin script to draw them.', 'zestcart' );
			$blocking   = true;
		}

		$settings = Fields::define( $m['settings'] ?? array() );
		if ( $settings['problems'] ) {
			$problems = array_merge( $problems, $settings['problems'] );
			$blocking = true;
		}

		$status = $blocking ? 'invalid' : ( $incompatible ? 'incompatible' : 'active' );
		$domain = sanitize_key( (string) ( $m['text_domain'] ?? '' ) );
		if ( '' === $domain ) {
			$domain = self::header_domain( $dir );
		}

		return array(
			'slug'        => $slug,
			'text_domain' => $domain,
			'name'        => sanitize_text_field( (string) ( $m['name'] ?? $slug ) ),
			'version'     => $version,
			'description' => sanitize_text_field( (string) ( $m['description'] ?? '' ) ),
			'author'      => sanitize_text_field( (string) ( $m['author'] ?? '' ) ),
			'author_url'  => esc_url_raw( (string) ( $m['author_url'] ?? '' ) ),
			'requires'    => $requires,
			'permissions' => array_values( array_unique( $permissions ) ),
			'settings'    => $settings['fields'],
			'admin'       => $admin,
			'status'      => $status,
			'problems'    => $problems,
			'dir'         => $dir,
			'bootstrap'   => $path,
		);
	}

	/**
	 * Loads every active extension's bootstrap. Runs once ZestCart's services exist.
	 */
	public function load(): void {
		foreach ( $this->all() as $slug => $ext ) {
			if ( 'active' !== $ext['status'] || '' === $ext['bootstrap'] || isset( $this->loaded[ $slug ] ) ) {
				continue;
			}
			try {
				// The bootstrap sees $extension (its manifest data) and nothing else of ours.
				( static function ( string $zestcart_extension_file, array $extension ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- available to the included file.
					require $zestcart_extension_file;
				} )( $ext['bootstrap'], $ext );
				$this->loaded[ $slug ] = true;
				/**
				 * Fires after an extension's bootstrap file has loaded.
				 *
				 * @param string $slug      Extension slug.
				 * @param array  $extension Manifest data.
				 */
				do_action( 'zestcart_extension_loaded', $slug, $ext );
			} catch ( Throwable $e ) {
				$this->fail( $slug, $ext['version'], $e );
			}
		}
		/**
		 * Fires once all extensions have loaded.
		 */
		do_action( 'zestcart_extensions_loaded' );
	}

	/**
	 * Records an extension that broke, so it stays off until its version changes or the owner retries.
	 *
	 * @param string    $slug    Slug.
	 * @param string    $version Version that failed.
	 * @param Throwable $e       Error.
	 */
	private function fail( string $slug, string $version, Throwable $e ): void {
		$errors          = get_option( self::ERRORS, array() );
		$errors          = is_array( $errors ) ? $errors : array();
		$errors[ $slug ] = array(
			'version' => $version,
			/* translators: 1: error, 2: file, 3: line. */
			'message' => sprintf( __( 'Switched off after an error while loading: %1$s (%2$s:%3$d).', 'zestcart' ), $e->getMessage(), basename( $e->getFile() ), $e->getLine() ),
			'at'      => gmdate( 'Y-m-d H:i:s' ),
		);
		update_option( self::ERRORS, $errors, false );
		if ( isset( $this->list[ $slug ] ) ) {
			$this->list[ $slug ]['status']     = 'error';
			$this->list[ $slug ]['problems'][] = $errors[ $slug ]['message'];
		}
	}

	/**
	 * Clears a recorded error so the extension loads again on the next request.
	 *
	 * @param string $slug Slug.
	 */
	public function retry( string $slug ): void {
		$errors = get_option( self::ERRORS, array() );
		if ( is_array( $errors ) && isset( $errors[ $slug ] ) ) {
			unset( $errors[ $slug ] );
			update_option( self::ERRORS, $errors, false );
		}
		$this->list = null;
	}

	/**
	 * One extension, or null.
	 *
	 * @param string $slug Slug.
	 * @return array<string, mixed>|null
	 */
	public function get( string $slug ): ?array {
		return $this->all()[ $slug ] ?? null;
	}

	/**
	 * Whether an extension's code is running.
	 *
	 * @param string $slug Slug.
	 */
	public function is_active( string $slug ): bool {
		return isset( $this->loaded[ $slug ] ) || ( 'active' === ( $this->get( $slug )['status'] ?? '' ) && '' === ( $this->get( $slug )['bootstrap'] ?? '' ) );
	}

	/**
	 * Admin scripts and screens of the extensions that loaded, for Admin::enqueue().
	 *
	 * @return array<int, array{slug: string, version: string, script_url: string, style_url: string, screens: array<int, array<string, string>>}>
	 */
	public function admin_assets(): array {
		$out = array();
		foreach ( $this->all() as $slug => $ext ) {
			if ( ! $this->is_active( $slug ) || '' === ( $ext['admin']['script'] ?? '' ) ) {
				continue;
			}

			$script = self::url( $ext['dir'], $ext['admin']['script'] );

			// An extension folder outside the plugins and must-use plugins folders has no public URL
			// WordPress can work out. Loading the empty string would make the browser fetch the
			// admin page itself as a script, so its admin assets are skipped.
			if ( '' === $script ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( sprintf( 'ZestCart: extension "%s" is outside the plugins folders, so its admin assets cannot be loaded.', $slug ) );
				}
				continue;
			}

			$out[] = array(
				'slug'       => $slug,
				'version'    => $ext['version'],
				'script_url' => $script,
				'style_url'  => '' !== ( $ext['admin']['style'] ?? '' ) ? self::url( $ext['dir'], $ext['admin']['style'] ) : '',
				'screens'    => array_map(
					fn( $screen ) => array_merge( $screen, array( 'title' => $this->t( $ext, (string) $screen['title'] ) ) ),
					$ext['admin']['screens']
				),
			);
		}
		return $out;
	}

	/**
	 * Whether a folder sits inside the plugins or must-use plugins folder.
	 *
	 * Both sides are canonicalised first (see canonical()): `.` and `..` segments are resolved and
	 * symlinks followed, so `plugins/../../somewhere` or a link out of the plugins folder can't pass
	 * by its spelling. Whole folder names are compared, so a sibling such as /plugins-old is not
	 * inside /plugins.
	 *
	 * One kind of symlink does count: a plugin folder that is itself a symlink in the plugins
	 * folder, which WordPress registers (wp_register_plugin_realpath(), $wp_plugin_paths) and
	 * serves through plugins_url(). Its resolved folder is compared with what WordPress
	 * registered, never with the path as typed.
	 *
	 * @param string $dir Folder.
	 */
	public static function is_in_plugins_dir( string $dir ): bool {
		$path = self::canonical( $dir );
		if ( '' === $path ) {
			return false;
		}
		$roots = array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR );
		// Symlinked plugin folders, as WordPress registered them when it loaded those plugins.
		global $wp_plugin_paths;
		foreach ( is_array( $wp_plugin_paths ) ? $wp_plugin_paths : array() as $link => $target ) {
			if ( self::canonical( dirname( (string) $link ) ) === self::canonical( WP_PLUGIN_DIR ) || self::canonical( dirname( (string) $link ) ) === self::canonical( WPMU_PLUGIN_DIR ) ) {
				$roots[] = (string) $target;
			}
		}
		foreach ( $roots as $root ) {
			$base = self::canonical( (string) $root );
			if ( '' !== $base && '/' !== $base && str_starts_with( $path, $base ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A folder's canonical path with one trailing slash, or '' when it can't be worked out.
	 *
	 * The deepest part that exists is resolved with realpath() (symlinks followed, `.` and `..`
	 * removed); the part that doesn't exist yet is appended only if it has no `.` or `..` segment.
	 *
	 * @param string $dir Folder.
	 */
	public static function canonical( string $dir ): string {
		$dir = wp_normalize_path( $dir );
		if ( '' === $dir || ! preg_match( '#^([a-zA-Z]:)?/#', $dir ) ) {
			return ''; // Only absolute paths.
		}
		$rest = array();
		$head = untrailingslashit( $dir );
		while ( '' !== $head && false === realpath( $head ) ) {
			$part = basename( $head );
			if ( '.' === $part || '..' === $part ) {
				return '';
			}
			array_unshift( $rest, $part );
			$parent = dirname( $head );
			if ( $parent === $head ) {
				return '';
			}
			$head = $parent;
		}
		$real = realpath( '' === $head ? '/' : $head );
		if ( false === $real ) {
			return '';
		}
		return trailingslashit( wp_normalize_path( $real ) . ( $rest ? '/' . implode( '/', $rest ) : '' ) );
	}

	/**
	 * Public URL of a file inside an extension folder, or '' when the folder isn't in the plugins
	 * or must-use plugins folder (WordPress can't serve it from anywhere else it knows).
	 *
	 * @param string $dir  Extension folder.
	 * @param string $file Path inside it.
	 */
	private static function url( string $dir, string $file ): string {
		if ( ! self::is_in_plugins_dir( $dir ) ) {
			return '';
		}
		return plugins_url( ltrim( $file, '/' ), rtrim( wp_normalize_path( $dir ), '/' ) . '/' . self::MANIFEST );
	}

	/**
	 * Option name for an extension's settings.
	 *
	 * @param string $slug Slug.
	 */
	private static function option( string $slug ): string {
		return 'zestcart_ext_' . str_replace( '-', '_', $slug );
	}

	/**
	 * All of an extension's settings, defaults filled in.
	 *
	 * @param string $slug Slug.
	 * @return array<string, mixed>
	 */
	public function settings( string $slug ): array {
		$ext = $this->get( $slug );
		if ( ! $ext ) {
			return array();
		}
		$saved = get_option( self::option( $slug ), array() );
		return Fields::values( $ext['settings'], is_array( $saved ) ? $saved : array() );
	}

	/**
	 * One setting. Extensions read their own settings with this.
	 *
	 * @param string $slug Slug.
	 * @param string $key  Field key.
	 * @return mixed
	 */
	public function setting( string $slug, string $key ) {
		return $this->settings( $slug )[ $key ] ?? null;
	}

	/**
	 * Validates and stores settings.
	 *
	 * @param string               $slug  Slug.
	 * @param array<string, mixed> $input Submitted values.
	 * @return array<string, mixed>|WP_Error Saved values.
	 */
	public function save_settings( string $slug, array $input ) {
		$ext = $this->get( $slug );
		if ( ! $ext || 'invalid' === $ext['status'] ) {
			return new WP_Error( 'zestcart_not_found', __( 'Extension not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$clean = Fields::clean( $ext['settings'], $input, $this->settings( $slug ) );
		/**
		 * Extra checks on an extension's settings. Return field errors keyed by field key.
		 *
		 * @param array<string, string> $errors Errors so far.
		 * @param array                 $values Cleaned values.
		 * @param string                $slug   Extension slug.
		 */
		$errors = (array) apply_filters( 'zestcart_extension_settings_errors', $clean['errors'], $clean['values'], $slug );
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_settings',
				__( 'Check the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		update_option( self::option( $slug ), $clean['values'], false );
		/**
		 * Fires after an extension's settings are saved.
		 *
		 * @param string $slug   Extension slug.
		 * @param array  $values New values.
		 */
		do_action( 'zestcart_extension_settings_saved', $slug, $clean['values'] );
		return $clean['values'];
	}

	/**
	 * What a permission means, for the store owner.
	 *
	 * @param string $permission Permission key.
	 */
	public static function permission_label( string $permission ): string {
		$labels = array(
			'orders:read'     => __( 'See orders', 'zestcart' ),
			'orders:write'    => __( 'Change orders', 'zestcart' ),
			'products:read'   => __( 'See products', 'zestcart' ),
			'products:write'  => __( 'Change products', 'zestcart' ),
			'customers:read'  => __( 'See customers', 'zestcart' ),
			'customers:write' => __( 'Change customers', 'zestcart' ),
			'payments'        => __( 'Take payments', 'zestcart' ),
			'shipping'        => __( 'Add delivery options', 'zestcart' ),
			'emails'          => __( 'Send emails', 'zestcart' ),
			'storefront'      => __( 'Change the storefront', 'zestcart' ),
			'settings'        => __( 'Keep its own settings', 'zestcart' ),
			'network'         => __( 'Connect to outside services', 'zestcart' ),
		);
		return $labels[ $permission ] ?? $permission;
	}

	/**
	 * The manifest's own text in the admin's language, from the add-on's translations
	 * (loaded by its bootstrap). Unchanged when there are none.
	 *
	 * @param array<string, mixed> $ext  Extension.
	 * @param string               $text Text from zestcart.json.
	 */
	private function t( array $ext, string $text ): string {
		$domain = (string) ( $ext['text_domain'] ?? '' );
		if ( '' === $domain || '' === $text ) {
			return $text;
		}
		// phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain -- the add-on's own strings, from its manifest.
		return translate( $text, $domain );
	}

	/**
	 * A declared settings field with its words translated.
	 *
	 * @param array<string, mixed> $ext   Extension.
	 * @param array<string, mixed> $field Field.
	 * @return array<string, mixed>
	 */
	private function translate_field( array $ext, array $field ): array {
		foreach ( array( 'label', 'help', 'placeholder', 'section' ) as $k ) {
			if ( isset( $field[ $k ] ) ) {
				$field[ $k ] = $this->t( $ext, (string) $field[ $k ] );
			}
		}
		if ( ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
			$field['options'] = array_map( fn( $label ) => $this->t( $ext, (string) $label ), $field['options'] );
		}
		return $field;
	}

	/**
	 * Text Domain from the header of the plugin's main file in this folder, or ''.
	 *
	 * @param string $dir Extension folder.
	 */
	private static function header_domain( string $dir ): string {
		foreach ( (array) glob( $dir . '/*.php' ) as $file ) {
			$head = get_file_data(
				(string) $file,
				array(
					'name'   => 'Plugin Name',
					'domain' => 'Text Domain',
				)
			);
			if ( '' !== $head['name'] ) {
				return sanitize_key( $head['domain'] );
			}
		}
		return '';
	}

	/**
	 * Admin/REST shape (no paths, no secrets).
	 *
	 * @param array<string, mixed> $ext Extension.
	 * @return array<string, mixed>
	 */
	public function to_array( array $ext ): array {
		$browser = Fields::for_browser( $ext['settings'], $this->settings( $ext['slug'] ) );
		return array(
			'slug'        => $ext['slug'],
			'name'        => $this->t( $ext, $ext['name'] ),
			'version'     => $ext['version'],
			'description' => $this->t( $ext, $ext['description'] ),
			'author'      => $ext['author'],
			'author_url'  => $ext['author_url'],
			'requires'    => $ext['requires'],
			'status'      => 'active' === $ext['status'] && '' !== $ext['bootstrap'] && ! isset( $this->loaded[ $ext['slug'] ] ) ? 'error' : $ext['status'],
			'problems'    => $ext['problems'],
			'permissions' => array_map(
				static fn( $p ) => array(
					'key'   => $p,
					'label' => self::permission_label( $p ),
				),
				$ext['permissions']
			),
			'fields'      => array_map( fn( $f ) => $this->translate_field( $ext, $f ), $ext['settings'] ),
			'values'      => $browser['values'],
			'saved'       => $browser['saved'],
		);
	}
}
