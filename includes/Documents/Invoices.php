<?php
/**
 * PDF invoices and packing slips.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Documents;

use WP_Error;
use ZestCart\Orders\OrderRepository;
use ZestCart\Support\Countries;
use ZestCart\Support\Money;
use ZestCart\Support\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Invoices get a gap-free sequential number the moment they're issued (when the
 * order is paid, or when it's completed, per the setting), which never changes
 * afterwards. Documents are HTML templates (overridable by themes:
 * `{theme}/zestcart/documents/invoice.php`) turned into PDF by dompdf, which is
 * only loaded when a PDF is actually made.
 */
final class Invoices {

	public const OPTION  = 'zestcart_invoice_settings';
	public const COUNTER = 'zestcart_invoice_counter';

	private const NUMBER_META = '_invoice_number';
	private const DATE_META   = '_invoice_date';

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Orders.
	 */
	public function __construct( OrderRepository $orders ) {
		$this->orders = $orders;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'zestcart_order_paid', array( $this, 'on_paid' ), 5 );
		add_action( 'zestcart_order_status_completed', array( $this, 'on_completed' ), 5 );
		add_action( 'template_redirect', array( $this, 'maybe_serve_customer' ), 0 );
		add_action( 'admin_post_zestcart_document', array( $this, 'serve_admin' ) );
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array{enabled: bool, issue_on: string, prefix: string, padding: int, tax_id_label: string, tax_id: string, customer_tax_field: string, notes: string, attach: bool, paper: string}
	 */
	public static function settings(): array {
		$s       = get_option( self::OPTION, array() );
		$s       = is_array( $s ) ? $s : array();
		$country = (string) zestcart()->settings->get( 'store_country' );
		return array(
			'enabled'            => ! array_key_exists( 'enabled', $s ) || (bool) $s['enabled'],
			'issue_on'           => in_array( $s['issue_on'] ?? '', array( 'paid', 'completed' ), true ) ? $s['issue_on'] : 'paid',
			'prefix'             => (string) ( $s['prefix'] ?? 'INV-' ),
			'padding'            => max( 1, min( 10, (int) ( $s['padding'] ?? 4 ) ) ),
			'tax_id_label'       => (string) ( $s['tax_id_label'] ?? ( 'IN' === $country ? 'GSTIN' : ( 'US' === $country ? 'Tax ID' : 'VAT number' ) ) ),
			'tax_id'             => '' !== (string) ( $s['tax_id'] ?? '' ) ? (string) $s['tax_id'] : ( \ZestCart\Tax\IndiaGst::active() ? \ZestCart\Tax\IndiaGst::gstin() : '' ),
			'customer_tax_field' => (string) ( $s['customer_tax_field'] ?? self::guess_customer_tax_field() ),
			'notes'              => (string) ( $s['notes'] ?? '' ),
			'attach'             => ! array_key_exists( 'attach', $s ) || (bool) $s['attach'],
			'paper'              => in_array( $s['paper'] ?? '', array( 'A4', 'Letter' ), true ) ? $s['paper'] : ( in_array( $country, array( 'US', 'CA' ), true ) ? 'Letter' : 'A4' ),
		);
	}

