<?php
/**
 * Base for courier add-ons: live rates for several services, and shipping labels.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A shipping method backed by a courier's API. Extend it and implement services() and
 * quote(); ZestCart packs the cart, caches answers, applies the owner's markup, hides the
 * services they switched off, and falls back to a fixed price when the courier doesn't
 * answer. Implement create_label() (and void_label()) to let the owner buy labels from the
 * order screen, or automatically when an order moves to Processing; the tracking number is added to the
 * order and the customer gets the "Order shipped" email.
 *
 * Keep API keys in your extension's settings (`zestcart.json`, `password` fields), not in
 * fields(): a method is added once per zone, but keys belong to the account.
 *
 * @since 0.1.7
 */
abstract class Carrier extends MethodType {

	/** How long a quote is reused for the same parcels and address. */
	protected const CACHE_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Carrier ID for tracking links (`zestcart_shipping_carriers`), e.g. "fedex".
	 */
	abstract public function carrier(): string;

	/**
	 * Services the courier offers, code => name ("FEDEX_GROUND" => "FedEx Ground").
	 * Numeric codes ("12") become integer keys in PHP; ZestCart casts them back to strings.
	 *
	 * @return array<int|string, string>
	 */
	abstract public function services(): array;

	/**
	 * Asks the courier for prices.
	 *
	 * @param array<string, mixed>             $settings Method settings.
	 * @param array<int, array<string, mixed>> $parcels  From Packer::pack(), in the store's units: weight, dimensions [l, w, h].
	 * @param array<string, mixed>             $package  The package: destination, origin, currency, subtotal (store currency), lines.
	 * @return array<string, array{cost: int, description?: string}>|WP_Error By service code; cost in minor units of the store currency (see to_store_currency()).
	 */
	abstract protected function quote( array $settings, array $parcels, array $package );

	/**
	 * Your own settings for each method (shown after the shared ones). Keys must not start
	 * with `service_`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function extra_fields(): array {
		return array();
	}

	/**
	 * Whether this method can buy labels (credentials for it set, say).
	 *
	 * @param array<string, mixed> $settings Method settings.
	 */
	public function supports_labels( array $settings ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return false;
	}

	/**
	 * Buys a label.
	 *
	 * @param array<string, mixed> $settings Method settings.
	 * @param array<string, mixed> $shipment The shipment. order: { id, number, currency, total }; service: code;
	 *                                       reference: text for the label; from and to: { name, company, email, phone,
	 *                                       address1, address2, city, state, postcode, country }; parcels: [{ weight,
	 *                                       dimensions, items }] in the store's units; items: [{ name, sku, quantity,
	 *                                       unit_value (minor units of the order currency), unit_weight, origin_country }].
	 * @return array<string, mixed>|WP_Error { tracking: string, numbers?: string[], files: [{ content, format }],
	 *         cost?: minor units, currency?: ISO code, reference?: what void_label() needs, data?: array }.
	 *         `content` is the raw file (not base64); format pdf, png, gif or zpl.
	 */
	public function create_label( array $settings, array $shipment ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new WP_Error( 'zestcart_labels_unsupported', __( 'This carrier can’t create labels.', 'zestcart' ) );
	}

	/**
	 * Cancels a label that hasn't been used, so the courier doesn't charge for it.
	 *
	 * @param array<string, mixed> $settings Method settings.
	 * @param array<string, mixed> $label    The stored label: tracking, numbers, reference, data.
	 * @return true|WP_Error
	 */
	public function void_label( array $settings, array $label ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new WP_Error( 'zestcart_labels_unsupported', __( 'This carrier can’t cancel labels here. Cancel it in your carrier account.', 'zestcart' ) );
	}

	// ---- Shared settings ----

