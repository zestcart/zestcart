<?php
/**
 * Which country a visitor is in, for showing them their own currency.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Looks the country up from, in order:
 *
 * 1. the `zestcart_visitor_country` filter;
 * 2. a country header added by a CDN or the web server (Cloudflare's CF-IPCountry, CloudFront,
 *    Fastly, Vercel, nginx/Apache GeoIP modules);
 * 3. a country database on the server: a MaxMind GeoLite2/GeoIP2 or DB-IP .mmdb file, at the path
 *    set in Settings or in a usual place (/usr/share/GeoIP, /var/lib/GeoIP, wp-content/uploads).
 *
 * Nothing is sent to any other service.
 */
final class Geo {

	/** Usual places for a country database, first match wins. */
	private const PATHS = array(
		'/usr/share/GeoIP/GeoLite2-Country.mmdb',
		'/usr/share/GeoIP/GeoIP2-Country.mmdb',
		'/var/lib/GeoIP/GeoLite2-Country.mmdb',
		'/var/lib/GeoIP/GeoIP2-Country.mmdb',
		'/usr/local/share/GeoIP/GeoLite2-Country.mmdb',
		'/opt/homebrew/var/GeoIP/GeoLite2-Country.mmdb',
	);

	/** Headers CDNs and server modules use for the visitor's country. */
	private const HEADERS = array(
		'HTTP_CF_IPCOUNTRY',
		'HTTP_CLOUDFRONT_VIEWER_COUNTRY',
		'HTTP_X_VERCEL_IP_COUNTRY',
		'HTTP_FASTLY_GEO_COUNTRY_CODE',
		'HTTP_X_COUNTRY_CODE',
		'HTTP_X_GEO_COUNTRY',
		'GEOIP_COUNTRY_CODE',
		'GEOIP2_COUNTRY_CODE',
		'MM_COUNTRY_CODE',
	);

	/**
	 * Looked-up countries this request, by IP.
	 *
	 * @var array<string, string>
	 */
	private static array $cache = array();

