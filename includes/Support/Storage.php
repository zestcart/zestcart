<?php
/**
 * Where ZestCart keeps files.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Every file ZestCart writes goes in one folder named after the plugin, inside the uploads
 * folder: uploads/zestcart/<area> (downloads, documents). Each folder gets a deny-all
 * .htaccess and an empty index.html. Files there are served through PHP after a permission
 * check, never by their URL. ZestCart never writes to its own plugin folder, to wp-content
 * itself or outside the WordPress install, never moves files it didn't just receive, and never
 * stores a file that is code or an archive that contains code (see check_archive()).
 */
final class Storage {

	/** The folder inside uploads, named after the plugin slug. */
	public const ROOT = 'zestcart';

	/**
	 * Folders used before 0.1.15. Files there are left where they are (nothing is moved or
	 * copied); read_dirs() and current_path() find them.
	 */
	private const LEGACY = array(
		'zestcart_uploads'   => 'downloads',
		'zestcart-documents' => 'documents',
	);

	/**
	 * Archive signatures (magic bytes at the start of the file). ZIP is opened and checked;
	 * the others can't be read here, so they are refused whatever the file is called.
	 */
	private const MAGIC = array(
		"\x1f\x8b"           => 'gzip',
		'BZh'                => 'bzip2',
		"7z\xbc\xaf\x27\x1c" => '7z',
		"Rar!\x1a\x07"       => 'rar',
		"\xfd7zXZ\x00"       => 'xz',
		"\x28\xb5\x2f\xfd"   => 'zstd',
		'MSCF'               => 'cab',
		"\x1f\x9d"           => 'compress',
		"\x60\xea"           => 'arj',
		'!<arch>'            => 'ar',
		'xar!'               => 'xar',
	);

	/**
	 * Signatures of programs an operating system runs (Windows, Linux, macOS, Java classes,
	 * WebAssembly).
	 */
	private const PROGRAMS = array( 'MZ', "\x7fELF", "\xcf\xfa\xed\xfe", "\xce\xfa\xed\xfe", "\xfe\xed\xfa\xce", "\xfe\xed\xfa\xcf", "\xca\xfe\xba\xbe", "\x00asm" );

