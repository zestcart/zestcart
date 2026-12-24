<?php
/**
 * Multi-currency: which currencies shoppers can pick, exchange rates and conversion.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

use WP_Error;
use ZestCart\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Catalogue prices, delivery costs and fixed coupon amounts are kept in the store's
 * base currency. When a shopper picks another currency, each of those amounts is
 * converted first and the cart is then worked out in that currency, so every total
 * adds up exactly and the order is charged in it.
 *
 * A rate is how many units of the currency one unit of the base currency buys
 * (major units), including any markup. Orders keep the rate they were placed at.
 */
final class Currencies {

	public const OPTION       = 'zestcart_currencies';
	public const RATES_OPTION = 'zestcart_exchange_rates';
	public const COOKIE       = 'zestcart_currency';
	public const QUERY        = 'zestcart_currency';

	/** Cookie and parameter name before 0.1.3, still read so saved choices and old links keep working. */
	private const LEGACY  = 'zc_currency';
	public const HOOK     = 'zestcart_exchange_rates';
	public const ROUNDING = array( 'none', 'whole', 'nine', 'nine_whole' );

	/**
	 * The shopper's currency for this request (cached).
	 *
	 * @var string|null
	 */
	private static ?string $current = null;

	/**
	 * Settings cache.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $settings = null;

	/**
	 * Whether this request's currency was worked out (not a saved choice).
	 *
	 * @var bool
	 */
	private static bool $detected = false;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_switch' ), 1 );
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
		add_action( 'template_redirect', array( self::class, 'cache_guard' ), 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'cache_check_script' ), 1 );
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * The store's own currency.
	 */
	public static function base(): string {
		return (string) zestcart()->settings->get( 'currency' );
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array{enabled: bool, geo: bool, geo_database: string, currencies: array<int, array{code: string, auto: bool, rate: float, markup: float, rounding: string}>}
	 */
	public static function settings(): array {
		if ( null !== self::$settings ) {
			return self::$settings;
		}
		$s    = get_option( self::OPTION, array() );
		$s    = is_array( $s ) ? $s : array();
		$base = self::base();
		$list = array();
		foreach ( (array) ( $s['currencies'] ?? array() ) as $c ) {
			$code = strtoupper( (string) ( $c['code'] ?? '' ) );
			if ( $code === $base || ! isset( Settings::currencies()[ $code ] ) || isset( $list[ $code ] ) ) {
				continue; // The base currency is always offered; it isn't a row of its own.
			}
			$list[ $code ] = array(
				'code'     => $code,
				'auto'     => ! empty( $c['auto'] ),
				'rate'     => max( 0.0, (float) ( $c['rate'] ?? 0 ) ),
				'markup'   => max( 0.0, min( 50.0, (float) ( $c['markup'] ?? 0 ) ) ),
				'rounding' => in_array( $c['rounding'] ?? '', self::ROUNDING, true ) ? (string) $c['rounding'] : 'none',
			);
		}
		self::$settings = array(
			'enabled'      => ! empty( $s['enabled'] ),
			'geo'          => ! empty( $s['geo'] ),
			'geo_database' => (string) ( $s['geo_database'] ?? '' ),
			'currencies'   => array_values( $list ),
		);
		return self::$settings;
	}

	/**
	 * Rates fetched automatically.
	 *
	 * @return array{base: string, rates: array<string, float>, updated_at: string|null, error: string}
	 */
	public static function fetched(): array {
		$r = get_option( self::RATES_OPTION, array() );
		$r = is_array( $r ) ? $r : array();
		return array(
			'base'       => (string) ( $r['base'] ?? '' ),
			'rates'      => array_map( 'floatval', (array) ( $r['rates'] ?? array() ) ),
			'updated_at' => isset( $r['updated_at'] ) ? (string) $r['updated_at'] : null,
			'error'      => (string) ( $r['error'] ?? '' ),
		);
	}

	/**
	 * Codes shoppers can pick: the base currency first, then each one with a usable rate.
	 *
	 * @return array<int, string>
	 */
	public static function available(): array {
		$codes = array( self::base() );
		$s     = self::settings();
		if ( ! $s['enabled'] ) {
			return $codes;
		}
		foreach ( $s['currencies'] as $c ) {
			if ( self::rate( $c['code'] ) > 0 ) {
				$codes[] = $c['code'];
			}
		}
		return $codes;
	}

	/**
	 * Whether shoppers can pick more than one currency.
	 */
	public static function active(): bool {
		return count( self::available() ) > 1;
	}

	/**
	 * One currency's settings row, or null for the base currency or an unknown one.
	 *
	 * @param string $code ISO code.
	 * @return array{code: string, auto: bool, rate: float, markup: float, rounding: string}|null
	 */
	public static function row( string $code ): ?array {
		foreach ( self::settings()['currencies'] as $c ) {
			if ( $c['code'] === $code ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Units of $code that one unit of the base currency buys, markup included. 0 when unusable.
	 *
	 * @param string $code ISO code.
	 */
	public static function rate( string $code ): float {
		if ( self::base() === $code ) {
			return 1.0;
		}
		$c = self::row( $code );
		if ( ! $c ) {
			return 0.0;
		}
		if ( $c['auto'] ) {
			$f    = self::fetched();
			$rate = self::base() === $f['base'] ? (float) ( $f['rates'][ $code ] ?? 0 ) : 0.0;
			if ( $rate <= 0 ) {
				$rate = $c['rate']; // No rate fetched yet (or the service is down): the owner's fallback, if any.
			}
		} else {
			$rate = $c['rate'];
		}
		$rate *= 1 + $c['markup'] / 100;

		/**
		 * Filters the exchange rate used for a currency (units per one unit of the base currency).
		 *
		 * @param float  $rate Rate, markup included. 0 hides the currency.
		 * @param string $code ISO code.
		 */
		return max( 0.0, (float) apply_filters( 'zestcart_exchange_rate', $rate, $code ) );
	}

	/**
	 * Decimal places for a currency.
	 *
	 * @param string $code ISO code.
	 */
	public static function decimals( string $code ): int {
		return (int) ( Settings::currencies()[ $code ][2] ?? 2 );
	}

	/**
	 * The shopper's currency for this request.
	 */
	public static function current(): string {
		if ( null !== self::$current ) {
			return self::$current;
		}
		$base = self::base();
		if ( ! self::settings()['enabled'] ) {
			return $base; // Not cached: settings can change within a request (admin saves, tests).
		}
		$available = self::available();
		$wanted    = '';
		// Headless storefronts can say which currency they show.
		if ( isset( $_SERVER['HTTP_X_ZESTCART_CURRENCY'] ) ) {
			$wanted = strtoupper( sanitize_key( wp_unslash( $_SERVER['HTTP_X_ZESTCART_CURRENCY'] ) ) );
		} elseif ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			$wanted = strtoupper( sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		} elseif ( isset( $_COOKIE[ self::LEGACY ] ) ) {
			$wanted = strtoupper( sanitize_key( wp_unslash( $_COOKIE[ self::LEGACY ] ) ) );
		}
		if ( ! in_array( $wanted, $available, true ) ) {
			self::$detected = true;
			$own            = self::settings()['geo'] ? self::detect() : '';
			/**
			 * Filters the currency a shopper sees before they pick one (e.g. from their country).
			 * Anything not offered falls back to the base currency.
			 *
			 * @param string             $code      The base currency, or the visitor's own when
			 *                                      "Show visitors their own currency" is on and it's offered.
			 * @param array<int, string> $available Codes shoppers can pick.
			 */
			$wanted = (string) apply_filters( 'zestcart_default_currency', '' !== $own ? $own : $base, $available );
		}
		self::$current = in_array( $wanted, $available, true ) ? $wanted : $base;
		return self::$current;
	}

	/**
	 * The visitor's own currency from their country, when it's one shoppers can pick; else ''.
	 */
	public static function detect(): string {
		$code = Geo::currency_for( Geo::country() );
		return '' !== $code && in_array( $code, self::available(), true ) ? $code : '';
	}

	/**
	 * Pages in another currency than the store's are never stored by page caches, so a cached
	 * page always shows the store currency; the visitor's own currency then comes from
	 * cache_check_script(). A currency found from the visitor's country is remembered.
	 */
	public static function cache_guard(): void {
		if ( ! self::active() || is_admin() ) {
			return;
		}
		$code = self::current();
		if ( self::base() !== $code ) {
			nocache_headers();
			if ( self::$detected ) {
				self::set_current( $code ); // Safe: this response is never cached.
			}
		}
	}

	/**
	 * A tiny check at the top of each page that shows the store currency: if the visitor uses
	 * another (a saved choice, or their country's when that's on) the page came from a cache,
	 * so it's loaded once more, past the cache.
	 */
	public static function cache_check_script(): void {
		if ( ! self::active() || is_admin() || self::base() !== self::current() ) {
			return;
		}
		$data = array(
			'page'  => self::base(),
			'codes' => self::available(),
			'geo'   => self::settings()['geo'],
			'url'   => rest_url( 'zestcart/v1/currency' ),
		);
		// No file: a few lines that must run before the page shows, printed in the head.
		wp_register_script( 'zestcart-currency-check', false, array(), ZESTCART_VERSION, false );
		wp_enqueue_script( 'zestcart-currency-check' );
		wp_add_inline_script( 'zestcart-currency-check', "(function(d){var s=window.sessionStorage,k='zcCurrencyReload',n=location.href;function go(){try{if(s.getItem(k+'Off'))return;if(s.getItem(k)===n){s.setItem(k+'Off','1');return;}s.setItem(k,n);}catch(e){return;}location.reload();}try{if(s.getItem(k)&&s.getItem(k)!==n)s.removeItem(k);}catch(e){}var m=document.cookie.match(/(?:^|; )zestcart_currency=([A-Za-z]{3})/);if(m){m=m[1].toUpperCase();if(m!==d.page&&d.codes.indexOf(m)>-1)go();}else if(d.geo&&window.fetch){fetch(d.url,{credentials:'same-origin',cache:'no-store'}).then(function(r){return r.json();}).then(function(r){if(r&&r.currency&&r.currency!==d.page)go();}).catch(function(){});}})(" . wp_json_encode( $data ) . ');' );
	}

	/**
	 * GET /zestcart/v1/currency: the visitor's currency, remembered. Used by cache_check_script().
	 */
	public static function register_route(): void {
		register_rest_route(
			'zestcart/v1',
			'/currency',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function () {
					$code = self::current();
					if ( self::active() ) {
						self::set_current( $code );
					}
					$res = rest_ensure_response(
						array(
							'currency' => $code,
							'base'     => self::base(),
						)
					);
					$res->header( 'Cache-Control', 'no-store, private, max-age=0' );
					return $res;
				},
			)
		);
	}

	/**
	 * Switches this request (and, when headers allow, the visitor) to a currency.
	 *
	 * @param string $code ISO code.
	 */
	public static function set_current( string $code ): bool {
		$code = strtoupper( $code );
		if ( ! in_array( $code, self::available(), true ) ) {
			return false;
		}
		self::$current           = $code;
		self::$detected          = false;
		$_COOKIE[ self::COOKIE ] = $code;
		if ( ! headers_sent() ) {
			$args = array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false, // A display preference; the page-cache check reads it.
				'samesite' => 'Lax',
			);
			setcookie( self::COOKIE, $code, $args );

			/**
			 * Name of an extra cookie set while a visitor uses another currency than the store's,
			 * for page caches that can skip visitors with a cookie (e.g. one starting with
			 * `wp-postpass_`, which many hosts' caches skip). Empty: none.
			 *
			 * @param string $name Cookie name.
			 */
			$skip = (string) apply_filters( 'zestcart_currency_cache_cookie', '' );
			if ( '' !== $skip && preg_match( '/^[A-Za-z0-9_\-]+$/', $skip ) ) {
				if ( self::base() !== $code ) {
					setcookie( $skip, '1', $args );
				} elseif ( isset( $_COOKIE[ $skip ] ) ) {
					setcookie( $skip, '', array_merge( $args, array( 'expires' => time() - YEAR_IN_SECONDS ) ) );
				}
			}
		}
		return true;
	}

	/**
	 * Forgets cached values (after settings change, and between tests).
	 */
	public static function reset(): void {
		self::$current  = null;
		self::$settings = null;
		self::$detected = false;
	}

	/**
	 * `?zestcart_currency=EUR` from the switcher: remember the choice and reload without the parameter.
	 * Works without JavaScript; the switcher's form simply submits.
	 */
	public static function maybe_switch(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A display preference, like a language switcher.
		if ( isset( $_GET[ self::QUERY ] ) ) {
			$code = sanitize_key( wp_unslash( $_GET[ self::QUERY ] ) );
		} elseif ( isset( $_GET[ self::LEGACY ] ) ) {
			$code = sanitize_key( wp_unslash( $_GET[ self::LEGACY ] ) );
		} else {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		self::set_current( $code );
		nocache_headers();
		wp_safe_redirect( remove_query_arg( array( self::QUERY, self::LEGACY ) ) );
		exit;
	}

	/**
	 * Converts an amount in the base currency.
	 *
	 * @param int         $minor Base-currency minor units.
	 * @param string|null $to    ISO code (default: the shopper's currency).
	 * @param bool        $price Apply the currency's price rounding (catalogue prices only).
	 */
	public static function convert( int $minor, ?string $to = null, bool $price = false ): int {
		$to   = $to ?? self::current();
		$base = self::base();
		if ( $to === $base || 0 === $minor ) {
			return $minor;
		}
		$rate = self::rate( $to );
		if ( $rate <= 0 ) {
			return $minor;
		}
		$dc    = self::decimals( $to );
		$major = $minor / ( 10 ** self::decimals( $base ) ) * $rate;
		$out   = (int) round( $major * ( 10 ** $dc ) );

		if ( $price && $out > 0 ) {
			$c    = self::row( $to );
			$unit = 10 ** $dc;
			if ( $c && 'whole' === $c['rounding'] ) {
				$out = (int) ( ceil( $out / $unit ) * $unit );
			} elseif ( $c && 'nine' === $c['rounding'] ) {
				// 12.40 → 12.99, 13.00 → 12.99; currencies without cents end in 9 (1,234 → 1,239).
				$out = $dc > 0 ? (int) ( ceil( ( $out + 1 ) / $unit ) * $unit ) - 1 : (int) ( ceil( ( $out + 1 ) / 10 ) * 10 ) - 1;
			} elseif ( $c && 'nine_whole' === $c['rounding'] ) {
				// A whole number ending in 9: 6,715.40 → 6,719, 6,719 stays, 6,720 → 6,729.
				$whole = (int) ceil( $out / $unit );
				$out   = ( (int) ( ceil( ( $whole + 1 ) / 10 ) * 10 ) - 1 ) * $unit;
			}
		}
		return $out;
	}

	/**
	 * Converts an amount back to the base currency (e.g. to compare with a threshold set there).
	 *
	 * @param int    $minor Minor units of $from.
	 * @param string $from  ISO code.
	 */
	public static function to_base( int $minor, string $from ): int {
		$base = self::base();
		$rate = self::rate( $from );
		if ( $from === $base || $rate <= 0 || 0 === $minor ) {
			return $minor;
		}
		return (int) round( $minor / ( 10 ** self::decimals( $from ) ) / $rate * ( 10 ** self::decimals( $base ) ) );
	}

	/**
	 * Converts an amount to the base currency at a given rate (units of $from per base unit).
	 *
	 * @since 0.1.7
	 * @param int    $minor Minor units of $from.
	 * @param string $from  ISO code.
	 * @param float  $rate  Rate.
	 */
	public static function to_base_with( int $minor, string $from, float $rate ): int {
		$base = self::base();
		if ( $from === $base || $rate <= 0 ) {
			return $minor;
		}
		return (int) round( $minor / ( 10 ** self::decimals( $from ) ) / $rate * ( 10 ** self::decimals( $base ) ) );
	}

	/**
	 * Converts an order amount to the base currency using the rate stored on the order.
	 *
	 * @param int    $minor    Minor units of $currency.
	 * @param string $currency ISO code.
	 * @param float  $rate     The order's exchange rate.
	 */
	public static function order_to_base( int $minor, string $currency, float $rate ): int {
		if ( self::base() === $currency || $rate <= 0 ) {
			return $minor;
		}
		return (int) round( $minor / ( 10 ** self::decimals( $currency ) ) / $rate * ( 10 ** self::decimals( self::base() ) ) );
	}

	/**
	 * Adds up per-currency sums of `amount / exchange_rate` from SQL into base minor units.
	 *
	 * @param array<int, array{currency: string, s: float|string|null}> $rows Grouped rows.
	 */
	public static function sum_in_base( array $rows ): int {
		$db    = self::decimals( self::base() );
		$total = 0.0;
		foreach ( $rows as $r ) {
			$total += (float) $r['s'] * ( 10 ** ( $db - self::decimals( (string) $r['currency'] ) ) );
		}
		return (int) round( $total );
	}

	/**
	 * Validates and stores settings.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>|WP_Error Settings, or field errors.
	 */
	public static function save( array $input ) {
		$base   = self::base();
		$known  = Settings::currencies();
		$errors = array();
		$rows   = array();
		$seen   = array();
		foreach ( array_values( (array) ( $input['currencies'] ?? array() ) ) as $i => $c ) {
			$code = strtoupper( (string) ( $c['code'] ?? '' ) );
			if ( ! isset( $known[ $code ] ) ) {
				$errors[ "currencies.$i.code" ] = __( 'Choose a currency.', 'zestcart' );
				continue;
			}
			if ( $code === $base ) {
				$errors[ "currencies.$i.code" ] = __( 'This is your store currency; it’s always offered.', 'zestcart' );
				continue;
			}
			if ( isset( $seen[ $code ] ) ) {
				$errors[ "currencies.$i.code" ] = __( 'This currency is already in the list.', 'zestcart' );
				continue;
			}
			$seen[ $code ] = true;
			$auto          = ! empty( $c['auto'] );
			$rate          = (float) ( $c['rate'] ?? 0 );
			if ( $auto && ( $rate < 0 || $rate > 1000000 ) ) {
				/* translators: 1: base currency, 2: this currency. */
				$errors[ "currencies.$i.rate" ] = sprintf( __( 'How many %2$s one %1$s buys, e.g. 0.012, or leave it empty.', 'zestcart' ), $base, $code );
			} elseif ( ! $auto && ( $rate <= 0 || $rate > 1000000 ) ) {
				/* translators: 1: base currency, 2: this currency. */
				$errors[ "currencies.$i.rate" ] = sprintf( __( 'How many %2$s one %1$s buys, e.g. 0.012.', 'zestcart' ), $base, $code );
			}
			$markup = (float) ( $c['markup'] ?? 0 );
			if ( $markup < 0 || $markup > 50 ) {
				$errors[ "currencies.$i.markup" ] = __( 'Between 0 and 50%.', 'zestcart' );
			}
			$rows[] = array(
				'code'     => $code,
				'auto'     => $auto,
				'rate'     => round( max( 0.0, $rate ), 8 ), // With automatic rates: used until one is fetched.
				'markup'   => round( $markup, 2 ),
				'rounding' => in_array( $c['rounding'] ?? '', self::ROUNDING, true ) ? (string) $c['rounding'] : 'none',
			);
		}
		$db = trim( sanitize_text_field( (string) ( $input['geo_database'] ?? '' ) ) );
		if ( '' !== $db ) {
			try {
				new Mmdb( $db );
			} catch ( \Throwable $e ) {
				$errors['geo_database'] = __( 'No country database (.mmdb file) can be read at this path.', 'zestcart' );
			}
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_currencies',
				__( 'Check the highlighted currencies.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		update_option(
			self::OPTION,
			array(
				'enabled'      => ! empty( $input['enabled'] ),
				'geo'          => ! empty( $input['geo'] ),
				'geo_database' => $db,
				'currencies'   => $rows,
			),
			false
		);
		self::reset();

		// New automatic currencies need a rate straight away.
		$f = self::fetched();
		foreach ( $rows as $r ) {
			if ( $r['auto'] && ( $f['base'] !== $base || empty( $f['rates'][ $r['code'] ] ) ) ) {
				self::refresh();
				break;
			}
		}
		return self::settings();
	}

	/**
	 * Daily rate update, scheduled only while a currency uses automatic rates.
	 */
	public static function ensure_scheduled(): void {
		$s    = self::settings();
		$auto = $s['enabled'] && array_filter( array_column( $s['currencies'], 'auto' ) );
		$next = wp_next_scheduled( self::HOOK );
		if ( $auto && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		} elseif ( ! $auto && $next ) {
			// Nothing uses automatic rates: no daily task, and so no call to the rates service.
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Cron callback.
	 */
	public static function cron(): void {
		self::refresh();
	}

	/**
	 * Stops the schedule (plugin deactivated).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Fetches current rates for the base currency.
	 *
	 * @return true|WP_Error
	 */
	public static function refresh() {
		$s = self::settings();
		if ( ! $s['enabled'] || ! array_filter( array_column( $s['currencies'], 'auto' ) ) ) {
			return true; // Nothing uses automatic rates; don't call out.
		}
		$base = self::base();

		/**
		 * Supplies exchange rates instead of the built-in source. Return an array of
		 * code => rate (units per one unit of $base), or null to use the built-in source.
		 *
		 * @param array<string, float>|null $rates Rates.
		 * @param string                    $base  Base currency.
		 */
		$rates = apply_filters( 'zestcart_fetch_exchange_rates', null, $base );
		if ( ! is_array( $rates ) ) {
			$rates = self::fetch_from_source( $base );
		}
		$old = self::fetched();
		if ( is_wp_error( $rates ) || ! $rates ) {
			$error = is_wp_error( $rates ) ? $rates : new WP_Error( 'zestcart_rates_failed', __( 'Couldn’t get exchange rates.', 'zestcart' ) );
			// Keep the last good rates; just record what went wrong.
			$kept          = get_option( self::RATES_OPTION, array() );
			$kept          = is_array( $kept ) ? $kept : array();
			$kept['error'] = $error->get_error_message();
			update_option( self::RATES_OPTION, $kept, false );
			return $error;
		}
		$clean   = array();
		$suspect = array();
		$last    = $old['base'] === $base ? $old['rates'] : array();
		foreach ( $rates as $code => $rate ) {
			$code = strtoupper( (string) $code );
			if ( ! isset( Settings::currencies()[ $code ] ) || (float) $rate <= 0 ) {
				continue;
			}
			// A rate that suddenly halves or doubles is far more likely a bad answer than a real
			// move, and a rate near zero would make everything almost free: keep the last one.
			$before = (float) ( $last[ $code ] ?? 0 );
			if ( $before > 0 && ( (float) $rate < $before / 2 || (float) $rate > $before * 2 ) ) {
				$suspect[]      = $code;
				$clean[ $code ] = $before;
				continue;
			}
			$clean[ $code ] = (float) $rate;
		}
		update_option(
			self::RATES_OPTION,
			array(
				'base'       => $base,
				'rates'      => $clean,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				'error'      => $suspect
					/* translators: %s: currency codes. */
					? sprintf( __( 'The new rate for %s changed by more than half since the last update, so the previous rate is still used. Check it, and set the rate by hand if the change is real.', 'zestcart' ), implode( ', ', $suspect ) )
					: '',
				'previous'   => $old['base'] === $base ? $old['rates'] : array(),
			),
			false
		);
		return true;
	}

	/**
	 * Built-in source: ExchangeRate-API's open endpoint (no key; updated daily; attribution shown in Settings).
	 *
	 * @param string $base Base currency.
	 * @return array<string, float>|WP_Error
	 */
	private static function fetch_from_source( string $base ) {
		$res = wp_remote_get(
			'https://open.er-api.com/v6/latest/' . rawurlencode( $base ),
			array(
				'timeout'    => 10,
				'user-agent' => 'ZestCart/' . ( defined( 'ZESTCART_VERSION' ) ? ZESTCART_VERSION : '1' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) || ! is_array( $body ) || 'success' !== ( $body['result'] ?? '' ) || ! is_array( $body['rates'] ?? null ) ) {
			return new WP_Error( 'zestcart_rates_failed', __( 'The exchange-rate service didn’t answer. ZestCart keeps using the last rates and tries again tomorrow.', 'zestcart' ) );
		}
		return array_map( 'floatval', $body['rates'] );
	}

	/**
	 * Admin/REST shape: settings plus the rate each currency is using now.
	 *
	 * @return array<string, mixed>
	 */
	public static function to_array(): array {
		$s = self::settings();
		$f = self::fetched();
		return array(
			'enabled'      => $s['enabled'],
			'geo'          => $s['geo'],
			'geo_database' => $s['geo_database'],
			'geo_source'   => Geo::source(),
			'geo_found'    => Geo::database(),
			'base'         => self::base(),
			'currencies'   => array_map(
				static fn( $c ) => array_merge(
					$c,
					array(
						'auto_rate'      => self::base() === $f['base'] ? ( $f['rates'][ $c['code'] ] ?? null ) : null,
						'effective_rate' => self::rate( $c['code'] ),
					)
				),
				$s['currencies']
			),
			'rates'        => array(
				'updated_at' => $f['updated_at'] ? Time::iso( $f['updated_at'] ) : null,
				'error'      => $f['error'],
			),
			'options'      => array_map(
				static fn( $code, $info ) => array(
					'value' => $code,
					'label' => $code . ' — ' . $info[0],
				),
				array_keys( Settings::currencies() ),
				Settings::currencies()
			),
		);
	}
}