	/**
	 * Definition for the admin UI, marked as live-priced so the zone list doesn't show a cost.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return parent::to_array() + array( 'live' => true );
	}

	/**
	 * Settings: the services to offer, markup, packing, fallback price, automatic labels,
	 * then extra_fields().
	 *
	 * @return array<string, array<string, mixed>>
	 */
	final public function fields(): array {
		$fields = array();
		foreach ( $this->services() as $code => $name ) {
			$fields[ self::service_key( (string) $code ) ] = array(
				'type'    => 'toggle',
				'label'   => $name,
				'default' => true,
			);
		}
		$weight = (string) zestcart()->settings->get( 'weight_unit' );
		$dim    = (string) zestcart()->settings->get( 'dimension_unit' );
		return $fields + array(
			'markup_percent' => array(
				'type'  => 'number',
				'label' => __( 'Add to the courier’s price (%)', 'zestcart' ),
				'help'  => __( 'Covers packing or card fees. Use a negative number to give a discount.', 'zestcart' ),
			),
			'markup_fixed'   => array(
				'type'  => 'money',
				'label' => __( 'Add a fixed amount', 'zestcart' ),
			),
			'packing'        => array(
				'type'    => 'select',
				'label'   => __( 'Packing', 'zestcart' ),
				'options' => array(
					'individual' => __( 'Each item in its own parcel', 'zestcart' ),
					'boxes'      => __( 'Pack items into my boxes', 'zestcart' ),
					'weight'     => __( 'Group items by weight', 'zestcart' ),
				),
				'default' => 'individual',
				'help'    => __( 'Rates use each product’s weight and size (Products → Shipping).', 'zestcart' ),
			),
			'boxes'          => array(
				'type'  => 'textarea',
				'label' => __( 'Your boxes', 'zestcart' ),
				/* translators: 1: dimension unit, 2: weight unit. */
				'help'  => sprintf( __( 'One per line: name, inside length x width x height (%1$s), most weight it holds (%2$s), empty box weight. Example: Medium, 30 x 20 x 15, 10, 0.3', 'zestcart' ), $dim, $weight ),
			),
			'max_weight'     => array(
				'type'  => 'number',
				/* translators: %s: weight unit. */
				'label' => sprintf( __( 'Most weight in one parcel (%s)', 'zestcart' ), $weight ),
				'help'  => __( 'For “Group items by weight”.', 'zestcart' ),
			),
			'fallback'       => array(
				'type'  => 'money',
				'label' => __( 'Price when the courier doesn’t answer', 'zestcart' ),
				'help'  => __( 'Leave empty to hide this method until the courier answers again.', 'zestcart' ),
			),
			'auto_labels'    => array(
				'type'  => 'toggle',
				'label' => __( 'Create the label automatically when an order is ready to ship', 'zestcart' ),
				'help'  => __( 'When the order moves to Processing (paid, or cash on delivery). Uses the service the customer chose, and emails the customer the tracking number.', 'zestcart' ),
			),
		) + $this->extra_fields();
	}

