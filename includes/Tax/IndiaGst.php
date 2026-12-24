<?php
/**
 * India GST: switched on by entering the store's GSTIN.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Tax;

use WP_Error;
use ZestCart\Support\Currencies;
use ZestCart\Support\Geo;

defined( 'ABSPATH' ) || exit;

/**
 * Only GST-registered businesses may charge GST, and their invoices must show the GSTIN. So
 * nothing happens until a store in India enters a valid GSTIN in Settings → Tax. Then:
 *
 * - customers billed in India pay 18% GST on top (CGST 9% + SGST 9% in the store's own state,
 *   IGST 18% elsewhere in India), shown as its own lines at checkout, on orders and invoices,
 *   and on renewals, unless the tax table already has rates for India (those are used instead);
 * - invoices show the GSTIN (unless Settings → Invoices has its own tax ID);
 * - visitors from India, or paying in rupees, see "+18% GST at checkout" by prices.
 *
 * Customers billed outside India are never charged GST by this.
 */
final class IndiaGst {

	public const OPTION = 'zestcart_india_gst';
	public const RATE   = 18;

	/**
	 * The store's GSTIN, as saved.
	 */
	public static function gstin(): string {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? strtoupper( (string) ( $s['gstin'] ?? '' ) ) : '';
	}

	/**
	 * Whether a GSTIN looks right: 2-digit state code, PAN (5 letters, 4 digits, 1 letter),
	 * entity number, "Z", check character.
	 *
	 * @param string $gstin GSTIN.
	 */
	public static function valid( string $gstin ): bool {
		return 1 === preg_match( '/^[0-3][0-9][A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', strtoupper( $gstin ) );
	}

	/**
	 * Whether GST is charged: a store in India with a valid GSTIN.
	 */
	public static function active(): bool {
		return 'IN' === strtoupper( (string) zestcart()->settings->get( 'store_country' ) ) && self::valid( self::gstin() );
	}

	/**
	 * Saves the GSTIN ('' switches GST off).
	 *
	 * @param string $gstin GSTIN.
	 * @return true|WP_Error
	 */
	public static function save( string $gstin ) {
		$gstin = strtoupper( preg_replace( '/\s+/', '', sanitize_text_field( $gstin ) ) ?? '' );
		if ( '' !== $gstin && ! self::valid( $gstin ) ) {
			return new WP_Error(
				'zestcart_invalid_gstin',
				__( 'That doesn’t look like a GSTIN. It has 15 characters, like 27ABCDE1234F1Z5.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => array( 'gstin' => __( 'Enter your 15-character GSTIN, or leave it empty.', 'zestcart' ) ),
				)
			);
		}
		update_option( self::OPTION, array( 'gstin' => $gstin ), false );
		return true;
	}

	/**
	 * Rates to add when GST is on and the tax table has none for India.
	 *
	 * @param array<int, array<string, mixed>> $stored Rows from the tax table.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( array $stored ): array {
		if ( ! self::active() ) {
			return array();
		}
		foreach ( $stored as $r ) {
			if ( 'IN' === $r['country'] ) {
				return array(); // The owner set their own rates for India.
			}
		}
		$state = (string) zestcart()->settings->get( 'store_state' );
		// Negative IDs: never a row in the table, and each its own line in the tax breakdown.
		$row  = static fn( int $id, string $name, int $percent, int $priority, string $st ): array => array(
			'id'                  => $id,
			'country'             => 'IN',
			'state'               => $st,
			'postcode'            => '',
			'rate'                => $percent * 10000,
			'name'                => $name,
			'tax_class'           => 'standard',
			'priority'            => $priority,
			'compound'            => false,
			'applies_to_shipping' => true,
		);
		$rows = array( $row( -1, 'IGST', self::RATE, 1, '' ) );
		if ( '' !== $state ) {
			$rows[] = $row( -2, 'CGST', self::RATE / 2, 1, $state );
			$rows[] = $row( -3, 'SGST', self::RATE / 2, 2, $state );
		}
		return $rows;
	}

	/**
	 * "+18% GST at checkout" for visitors from India or paying in rupees, when GST is added on top.
	 */
	public static function price_note(): string {
		if ( ! self::active() || zestcart()->settings->get( 'prices_include_tax' ) ) {
			return '';
		}
		if ( 'INR' !== Currencies::current() && 'IN' !== Geo::country() ) {
			return '';
		}
		/* translators: %d: GST rate in percent. */
		return sprintf( __( '+%d%% GST at checkout', 'zestcart' ), self::RATE );
	}
}
