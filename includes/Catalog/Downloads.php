<?php
/**
 * Digital downloads.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use WP_Error;
use ZestCart\Orders\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Files for digital products, and the links buyers download them with.
 *
 * Files live in uploads/zestcart/downloads/{32 random hex}/{name}: never in the media
 * library, never linked directly. The folder is closed with .htaccess for Apache,
 * and the random folder names make paths unguessable on Nginx too.
 *
 * When an order is paid, every file of every digital item gets a permission row
 * (zestcart_downloads) with its own secret token, an optional download limit and an
 * optional expiry. Links are home_url( '?zestcart_download={token}' ); the file is
 * streamed by PHP only after the token, order status, limit and expiry check out.
 * Cancelled, failed and refunded orders lose their downloads.
 */
final class Downloads {

	public const META = '_downloads';


	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Products.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository   $orders   Orders.
	 * @param ProductRepository $products Products.
	 */
	public function __construct( OrderRepository $orders, ProductRepository $products ) {
		$this->orders   = $orders;
		$this->products = $products;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'zestcart_order_paid', array( $this, 'grant' ) );
		add_action( 'zestcart_order_status_changed', array( $this, 'on_status' ), 10, 3 );
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 0 );
	}

	// ---- Files ----

	/**
	 * The protected folder, created (with its guards) on first use.
	 */
	public static function base_dir(): string {
		return \ZestCart\Support\Storage::dir( 'downloads' );
	}

	/**
	 * Stores an uploaded file.
	 *
	 * @param array<string, mixed> $file One entry of $_FILES.
	 * @return array{id: string, name: string, size: int}|WP_Error
	 */
	public static function store_upload( array $file ) {
		if ( ! isset( $file['tmp_name'], $file['name'] ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			return new WP_Error( 'zestcart_upload_failed', __( 'The file didn’t upload. Try again, or try a smaller file.', 'zestcart' ), array( 'status' => 400 ) );
		}
		$name  = sanitize_file_name( (string) $file['name'] );
		$check = wp_check_filetype_and_ext( (string) $file['tmp_name'], $name );
		if ( ! $check['ext'] || ! $check['type'] ) {
			return new WP_Error( 'zestcart_upload_type', __( 'That file type isn’t allowed. Zip it first, or use PDF, MP3, MP4, EPUB, images or ZIP.', 'zestcart' ), array( 'status' => 415 ) );
		}
		$archive = \ZestCart\Support\Storage::check_archive( (string) $file['tmp_name'], $name );
		if ( is_wp_error( $archive ) ) {
			return $archive;
		}
		$base = self::base_dir();
		$id   = bin2hex( random_bytes( 16 ) );
		$dir  = $base . '/' . $id;
		if ( '' === $base || ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'zestcart_upload_failed', __( 'The file couldn’t be saved. Check that the uploads folder is writable.', 'zestcart' ), array( 'status' => 500 ) );
		}
		// WordPress's own upload handler, pointed at this download's private folder.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$to_private = static fn( array $uploads ): array => array_merge(
			$uploads,
			array(
				'path'   => $dir,
				'url'    => '',
				'subdir' => '/' . $id,
				'error'  => false,
			)
		);
		$upload     = array_merge( $file, array( 'name' => $name ) );
		add_filter( 'upload_dir', $to_private );
		$saved = wp_handle_upload(
			$upload,
			array(
				'test_form' => false,
				'mimes'     => array( $check['ext'] => $check['type'] ),
			)
		);
		remove_filter( 'upload_dir', $to_private );
		if ( ! empty( $saved['error'] ) || empty( $saved['file'] ) ) {
			return new WP_Error( 'zestcart_upload_failed', __( 'The file couldn’t be saved. Check that the uploads folder is writable.', 'zestcart' ), array( 'status' => 500 ) );
		}
		return array(
			'id'   => $id,
			'name' => basename( (string) $saved['file'] ),
			'size' => (int) filesize( (string) $saved['file'] ),
		);
	}

	/**
	 * Copies a file already on the server into protected storage (imports).
	 *
	 * Only files in the uploads folder or WordPress's temporary folder (where an importer saves
	 * what it fetches) are accepted, so this can never copy a file such as wp-config.php, whatever
	 * calls it.
	 *
	 * @param string $path Source file.
	 * @param string $name File name to keep.
	 * @return array{id: string, name: string, size: int}|WP_Error
	 */
	public static function store_file( string $path, string $name = '' ) {
		$real = realpath( $path );
		if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) ) {
			return new WP_Error( 'zestcart_file_missing', __( 'The file isn’t on this server.', 'zestcart' ) );
		}
		$real    = wp_normalize_path( $real );
		$allowed = false;
		foreach ( array( (string) wp_upload_dir( null, false )['basedir'], get_temp_dir() ) as $root ) {
			$root = realpath( $root );
			if ( false !== $root && str_starts_with( $real, trailingslashit( wp_normalize_path( $root ) ) ) ) {
				$allowed = true;
				break;
			}
		}
		if ( ! $allowed ) {
			return new WP_Error( 'zestcart_file_outside', __( 'Only files in the uploads or temporary folder can be added.', 'zestcart' ) );
		}
		$path = $real;
		$name = sanitize_file_name( '' !== $name ? $name : basename( $path ) );
		// The same checks as an upload: a type WordPress allows (its real content, not just the
		// name), and no code inside an archive.
		$check = wp_check_filetype_and_ext( $path, $name );
		if ( ! $check['ext'] || ! $check['type'] ) {
			return new WP_Error( 'zestcart_upload_type', __( 'That file type isn’t allowed.', 'zestcart' ) );
		}
		$archive = \ZestCart\Support\Storage::check_archive( $path, $name );
		if ( is_wp_error( $archive ) ) {
			return $archive;
		}
		$base = self::base_dir();
		$id   = bin2hex( random_bytes( 16 ) );
		$dir  = $base . '/' . $id;
		if ( '' === $base || ! wp_mkdir_p( $dir ) || ! copy( $path, "$dir/$name" ) ) {
			return new WP_Error( 'zestcart_upload_failed', __( 'The file couldn’t be copied. Check that the uploads folder is writable.', 'zestcart' ) );
		}
		return array(
			'id'   => $id,
			'name' => $name,
			'size' => (int) filesize( "$dir/$name" ),
		);
	}

	/**
	 * Full path of a stored file, or null.
	 *
	 * @param string $id File ID (folder name).
	 */
	public static function path( string $id ): ?string {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return null;
		}
		// uploads/zestcart/downloads, then the folder versions before 0.1.15 used (left in place).
		foreach ( \ZestCart\Support\Storage::read_dirs( 'downloads' ) as $base ) {
			$dir   = $base . '/' . $id;
			$files = is_dir( $dir ) ? array_values( array_filter( (array) scandir( $dir ), static fn( $f ) => '.' !== $f[0] ) ) : array();
			if ( $files ) {
				return "$dir/{$files[0]}";
			}
		}
		return null;
	}

	/**
	 * Cleans a product's download settings: { files: [{id, name, variants}], limit, expiry_days }.
	 *
	 * @param mixed                 $raw    Input.
	 * @param array<string, string> $errors Errors, by reference.
	 * @return array{files: array<int, array{id: string, name: string, size: int, variants: string[]}>, limit: int|null, expiry_days: int|null}
	 */
	public static function clean_settings( $raw, array &$errors ): array {
		$raw   = is_array( $raw ) ? $raw : array();
		$files = array();
		foreach ( (array) ( $raw['files'] ?? array() ) as $i => $f ) {
			$id   = (string) ( $f['id'] ?? '' );
			$path = self::path( $id );
			if ( ! $path ) {
				$errors[ "downloads.files.$i" ] = __( 'This file is missing. Upload it again.', 'zestcart' );
				continue;
			}
			$name    = trim( sanitize_text_field( (string) ( $f['name'] ?? '' ) ) );
			$files[] = array(
				'id'       => $id,
				'name'     => '' !== $name ? mb_substr( $name, 0, 120 ) : basename( $path ),
				'size'     => (int) filesize( $path ),
				// Options (variant labels, "5 sites") that get this file; empty: every option.
				'variants' => array_values( array_unique( array_filter( array_map( static fn( $v ) => mb_substr( trim( sanitize_text_field( (string) $v ) ), 0, 200 ), (array) ( $f['variants'] ?? array() ) ) ) ) ),
			);
		}
		$int = static function ( $v, string $key ) use ( &$errors ): ?int {
			if ( null === $v || '' === $v ) {
				return null;
			}
			if ( ! is_numeric( $v ) || (int) $v < 1 || (int) $v != $v ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
				$errors[ "downloads.$key" ] = __( 'Enter a whole number of 1 or more, or leave it blank for no limit.', 'zestcart' );
				return null;
			}
			return (int) $v;
		};
		return array(
			'files'       => $files,
			'limit'       => $int( $raw['limit'] ?? null, 'limit' ),
			'expiry_days' => $int( $raw['expiry_days'] ?? null, 'expiry_days' ),
		);
	}

	// ---- Permissions ----

	/**
	 * Creates download permissions for a paid order (once).
	 *
	 * @param int $order_id Order ID.
	 */
	public function grant( int $order_id ): void {
		global $wpdb;
		$order = $this->orders->find( $order_id );
		if ( ! $order || $this->for_order( $order_id ) ) {
			return;
		}
		$table = $wpdb->prefix . 'zestcart_downloads';
		$now   = current_time( 'mysql', true );
		foreach ( $order['items'] as $item ) {
			if ( ! $item['product_id'] ) {
				continue;
			}
			$settings = $this->products->downloads( (int) $item['product_id'] );
			$label    = $item['variant_id'] ? $this->variant_label( (int) $item['product_id'], (int) $item['variant_id'] ) : null;
			foreach ( $settings['files'] as $file ) {
				// A file kept for some options only goes to buyers of those options.
				if ( ! empty( $file['variants'] ) && ! in_array( $label, (array) $file['variants'], true ) ) {
					continue;
				}
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table,
					array(
						'token'          => bin2hex( random_bytes( 16 ) ),
						'order_id'       => $order_id,
						'order_item_id'  => (int) $item['id'],
						'product_id'     => (int) $item['product_id'],
						'file_id'        => $file['id'],
						'file_name'      => $file['name'],
						'email'          => strtolower( (string) $order['email'] ),
						'download_count' => 0,
						'download_limit' => null === $settings['limit'] ? null : $settings['limit'] * (int) $item['quantity'],
						'expires_at'     => null === $settings['expiry_days'] ? null : gmdate( 'Y-m-d H:i:s', time() + $settings['expiry_days'] * DAY_IN_SECONDS ),
						'created_at'     => $now,
					)
				);
			}
		}
	}

	/**
	 * A variant's label ("5 sites", "M / Black"), as files name the options they belong to.
	 *
	 * @param int $product_id Product.
	 * @param int $variant_id Variant.
	 */
	private function variant_label( int $product_id, int $variant_id ): ?string {
		foreach ( (array) ( $this->products->find( $product_id )['variants'] ?? array() ) as $v ) {
			if ( (int) $v['id'] === $variant_id ) {
				return implode( ' / ', array_values( (array) $v['attributes'] ) );
			}
		}
		return null;
	}

	/**
	 * Removes downloads when an order is cancelled, fails or is refunded; restores them if it's paid again.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public function on_status( int $order_id, string $from, string $to ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		global $wpdb;
		if ( in_array( $to, array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			$wpdb->delete( $wpdb->prefix . 'zestcart_downloads', array( 'order_id' => $order_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Downloads of one order.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_order( int $order_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zestcart_downloads WHERE order_id = %d ORDER BY id", $order_id ), ARRAY_A );
		return array_map( array( self::class, 'present' ), $rows ?: array() ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
	}

	/**
	 * Downloads across a customer's orders (My account).
	 *
	 * @param int $customer_id Customer ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_customer( int $customer_id ): array {
		global $wpdb;
		$p = $wpdb->prefix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.*, o.number AS order_number FROM {$p}zestcart_downloads d JOIN {$p}zestcart_orders o ON o.id = d.order_id WHERE o.customer_id = %d ORDER BY d.id DESC LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$customer_id
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'present' ), $rows ?: array() ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
	}

	/**
	 * Row → what the shopper sees.
	 *
	 * @param array<string, mixed> $r Row.
	 * @return array<string, mixed>
	 */
	public static function present( array $r ): array {
		$limit   = null === $r['download_limit'] ? null : (int) $r['download_limit'];
		$count   = (int) $r['download_count'];
		$expires = $r['expires_at'] ? \ZestCart\Support\Time::iso( (string) $r['expires_at'] ) : null;
		$expired = $expires && strtotime( (string) $expires ) <= time();
		return array(
			'id'           => (int) $r['id'],
			'order_id'     => (int) $r['order_id'],
			'order_number' => $r['order_number'] ?? null,
			'name'         => (string) $r['file_name'],
			'url'          => add_query_arg( 'zestcart_download', $r['token'], home_url( '/' ) ),
			'count'        => $count,
			'limit'        => $limit,
			'remaining'    => null === $limit ? null : max( 0, $limit - $count ),
			'expires_at'   => $expires,
			'available'    => ! $expired && ( null === $limit || $count < $limit ),
		);
	}

	// ---- Serving ----

	/**
	 * Streams the file for ?zestcart_download={token} (or the older ?zc_download=), or explains why not.
	 */
	public function maybe_serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the secret.
		$token = sanitize_key( \ZestCart\Support\QueryArg::get( 'download' ) );
		if ( '' === $token ) {
			return;
		}
		$result = $this->authorise( $token );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), esc_html__( 'Download unavailable', 'zestcart' ), array( 'response' => (int) ( $result->get_error_data()['status'] ?? 403 ) ) );
		}
		$this->stream( $result['path'], $result['name'] );
		exit;
	}

	/**
	 * Checks a token and counts the download (atomically, so a limit can't be beaten by parallel requests).
	 *
	 * @param string $token Token.
	 * @return array{path: string, name: string}|WP_Error
	 */
	public function authorise( string $token ) {
		global $wpdb;
		$table = $wpdb->prefix . 'zestcart_downloads';
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return new WP_Error( 'zestcart_download_invalid', __( 'This download link isn’t valid.', 'zestcart' ), array( 'status' => 404 ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s", $token ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'zestcart_download_invalid', __( 'This download link isn’t valid.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$order = $this->orders->find( (int) $row['order_id'] );
		if ( ! $order || ! in_array( $order['status'], array( 'processing', 'completed' ), true ) ) {
			return new WP_Error( 'zestcart_download_unpaid', __( 'This download isn’t available for this order.', 'zestcart' ), array( 'status' => 403 ) );
		}
		if ( $row['expires_at'] && strtotime( $row['expires_at'] . ' UTC' ) <= time() ) {
			return new WP_Error( 'zestcart_download_expired', __( 'This download link has expired. Contact us if you need it again.', 'zestcart' ), array( 'status' => 410 ) );
		}
		$path = self::path( (string) $row['file_id'] );
		if ( ! $path ) {
			return new WP_Error( 'zestcart_download_missing', __( 'This file is no longer available. Please contact us.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$counted = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET download_count = download_count + 1, last_download_at = UTC_TIMESTAMP() WHERE id = %d AND ( download_limit IS NULL OR download_count < download_limit )", $row['id'] ) );
		// phpcs:enable
		if ( 1 !== $counted ) {
			return new WP_Error( 'zestcart_download_limit', __( 'You’ve used all the downloads for this file. Contact us if you need it again.', 'zestcart' ), array( 'status' => 403 ) );
		}

		/**
		 * Fires when a download starts.
		 *
		 * @param array $row   Permission row.
		 * @param array $order Order.
		 */
		do_action( 'zestcart_download_started', $row, $order );
		return array(
			'path' => $path,
			'name' => (string) $row['file_name'],
		);
	}

	/**
	 * Sends the file.
	 *
	 * @param string $path Full path.
	 * @param string $name Download name.
	 */
	private function stream( string $path, string $name ): void {
		$ext  = pathinfo( $path, PATHINFO_EXTENSION );
		$name = ( '' !== $ext && ! str_ends_with( strtolower( $name ), '.' . strtolower( $ext ) ) ) ? "$name.$ext" : $name;
		$type = wp_check_filetype( $path )['type'];
		nocache_headers();
		header( 'Content-Type: ' . ( $type ? $type : 'application/octet-stream' ) );
		header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', "\r", "\n" ), '', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		$h = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( $h ) {
			while ( ! feof( $h ) ) {
				echo fread( $h, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread
				flush();
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}
}