	/**
	 * Server code and server settings. Refused by extension, also when hidden in a double
	 * extension such as x.php.jpg.
	 */
	private const SERVER_CODE = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'phtml', 'phar', 'inc', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'zsh', 'asp', 'aspx', 'jsp', 'htaccess', 'htpasswd', 'user.ini', 'shtml' );

	/**
	 * Code a browser or an operating system runs. Refused by extension.
	 */
	private const CLIENT_CODE = array(
		// Browser code.
		'js',
		'mjs',
		'cjs',
		'jsx',
		'wasm',
		'html',
		'htm',
		'xhtml',
		'xht',
		'svg',
		'svgz',
		'hta',
		'swf',
		'xsl',
		'xslt',
		// Programs and scripts an operating system runs.
		'exe',
		'msi',
		'dll',
		'com',
		'scr',
		'bat',
		'cmd',
		'ps1',
		'vbs',
		'vbe',
		'wsf',
		'jar',
		'class',
		'apk',
		'dmg',
		'pkg',
		'deb',
		'rpm',
		'bin',
		'command',
		'run',
		'elf',
		'so',
		'dylib',
		'lnk',
		'reg',
	);

	/**
	 * Document formats that are ZIP files inside (EPUB, Office, OpenDocument). Their pages are
	 * XHTML/SVG, so an .xhtml, .html or .svg file without script is allowed in them, and Office's
	 * own .bin parts (printer settings and the like); every other code type is refused there too.
	 */
	private const DOCUMENTS = array( 'epub', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp' );

	/** What a document format may contain that is code elsewhere. */
	private const DOCUMENT_PARTS = array( 'xhtml', 'xht', 'html', 'htm', 'svg', 'bin' );

	/**
	 * A protected folder inside uploads/zestcart, created (with its guards) when needed.
	 *
	 * @param string $area downloads, documents or addons ('' for the root).
	 * @return string Absolute path without a trailing slash, or '' when uploads isn't writable.
	 */
	public static function dir( string $area = '' ): string {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || '' === (string) $uploads['basedir'] ) {
			return '';
		}
		$root = untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ) . '/' . self::ROOT;
		$dir  = '' === $area ? $root : $root . '/' . sanitize_file_name( $area );
		foreach ( array_unique( array( $root, $dir ) ) as $folder ) {
			if ( ! is_dir( $folder ) && ! wp_mkdir_p( $folder ) ) {
				return '';
			}
			self::guard( $folder );
		}
		return $dir;
	}

	/**
	 * Adds a deny-all .htaccess (Apache) and an empty index.html (no folder listing). On Nginx,
	 * file names are random and files are only served through PHP after a permission check.
	 *
	 * @param string $dir Folder.
	 */
	public static function guard( string $dir ): void {
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixed rule, written once.
		}
		if ( ! file_exists( $dir . '/index.html' ) ) {
			file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- an empty file, written once.
		}
	}

	/**
	 * Migration step 28. Version 0.1.15 moved the folders older versions used into
	 * uploads/zestcart here. Nothing is moved any more: old files stay where they are, and
	 * read_dirs() and current_path() find them. The step is kept, doing nothing, so the step
	 * numbers stay the same.
	 */
	public static function migrate_legacy(): void {
	}

	/**
	 * Folders a stored file may be read from: uploads/zestcart/<area>, then the folder versions
	 * before 0.1.15 used for it, when it is still there.
	 *
	 * @param string $area downloads or documents.
	 * @return string[] Absolute paths without a trailing slash.
	 */
	public static function read_dirs( string $area ): array {
		$current = self::dir( $area );
		$dirs    = '' === $current ? array() : array( $current );
		$uploads = wp_upload_dir( null, false );
		$base    = untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
		foreach ( self::LEGACY as $old => $legacy_area ) {
			if ( $legacy_area === $area && '' !== $base && is_dir( "$base/$old" ) ) {
				$dirs[] = "$base/$old";
			}
		}
		return $dirs;
	}

	/**
	 * Where a file saved under a pre-0.1.15 path is now: in uploads/zestcart if 0.1.15 moved it
	 * there, otherwise where it was saved.
	 *
	 * @param string $path Path as it was saved.
	 */
	public static function current_path( string $path ): string {
		$uploads = wp_upload_dir( null, false );
		$base    = untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
		$path    = wp_normalize_path( $path );
		foreach ( self::LEGACY as $old => $area ) {
			if ( str_starts_with( $path, "$base/$old/" ) ) {
				$moved = "$base/" . self::ROOT . "/$area/" . substr( $path, strlen( "$base/$old/" ) );
				return file_exists( $moved ) ? $moved : $path;
			}
		}
		return $path;
	}

	/**
	 * The code type a file name has, or '': its extension when that is code, server code hidden
	 * in a double extension (x.php.jpg), or a server settings file (.htaccess).
	 *
	 * @param string $name File name (any case).
	 */
	private static function code_type( string $name ): string {
		$name = strtolower( basename( $name ) );
		foreach ( self::SERVER_CODE as $ext ) {
			if ( str_ends_with( $name, '.' . $ext ) || $ext === $name || '.' . $ext === $name || str_contains( $name, '.' . $ext . '.' ) ) {
				return $ext;
			}
		}
		foreach ( self::CLIENT_CODE as $ext ) {
			if ( str_ends_with( $name, '.' . $ext ) ) {
				return $ext;
			}
		}
		return '';
	}

	/**
	 * What the first bytes of a file say it is: 'zip', 'tar', another archive type, 'php',
	 * 'program', 'markup' (HTML, SVG or script a browser runs) or ''.
	 *
	 * @param string $head The first 1 KB or more.
	 */
	private static function sniff( string $head ): string {
		if ( str_starts_with( $head, "PK\x03\x04" ) || str_starts_with( $head, "PK\x05\x06" ) || str_starts_with( $head, "PK\x07\x08" ) ) {
			return 'zip';
		}
		foreach ( self::MAGIC as $magic => $type ) {
			if ( str_starts_with( $head, $magic ) ) {
				return $type;
			}
		}
		if ( 'ustar' === substr( $head, 257, 5 ) ) {
			return 'tar';
		}
		foreach ( self::PROGRAMS as $magic ) {
			if ( str_starts_with( $head, $magic ) ) {
				return 'program';
			}
		}
		$start = ltrim( substr( $head, 0, 64 ), "\xEF\xBB\xBF \t\r\n" );
		if ( 0 === stripos( $start, '<?php' ) || str_starts_with( $start, '<?=' ) || str_starts_with( $start, '#!' ) ) {
			return 'php';
		}
		if ( self::is_text( $head ) && preg_match( '/<\s*(script|html|svg|iframe|object|embed)\b|<!doctype\s+html|\bjavascript\s*:/i', $head ) ) {
			return 'markup';
		}
		return '';
	}

	/**
	 * Whether bytes look like text (no NUL bytes), so binary files such as images and fonts
	 * aren't searched for markup.
	 *
	 * @param string $bytes Start of a file.
	 */
	private static function is_text( string $bytes ): bool {
		return '' !== $bytes && ! str_contains( $bytes, "\0" );
	}

	/**
	 * Checks a file before it's stored, by its name and by what it contains.
	 *
	 * - A file that is code (PHP, JavaScript, HTML, SVG, a program, server settings …), by its
	 *   name or by its first bytes, is refused.
	 * - A ZIP (found by its signature or because it opens as one: .docx, .epub and friends are
	 *   ZIPs too) is opened, and refused if any file in it is code by name or by content, or is
	 *   another archive. EPUB and Office files may hold their own XHTML/SVG pages, without script.
	 * - Any other archive (tar, gzip, 7z, rar …) is refused, as its contents can't be checked.
	 *
	 * @param string $path File on disk.
	 * @param string $name Its file name.
	 * @return true|\WP_Error
	 */
	public static function check_archive( string $path, string $name ) {
		$refuse = static fn( string $why ) => new \WP_Error( 'zestcart_archive_code', $why, array( 'status' => 415 ) );
		if ( '' !== self::code_type( $name ) ) {
			/* translators: %s: file name. */
			return $refuse( sprintf( __( '%s is code (a script, web page or program), so it can’t be stored.', 'zestcart' ), $name ) );
		}
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading an upload's first bytes.
		if ( ! $handle ) {
			return $refuse( __( 'That file couldn’t be read.', 'zestcart' ) );
		}
		$head  = (string) fread( $handle, 1024 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$phar  = false;
		$carry = '';
		rewind( $handle );
		while ( ! feof( $handle ) && ! $phar ) {
			$chunk = (string) fread( $handle, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$phar  = false !== stripos( $carry . $chunk, '__halt_compiler' );
			$carry = substr( $chunk, -20 );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$type = self::sniff( $head );
		if ( $phar || in_array( $type, array( 'php', 'program', 'markup' ), true ) ) {
			/* translators: %s: file name. */
			return $refuse( sprintf( __( '%s contains code (a script, web page or program), so it can’t be stored.', 'zestcart' ), $name ) );
		}

		$zip    = class_exists( 'ZipArchive' ) ? new \ZipArchive() : null;
		$opened = $zip && true === $zip->open( $path, \ZipArchive::RDONLY );
		if ( 'zip' === $type && ! $zip ) {
			return $refuse( __( 'This server can’t open ZIP files (the PHP zip extension is missing), so the archive can’t be checked. Ask your host to turn it on.', 'zestcart' ) );
		}
		if ( 'zip' === $type && ! $opened ) {
			return $refuse( __( 'That ZIP file couldn’t be opened.', 'zestcart' ) );
		}
		if ( ! $opened ) {
			return '' === $type ? true : $refuse(
				/* translators: %s: archive type, such as tar or 7z. */
				sprintf( __( 'This is a %s archive. Only ZIP archives can be added, so their contents can be checked.', 'zestcart' ), $type )
			);
		}

		$document = in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), self::DOCUMENTS, true );
		$found    = '';
		for ( $i = 0; $i < $zip->numFiles && '' === $found; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive's property.
			$entry = (string) $zip->getNameIndex( $i );
			if ( str_ends_with( $entry, '/' ) ) {
				continue; // A folder.
			}
			$inner = (string) $zip->getFromIndex( $i, 4096 );
			$code  = self::code_type( $entry );
			$kind  = self::sniff( $inner );
			if ( $document && ( in_array( $code, self::DOCUMENT_PARTS, true ) || ( '' === $code && 'markup' === $kind ) ) ) {
				// A page or part of the document itself: fine, as long as nothing in it runs.
				$page = (string) $zip->getFromIndex( $i, 4194304 ); // The whole page, up to 4 MB.
				$runs = ! self::is_text( $inner ) ? false : ( strlen( $page ) >= 4194304 || (bool) preg_match( '/<\s*(script|iframe|object|embed)\b|\son[a-z]+\s*=|\bjavascript\s*:/i', $page ) );
				$code = $runs ? ( '' !== $code ? $code : 'script' ) : '';
				$kind = 'markup' === $kind ? '' : $kind;
			}
			if ( '' !== $code || '' !== $kind || (bool) preg_match( '/\.(zip|tar|tgz|gz|bz2|xz|7z|rar|phar|jar)$/i', $entry ) || false !== stripos( $inner, '__halt_compiler' ) ) {
				$found = $entry;
			}
		}
		$zip->close();
		if ( '' !== $found ) {
			/* translators: %s: file inside the archive. */
			return $refuse( sprintf( __( 'This archive contains code (a script, web page or program) or another archive (%s), so it can’t be stored. Remove it and try again.', 'zestcart' ), $found ) );
		}
		return true;
	}
}