	/**
	 * Validates and saves settings. The next number can only move forward (no reused numbers).
	 *
	 * @param array<string, mixed> $input Input; `next_number` optional.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save_settings( array $input ) {
		$errors = array();
		$prefix = sanitize_text_field( (string) ( $input['prefix'] ?? 'INV-' ) );
		if ( mb_strlen( $prefix ) > 20 || preg_match( '/[\/\\\\]/', $prefix ) ) {
			$errors['prefix'] = __( 'Up to 20 characters, no slashes.', 'zestcart' );
		}
		$next = $input['next_number'] ?? null;
		if ( null !== $next && '' !== $next ) {
			if ( ! is_numeric( $next ) || (int) $next < 1 ) {
				$errors['next_number'] = __( 'Enter a whole number of 1 or more.', 'zestcart' );
			} elseif ( (int) $next <= self::last_number() ) {
				/* translators: %d: last invoice number used. */
				$errors['next_number'] = sprintf( __( 'Must be higher than %d, the last number used. Invoice numbers can’t be reused.', 'zestcart' ), self::last_number() );
			}
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_invoice_settings',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		$value = array(
			'enabled'            => ! empty( $input['enabled'] ),
			'issue_on'           => 'completed' === ( $input['issue_on'] ?? '' ) ? 'completed' : 'paid',
			'prefix'             => $prefix,
			'padding'            => max( 1, min( 10, (int) ( $input['padding'] ?? 4 ) ) ),
			'tax_id_label'       => mb_substr( sanitize_text_field( (string) ( $input['tax_id_label'] ?? '' ) ), 0, 40 ),
			'tax_id'             => mb_substr( sanitize_text_field( (string) ( $input['tax_id'] ?? '' ) ), 0, 60 ),
			'customer_tax_field' => sanitize_key( (string) ( $input['customer_tax_field'] ?? '' ) ),
			'notes'              => mb_substr( sanitize_textarea_field( (string) ( $input['notes'] ?? '' ) ), 0, 1000 ),
			'attach'             => ! empty( $input['attach'] ),
			'paper'              => 'Letter' === ( $input['paper'] ?? '' ) ? 'Letter' : 'A4',
		);
		update_option( self::OPTION, $value, false );
		if ( null !== $next && '' !== $next ) {
			update_option( self::COUNTER, (int) $next - 1, false );
		}
		return self::settings() + array( 'next_number' => self::last_number() + 1 );
	}

	/**
	 * Highest number issued so far.
	 */
	public static function last_number(): int {
		return (int) get_option( self::COUNTER, 0 );
	}

	/**
	 * A custom checkout field that looks like a tax number (GST number, VAT number…).
	 */
	private static function guess_customer_tax_field(): string {
		foreach ( \ZestCart\Orders\CheckoutFields::get()['custom'] as $f ) {
			if ( preg_match( '/gst|vat|tax|tin\b|abn|ein/i', $f['key'] . ' ' . $f['label'] ) ) {
				return $f['key'];
			}
		}
		return '';
	}

	// ---- Issuing ----

	/**
	 * Paid → invoice (when set to issue on payment).
	 *
	 * @param int $order_id Order ID.
	 */
	public function on_paid( int $order_id ): void {
		if ( 'paid' === self::settings()['issue_on'] ) {
			$this->issue( $order_id );
		}
	}

	/**
	 * Completed → invoice (when set to issue on completion, or if it wasn't issued yet).
	 *
	 * @param int $order_id Order ID.
	 */
	public function on_completed( int $order_id ): void {
		$this->issue( $order_id );
	}

	/**
	 * Gives an order its invoice number (once). Safe to call repeatedly.
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $force    Issue even if invoices are switched off (the admin asked for it).
	 * @return array{number: string, date: string}|null
	 */
	public function issue( int $order_id, bool $force = false ): ?array {
		$existing = $this->invoice( $order_id );
		if ( $existing ) {
			return $existing;
		}
		if ( ! $force && ! self::settings()['enabled'] ) {
			return null;
		}
		$order = $this->orders->find( $order_id );
		if ( ! $order || ! in_array( $order['status'], array( 'processing', 'completed', 'on-hold' ), true ) ) {
			return null;
		}
		global $wpdb;
		// One issuer per order at a time (a webhook and the return page can confirm payment together).
		$lock = 'zestcart_invoice_' . $order_id;
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return null;
		}
		try {
			return $this->issue_locked( $order_id );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Issues under the per-order lock.
	 *
	 * @param int $order_id Order ID.
	 * @return array{number: string, date: string}|null
	 */
	private function issue_locked( int $order_id ): ?array {
		global $wpdb;
		$existing = $this->invoice( $order_id );
		if ( $existing ) {
			return $existing;
		}
		// Take the next number atomically: two orders paid at the same moment get different numbers.
		add_option( self::COUNTER, 0, '', false );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( CAST( option_value AS UNSIGNED ) + 1 ) WHERE option_name = %s", self::COUNTER ) );
		$n = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		// phpcs:enable
		wp_cache_delete( self::COUNTER, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		if ( $n < 1 ) {
			return null;
		}
		$s      = self::settings();
		$number = $s['prefix'] . str_pad( (string) $n, $s['padding'], '0', STR_PAD_LEFT );
		$date   = current_time( 'mysql', true );

		$this->orders->update_meta( $order_id, self::NUMBER_META, $number );
		$this->orders->update_meta( $order_id, self::DATE_META, $date );
		/* translators: %s: invoice number. */
		$this->orders->add_note( $order_id, sprintf( __( 'Invoice %s issued.', 'zestcart' ), $number ) );

		/**
		 * Fires when an invoice number is given to an order.
		 *
		 * @param int    $order_id Order ID.
		 * @param string $number   Invoice number.
		 */
		do_action( 'zestcart_invoice_issued', $order_id, $number );
		return array(
			'number' => $number,
			'date'   => \ZestCart\Support\Time::iso( $date ),
		);
	}

	/**
	 * The order's invoice, or null.
	 *
	 * @param int $order_id Order ID.
	 * @return array{number: string, date: string}|null
	 */
	public function invoice( int $order_id ): ?array {
		$number = (string) $this->orders->meta( $order_id, self::NUMBER_META );
		if ( '' === $number ) {
			return null;
		}
		return array(
			'number' => $number,
			'date'   => \ZestCart\Support\Time::iso( (string) $this->orders->meta( $order_id, self::DATE_META ) ),
		);
	}

	// ---- Rendering ----

	/**
	 * HTML of a document (also used for the browser preview).
	 *
	 * @param array<string, mixed> $order Order.
	 * @param string               $type  invoice or packing-slip.
	 */
	public function html( array $order, string $type ): string {
		$s         = self::settings();
		$set       = zestcart()->settings->all();
		$invoice   = $this->invoice( (int) $order['id'] );
		$address   = array_filter(
			array(
				(string) $set['store_address1'],
				trim( $set['store_city'] . ' ' . $set['store_postcode'] ),
				trim( ( \ZestCart\Support\Address::states()[ $set['store_country'] ][ $set['store_state'] ] ?? $set['store_state'] ) . ', ' . ( Countries::all()[ $set['store_country'] ] ?? $set['store_country'] ), ', ' ),
			)
		);
		$buyer_tax = '';
		foreach ( (array) ( $order['fields'] ?? array() ) as $f ) {
			if ( '' !== $s['customer_tax_field'] && $f['key'] === $s['customer_tax_field'] ) {
				$buyer_tax = (string) $f['value'];
			}
		}
		$vars = array(
			'type'      => $type,
			'order'     => $order,
			'invoice'   => $invoice,
			'settings'  => $s,
			'seller'    => array(
				'name'    => (string) $set['store_name'],
				'email'   => (string) $set['store_email'],
				'address' => array_values( $address ),
				'tax_id'  => $s['tax_id'],
			),
			'buyer_tax' => $buyer_tax,
			'money'     => static fn( int $v ): string => Money::format( $v, (string) $order['currency'] ),
			'date'      => static fn( ?string $iso ): string => $iso ? wp_date( (string) get_option( 'date_format' ), (int) strtotime( $iso ) ) : '',
			'country'   => static fn( string $code ): string => Countries::all()[ $code ] ?? $code,
		);

		/**
		 * Filters the variables a document template receives.
		 *
		 * @param array  $vars  Variables.
		 * @param array  $order Order.
		 * @param string $type  invoice or packing-slip.
		 */
		$vars = (array) apply_filters( 'zestcart_document_vars', $vars, $order, $type );
		return Templates::render( 'documents/' . ( 'packing-slip' === $type ? 'packing-slip' : 'invoice' ) . '.php', $vars );
	}

	/**
	 * PDF bytes of a document.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param string               $type  invoice or packing-slip.
	 * @return string|WP_Error
	 */
	public function pdf( array $order, string $type ) {
		if ( ! extension_loaded( 'dom' ) ) {
			return new WP_Error( 'zestcart_pdf_dom', __( 'PDF invoices need the PHP DOM extension. Ask your host to turn it on.', 'zestcart' ), array( 'status' => 500 ) );
		}
		if ( ! class_exists( '\ZestCart\Vendor\Dompdf\Dompdf' ) ) {
			$autoload = ZESTCART_DIR . 'vendor/autoload.php';
			if ( ! is_readable( $autoload ) ) {
				return new WP_Error( 'zestcart_pdf_missing', __( 'The PDF library is missing. Reinstall ZestCart.', 'zestcart' ), array( 'status' => 500 ) );
			}
			require_once $autoload;
		}
		$options = new \ZestCart\Vendor\Dompdf\Options();
		$options->set( 'defaultFont', 'DejaVu Sans' );
		$options->set( 'isRemoteEnabled', false ); // Never fetch URLs while rendering.
		$options->set( 'isPhpEnabled', false );
		$options->set( 'isJavascriptEnabled', false ); // No JavaScript in the PDF.
		// dompdf keeps its font metrics and scratch files in the guarded documents folder in uploads
		// (never get_temp_dir(), which WordPress can resolve to a web-accessible directory).
		$work = self::work_dir();
		if ( '' === $work ) {
			return new WP_Error( 'zestcart_pdf_folder', __( 'PDFs need a writable uploads folder. Check the permissions of wp-content/uploads.', 'zestcart' ), array( 'status' => 500 ) );
		}
		$options->set( 'tempDir', $work );
		$options->set( 'fontCache', $work );
		$options->set( 'chroot', array( ZESTCART_DIR, get_stylesheet_directory(), get_template_directory() ) );
		$dompdf = new \ZestCart\Vendor\Dompdf\Dompdf( $options );
		$dompdf->loadHtml( $this->html( $order, $type ), 'UTF-8' );
		$dompdf->setPaper( self::settings()['paper'], 'portrait' );
		$dompdf->render();
		return (string) $dompdf->output();
	}

	/**
	 * Writable folder dompdf uses for its font cache and scratch files, or '' if none is available.
	 *
	 * Created on first use in the uploads directory with the guards the downloads folder uses:
	 * an .htaccess deny rule for Apache, and an index.html so a directory listing shows nothing
	 * on servers that ignore it.
	 */
	public static function work_dir(): string {
		$dir = \ZestCart\Support\Storage::dir( 'documents' );
		if ( '' === $dir ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- PHP must be able to write here for dompdf's cache; WP_Filesystem is not available during a front-end render.
		return is_writable( $dir ) ? $dir : '';
	}

	/**
	 * File name for a document.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param string               $type  invoice or packing-slip.
	 */
	public function filename( array $order, string $type ): string {
		$invoice = $this->invoice( (int) $order['id'] );
		$name    = 'invoice' === $type && $invoice ? $invoice['number'] : $type . '-' . $order['number'];
		return sanitize_file_name( $name ) . '.pdf';
	}

	/**
	 * Writes the invoice to a temporary file for an email attachment, and returns its path. The
	 * caller deletes it after sending (`delete_temp()`).
	 *
	 * The file goes in a random folder inside the guarded documents folder in uploads (see
	 * `work_dir()`: an .htaccess deny rule and an empty index), never in `get_temp_dir()`, which
	 * WordPress can resolve to a web-accessible directory. A file, not an in-memory attachment, so
	 * it works with every mailer, including plugins that replace wp_mail().
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function temp_invoice( array $order ): ?string {
		if ( ! $this->invoice( (int) $order['id'] ) ) {
			return null;
		}
		$work = self::work_dir();
		if ( '' === $work ) {
			return null;
		}
		self::clean_temp( $work );
		$pdf = $this->pdf( $order, 'invoice' );
		if ( is_wp_error( $pdf ) || '' === $pdf ) {
			return null;
		}
		$dir = $work . '/mail-' . wp_generate_password( 20, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		$path = $dir . '/' . $this->filename( $order, 'invoice' );
		file_put_contents( $path, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $path;
	}

	/**
	 * Deletes a temporary invoice file and its folder.
	 *
	 * @param string $path File from temp_invoice().
	 */
	public static function delete_temp( string $path ): void {
		$work = self::work_dir();
		$dir  = dirname( $path );
		// Only ever inside our own documents folder.
		if ( '' === $work || 0 !== strpos( wp_normalize_path( $dir ), wp_normalize_path( $work ) . '/mail-' ) ) {
			return;
		}
		wp_delete_file( $path );
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Removes temporary attachment folders an interrupted request left behind (older than an hour).
	 *
	 * @param string $work The documents folder.
	 */
	private static function clean_temp( string $work ): void {
		foreach ( (array) glob( $work . '/mail-*', GLOB_ONLYDIR ) as $dir ) {
			if ( is_string( $dir ) && filemtime( $dir ) < time() - HOUR_IN_SECONDS ) {
				foreach ( (array) glob( $dir . '/*' ) as $file ) {
					if ( is_string( $file ) ) {
						wp_delete_file( $file );
					}
				}
				@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
	}

	// ---- Serving ----

	/**
	 * Admin download: admin-post.php?action=zestcart_document&order=ID&type=invoice|packing-slip&_wpnonce=…
	 */
	public function serve_admin(): void {
		// The nonce is tied to the order, so read the order ID first, then check the nonce, then the
		// capability. Each check stops the request on its own.
		$id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce for this order is checked on the next line.
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'zestcart_document_' . $id ) ) {
			wp_die( esc_html__( 'This link has expired. Go back to the order and try again.', 'zestcart' ), '', array( 'response' => 403 ) );
		}
		if ( ! current_user_can( \ZestCart\Plugin::ORDERS_CAPABILITY ) && ! current_user_can( \ZestCart\Plugin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You can’t download this document.', 'zestcart' ), '', array( 'response' => 403 ) );
		}
		$type  = isset( $_GET['type'] ) && 'packing-slip' === sanitize_key( wp_unslash( $_GET['type'] ) ) ? 'packing-slip' : 'invoice';
		$order = $this->orders->find( $id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'zestcart' ), '', array( 'response' => 404 ) );
		}
		if ( 'invoice' === $type && ! $this->invoice( $id ) ) {
			wp_die( esc_html__( 'This order has no invoice yet. Create it from the order screen.', 'zestcart' ), '', array( 'response' => 404 ) );
		}
		$this->stream( $order, $type, 'packing-slip' === $type );
	}

	/**
	 * Customer download: ?zestcart_invoice={order key} (or the older ?zc_invoice=).
	 */
	public function maybe_serve_customer(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the secret.
		$key = \ZestCart\Support\QueryArg::get( 'invoice' );
		if ( '' === $key ) {
			return;
		}
		$order = \ZestCart\Orders\OrderRepository::is_key( $key ) ? $this->orders->find_by_key( $key ) : null;
		if ( ! $order || ! $this->invoice( (int) $order['id'] ) ) {
			wp_die( esc_html__( 'There’s no invoice for this order yet.', 'zestcart' ), esc_html__( 'Invoice unavailable', 'zestcart' ), array( 'response' => 404 ) );
		}
		$this->stream( $order, 'invoice', false );
	}

	/**
	 * Sends a PDF to the browser.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param string               $type   invoice or packing-slip.
	 * @param bool                 $inline Open in the browser (for printing) rather than download.
	 */
	private function stream( array $order, string $type, bool $inline ): void {
		$pdf = $this->pdf( $order, $type );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ), '', array( 'response' => 500 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $this->filename( $order, $type ) . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Robots-Tag: noindex' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}

	/**
	 * Admin link to a document.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $type     invoice or packing-slip.
	 */
	public static function admin_url( int $order_id, string $type ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=zestcart_document&order=' . $order_id . '&type=' . $type ), 'zestcart_document_' . $order_id );
	}

	/**
	 * Customer link to their invoice.
	 *
	 * @param array<string, mixed> $order Order (with order_key).
	 */
	public static function customer_url( array $order ): string {
		return add_query_arg( 'zestcart_invoice', $order['order_key'], home_url( '/' ) );
	}
}