	/**
	 * The visitor's country (ISO 3166-1 alpha-2), or '' when it can't be told.
	 */
	public static function country(): string {
		$ip = ClientIp::get();
		if ( isset( self::$cache[ $ip ] ) ) {
			return self::$cache[ $ip ];
		}
		$code = '';
		foreach ( self::HEADERS as $h ) {
			$v = isset( $_SERVER[ $h ] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER[ $h ] ) ) ) : ''; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- only picks a display currency; never trusted for anything else.
			if ( preg_match( '/^[A-Z]{2}$/', $v ) && ! in_array( $v, array( 'XX', 'T1', 'A1', 'A2', 'O1', 'EU', 'AP' ), true ) ) {
				$code = $v;
				break;
			}
		}
		if ( '' === $code && '' !== $ip ) {
			$code = self::from_database( $ip );
		}
		/**
		 * Filters the visitor's country, used to show them their own currency.
		 *
		 * @param string $code ISO 3166-1 alpha-2 code, or '' when unknown.
		 * @param string $ip   The visitor's address.
		 */
		$code               = strtoupper( (string) apply_filters( 'zestcart_visitor_country', $code, $ip ) );
		self::$cache[ $ip ] = preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
		return self::$cache[ $ip ];
	}

	/**
	 * The country database in use, or '' when there's none.
	 */
	public static function database(): string {
		$set = trim( Currencies::settings()['geo_database'] );
		$try = '' !== $set ? array( $set ) : array_merge( self::PATHS, array( trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'GeoLite2-Country.mmdb' ) );
		foreach ( $try as $path ) {
			if ( is_readable( $path ) && is_file( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Where the country comes from, for Settings: 'header', 'database' or ''.
	 */
	public static function source(): string {
		foreach ( self::HEADERS as $h ) {
			if ( ! empty( $_SERVER[ $h ] ) ) {
				return 'header';
			}
		}
		return '' !== self::database() ? 'database' : '';
	}

	/**
	 * Country from the database file.
	 *
	 * @param string $ip Address.
	 */
	private static function from_database( string $ip ): string {
		$path = self::database();
		if ( '' === $path ) {
			return '';
		}
		try {
			$row = ( new Mmdb( $path ) )->get( $ip );
		} catch ( \Throwable $e ) {
			return '';
		}
		$code = is_array( $row ) ? (string) ( $row['country']['iso_code'] ?? ( $row['registered_country']['iso_code'] ?? '' ) ) : '';
		return strtoupper( $code );
	}

	/**
	 * The currency used in a country, or '' when unknown.
	 *
	 * @param string $country ISO 3166-1 alpha-2 code.
	 */
	public static function currency_for( string $country ): string {
		/**
		 * Filters which currency belongs to each country.
		 *
		 * @param array<string, string> $map Country code => ISO 4217 currency code.
		 */
		$map = (array) apply_filters( 'zestcart_country_currencies', self::CURRENCIES );
		return strtoupper( (string) ( $map[ strtoupper( $country ) ] ?? '' ) );
	}

	/** Country => currency, generated from ICU (CLDR). */
	private const CURRENCIES = array(
		'AD' => 'EUR',
		'AE' => 'AED',
		'AF' => 'AFN',
		'AG' => 'XCD',
		'AI' => 'XCD',
		'AL' => 'ALL',
		'AM' => 'AMD',
		'AO' => 'AOA',
		'AR' => 'ARS',
		'AS' => 'USD',
		'AT' => 'EUR',
		'AU' => 'AUD',
		'AW' => 'AWG',
		'AX' => 'EUR',
		'AZ' => 'AZN',
		'BA' => 'BAM',
		'BB' => 'BBD',
		'BD' => 'BDT',
		'BE' => 'EUR',
		'BF' => 'XOF',
		'BG' => 'EUR',
		'BH' => 'BHD',
		'BI' => 'BIF',
		'BJ' => 'XOF',
		'BL' => 'EUR',
		'BM' => 'BMD',
		'BN' => 'BND',
		'BO' => 'BOB',
		'BQ' => 'USD',
		'BR' => 'BRL',
		'BS' => 'BSD',
		'BT' => 'BTN',
		'BV' => 'NOK',
		'BW' => 'BWP',
		'BY' => 'BYN',
		'BZ' => 'BZD',
		'CA' => 'CAD',
		'CC' => 'AUD',
		'CD' => 'CDF',
		'CF' => 'XAF',
		'CG' => 'XAF',
		'CH' => 'CHF',
		'CI' => 'XOF',
		'CK' => 'NZD',
		'CL' => 'CLP',
		'CM' => 'XAF',
		'CN' => 'CNY',
		'CO' => 'COP',
		'CR' => 'CRC',
		'CU' => 'CUP',
		'CV' => 'CVE',
		'CW' => 'XCG',
		'CX' => 'AUD',
		'CY' => 'EUR',
		'CZ' => 'CZK',
		'DE' => 'EUR',
		'DG' => 'USD',
		'DJ' => 'DJF',
		'DK' => 'DKK',
		'DM' => 'XCD',
		'DO' => 'DOP',
		'DZ' => 'DZD',
		'EA' => 'EUR',
		'EC' => 'USD',
		'EE' => 'EUR',
		'EG' => 'EGP',
		'EH' => 'MAD',
		'ER' => 'ERN',
		'ES' => 'EUR',
		'ET' => 'ETB',
		'FI' => 'EUR',
		'FJ' => 'FJD',
		'FK' => 'FKP',
		'FM' => 'USD',
		'FO' => 'DKK',
		'FR' => 'EUR',
		'GA' => 'XAF',
		'GB' => 'GBP',
		'GD' => 'XCD',
		'GE' => 'GEL',
		'GF' => 'EUR',
		'GG' => 'GBP',
		'GH' => 'GHS',
		'GI' => 'GIP',
		'GL' => 'DKK',
		'GM' => 'GMD',
		'GN' => 'GNF',
		'GP' => 'EUR',
		'GQ' => 'XAF',
		'GR' => 'EUR',
		'GS' => 'GBP',
		'GT' => 'GTQ',
		'GU' => 'USD',
		'GW' => 'XOF',
		'GY' => 'GYD',
		'HK' => 'HKD',
		'HM' => 'AUD',
		'HN' => 'HNL',
		'HR' => 'EUR',
		'HT' => 'HTG',
		'HU' => 'HUF',
		'IC' => 'EUR',
		'ID' => 'IDR',
		'IE' => 'EUR',
		'IL' => 'ILS',
		'IM' => 'GBP',
		'IN' => 'INR',
		'IO' => 'USD',
		'IQ' => 'IQD',
		'IR' => 'IRR',
		'IS' => 'ISK',
		'IT' => 'EUR',
		'JE' => 'GBP',
		'JM' => 'JMD',
		'JO' => 'JOD',
		'JP' => 'JPY',
		'KE' => 'KES',
		'KG' => 'KGS',
		'KH' => 'KHR',
		'KI' => 'AUD',
		'KM' => 'KMF',
		'KN' => 'XCD',
		'KP' => 'KPW',
		'KR' => 'KRW',
		'KW' => 'KWD',
		'KY' => 'KYD',
		'KZ' => 'KZT',
		'LA' => 'LAK',
		'LB' => 'LBP',
		'LC' => 'XCD',
		'LI' => 'CHF',
		'LK' => 'LKR',
		'LR' => 'LRD',
		'LS' => 'ZAR',
		'LT' => 'EUR',
		'LU' => 'EUR',
		'LV' => 'EUR',
		'LY' => 'LYD',
		'MA' => 'MAD',
		'MC' => 'EUR',
		'MD' => 'MDL',
		'ME' => 'EUR',
		'MF' => 'EUR',
		'MG' => 'MGA',
		'MH' => 'USD',
		'MK' => 'MKD',
		'ML' => 'XOF',
		'MM' => 'MMK',
		'MN' => 'MNT',
		'MO' => 'MOP',
		'MP' => 'USD',
		'MQ' => 'EUR',
		'MR' => 'MRU',
		'MS' => 'XCD',
		'MT' => 'EUR',
		'MU' => 'MUR',
		'MV' => 'MVR',
		'MW' => 'MWK',
		'MX' => 'MXN',
		'MY' => 'MYR',
		'MZ' => 'MZN',
		'NA' => 'NAD',
		'NC' => 'XPF',
		'NE' => 'XOF',
		'NF' => 'AUD',
		'NG' => 'NGN',
		'NI' => 'NIO',
		'NL' => 'EUR',
		'NO' => 'NOK',
		'NP' => 'NPR',
		'NR' => 'AUD',
		'NU' => 'NZD',
		'NZ' => 'NZD',
		'OM' => 'OMR',
		'PA' => 'PAB',
		'PE' => 'PEN',
		'PF' => 'XPF',
		'PG' => 'PGK',
		'PH' => 'PHP',
		'PK' => 'PKR',
		'PL' => 'PLN',
		'PM' => 'EUR',
		'PN' => 'NZD',
		'PR' => 'USD',
		'PS' => 'ILS',
		'PT' => 'EUR',
		'PW' => 'USD',
		'PY' => 'PYG',
		'QA' => 'QAR',
		'RE' => 'EUR',
		'RO' => 'RON',
		'RS' => 'RSD',
		'RU' => 'RUB',
		'RW' => 'RWF',
		'SA' => 'SAR',
		'SB' => 'SBD',
		'SC' => 'SCR',
		'SD' => 'SDG',
		'SE' => 'SEK',
		'SG' => 'SGD',
		'SH' => 'SHP',
		'SI' => 'EUR',
		'SJ' => 'NOK',
		'SK' => 'EUR',
		'SL' => 'SLE',
		'SM' => 'EUR',
		'SN' => 'XOF',
		'SO' => 'SOS',
		'SR' => 'SRD',
		'SS' => 'SSP',
		'ST' => 'STN',
		'SV' => 'USD',
		'SX' => 'XCG',
		'SY' => 'SYP',
		'SZ' => 'SZL',
		'TC' => 'USD',
		'TD' => 'XAF',
		'TF' => 'EUR',
		'TG' => 'XOF',
		'TH' => 'THB',
		'TJ' => 'TJS',
		'TK' => 'NZD',
		'TL' => 'USD',
		'TM' => 'TMT',
		'TN' => 'TND',
		'TO' => 'TOP',
		'TR' => 'TRY',
		'TT' => 'TTD',
		'TV' => 'AUD',
		'TW' => 'TWD',
		'TZ' => 'TZS',
		'UA' => 'UAH',
		'UG' => 'UGX',
		'UM' => 'USD',
		'US' => 'USD',
		'UY' => 'UYU',
		'UZ' => 'UZS',
		'VA' => 'EUR',
		'VC' => 'XCD',
		'VE' => 'VES',
		'VG' => 'USD',
		'VI' => 'USD',
		'VN' => 'VND',
		'VU' => 'VUV',
		'WF' => 'XPF',
		'WS' => 'WST',
		'YE' => 'YER',
		'YT' => 'EUR',
		'ZA' => 'ZAR',
		'ZM' => 'ZMW',
		'ZW' => 'ZWG',
	);
}