	/**
	 * Settings key of a service's on/off switch.
	 *
	 * @param string $code Service code.
	 */
	public static function service_key( string $code ): string {
		return substr( 'service_' . trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $code ) ), '_' ), 0, 40 );
	}

	/**
	 * Whether the owner offers a service (on unless switched off).
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $code     Service code.
	 */
	public function offers( array $settings, string $code ): bool {
		$key = self::service_key( $code );
		return ! array_key_exists( $key, $settings ) || wp_validate_boolean( $settings[ $key ] );
	}

	// ---- Rates ----

	/**
	 * Not used: see rates().
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param array<string, mixed> $package  Package.
	 */
	final public function rate( array $settings, array $package ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return null;
	}

	/**
	 * Packs the cart, asks the courier (cached), applies markup.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param array<string, mixed> $package  Package.
	 * @return array<int, array<string, mixed>>
	 */
	public function rates( array $settings, array $package ): array {
		$parcels = $this->parcels( $settings, (array) ( $package['lines'] ?? array() ) );
		if ( ! $parcels ) {
			return array();
		}
		$key    = 'zestcart_rates_' . md5( (string) wp_json_encode( array( $this->id(), $settings, $package['origin'] ?? null, $package['destination'] ?? null, $parcels, $package['subtotal'] ?? 0 ) ) );
		$quotes = get_transient( $key );
		if ( ! is_array( $quotes ) ) {
			$quotes = $this->quote( $settings, $parcels, $package );
			if ( is_wp_error( $quotes ) ) {
				$this->log( 'rates', $quotes );
				$quotes = array();
			} else {
				set_transient( $key, $quotes, static::CACHE_TTL );
			}
		}

		$names = $this->services();
		$out   = array();
		foreach ( (array) $quotes as $code => $q ) {
			$code = (string) $code;
			if ( ! $this->offers( $settings, $code ) || ! isset( $q['cost'] ) ) {
				continue;
			}
			$out[] = array(
				'service'     => $code,
				'label'       => $names[ $code ] ?? $code,
				'cost'        => $this->marked_up( (int) $q['cost'], $settings ),
				'description' => (string) ( $q['description'] ?? '' ),
			);
		}
		if ( ! $out && null !== ( $settings['fallback'] ?? null ) && '' !== (string) $settings['fallback'] ) {
			return array(
				array(
					'cost' => max( 0, (int) $settings['fallback'] ),
				),
			);
		}
		usort( $out, static fn( $a, $b ) => $a['cost'] <=> $b['cost'] );
		return $out;
	}

	/**
	 * Packs lines with the method's packing settings.
	 *
	 * @param array<string, mixed>             $settings Settings.
	 * @param array<int, array<string, mixed>> $lines    Cart or order lines (quantity, unit_weight or weight, dimensions, needs_shipping).
	 * @return array<int, array<string, mixed>>
	 */
	public function parcels( array $settings, array $lines ): array {
		$mode = (string) ( $settings['packing'] ?? 'individual' );
		return Packer::pack( $lines, $mode, 'boxes' === $mode ? Packer::parse_boxes( (string) ( $settings['boxes'] ?? '' ) ) : array(), (float) ( $settings['max_weight'] ?? 0 ) );
	}

	/**
	 * Price with the owner's markup.
	 *
	 * @param int                  $cost     Minor units.
	 * @param array<string, mixed> $settings Settings.
	 */
	protected function marked_up( int $cost, array $settings ): int {
		$percent = is_numeric( $settings['markup_percent'] ?? null ) ? (float) $settings['markup_percent'] : 0.0;
		$fixed   = (int) ( $settings['markup_fixed'] ?? 0 );
		return max( 0, (int) round( $cost * ( 1 + $percent / 100 ) ) + $fixed );
	}

	// ---- Helpers for subclasses ----

	/**
	 * Converts a courier's price to minor units of the store currency. Null when the currency
	 * differs and ZestCart has no exchange rate for it (Settings → General → Other currencies).
	 *
	 * @param float  $amount   Major units, as couriers send them ("12.34").
	 * @param string $currency ISO code.
	 */
	public static function to_store_currency( float $amount, string $currency ): ?int {
		$base     = \ZestCart\Support\Currencies::base();
		$currency = strtoupper( $currency );
		$minor    = (int) round( $amount * ( 10 ** \ZestCart\Support\Currencies::decimals( '' !== $currency ? $currency : $base ) ) );
		if ( '' === $currency || $currency === $base ) {
			return $minor;
		}
		$fetched = \ZestCart\Support\Currencies::fetched();
		$rate    = $fetched['base'] === $base ? (float) ( $fetched['rates'][ $currency ] ?? 0 ) : 0.0;
		if ( $rate <= 0 ) {
			$rate = \ZestCart\Support\Currencies::rate( $currency );
		}
		return $rate > 0 ? \ZestCart\Support\Currencies::to_base_with( $minor, $currency, $rate ) : null;
	}

	/**
	 * A weight in the store's unit converted to kg, g, lb or oz.
	 *
	 * @param float  $value Weight.
	 * @param string $to    Unit.
	 */
	public static function weight( float $value, string $to ): float {
		$grams = array(
			'kg' => 1000.0,
			'g'  => 1.0,
			'lb' => 453.59237,
			'oz' => 28.349523125,
		);
		$from  = (string) zestcart()->settings->get( 'weight_unit' );
		return $value * ( $grams[ $from ] ?? 1000.0 ) / ( $grams[ $to ] ?? 1000.0 );
	}

	/**
	 * A length in the store's unit converted to cm, m, mm, in or ft.
	 *
	 * @param float  $value Length.
	 * @param string $to    Unit.
	 */
	public static function length( float $value, string $to ): float {
		$mm   = array(
			'cm' => 10.0,
			'm'  => 1000.0,
			'mm' => 1.0,
			'in' => 25.4,
			'ft' => 304.8,
		);
		$from = (string) zestcart()->settings->get( 'dimension_unit' );
		return $value * ( $mm[ $from ] ?? 10.0 ) / ( $mm[ $to ] ?? 10.0 );
	}

	/**
	 * Calls a courier API with JSON. Returns the decoded body, or WP_Error with the courier's
	 * own message when the status isn't 2xx.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $url     Address.
	 * @param array<string, mixed> $args    headers, body (array → JSON, string as is), timeout.
	 * @return array<string, mixed>|WP_Error
	 */
	protected function http( string $method, string $url, array $args = array() ) {
		$headers = (array) ( $args['headers'] ?? array() );
		$body    = $args['body'] ?? null;
		if ( is_array( $body ) ) {
			$body                    = (string) wp_json_encode( $body );
			$headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';
		}
		$response = wp_remote_request(
			$url,
			array(
				'method'  => $method,
				'headers' => $headers + array( 'Accept' => 'application/json' ),
				'body'    => $body,
				'timeout' => (int) ( $args['timeout'] ?? 8 ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );
		if ( $code < 200 || $code > 299 ) {
			return new WP_Error(
				'zestcart_carrier_http',
				/* translators: 1: carrier, 2: HTTP status, 3: message. */
				sprintf( __( '%1$s answered %2$d: %3$s', 'zestcart' ), $this->title(), $code, $this->error_message( is_array( $json ) ? $json : array(), $raw ) ),
				array(
					'status' => $code,
					'body'   => is_array( $json ) ? $json : $raw,
				)
			);
		}
		return is_array( $json ) ? $json : array( '_raw' => $raw );
	}

	/**
	 * The courier's error text from an error body. Override for your API's shape.
	 *
	 * @param array<string, mixed> $json Decoded body.
	 * @param string               $raw  Raw body.
	 */
	protected function error_message( array $json, string $raw ): string {
		foreach ( array( 'message', 'error_description', 'error', 'detail' ) as $k ) {
			if ( isset( $json[ $k ] ) && is_string( $json[ $k ] ) ) {
				return $json[ $k ];
			}
		}
		return mb_substr( wp_strip_all_tags( $raw ), 0, 300 );
	}

	/**
	 * Notes a failure for the owner (PHP error log while WP_DEBUG_LOG is on).
	 *
	 * @param string   $what  What failed.
	 * @param WP_Error $error Error.
	 */
	protected function log( string $what, WP_Error $error ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( sprintf( '[ZestCart %s] %s failed: %s', $this->id(), $what, $error->get_error_message() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		/**
		 * Fires when a courier call fails.
		 *
		 * @param string   $id    Method type ID.
		 * @param string   $what  rates or label.
		 * @param WP_Error $error Error.
		 */
		do_action( 'zestcart_carrier_error', $this->id(), $what, $error );
	}
}
