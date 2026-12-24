<?php
/**
 * Shipping zones and rates.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

use WP_Error;
use ZestCart\Support\Address;

defined( 'ABSPATH' ) || exit;

/**
 * Zones are checked in order; the first that matches the destination supplies
 * the shipping options. A zone matches when the destination is in one of its
 * countries/states and (if it lists any) one of its postcodes. Destinations no
 * zone covers use "Everywhere else" (zone 0), which can be left empty to not
 * ship there at all.
 */
final class ShippingService {

	public const OTHER_ZONE = 0;

	/**
	 * Method types.
	 *
	 * @var MethodTypes
	 */
	private MethodTypes $types;

	/**
	 * Loaded configuration.
	 *
	 * @var array{zones: array<int, array<string, mixed>>, other: array<string, mixed>}|null
	 */
	private ?array $config = null;

	/**
	 * Constructor.
	 *
	 * @param MethodTypes $types Method types.
	 */
	public function __construct( MethodTypes $types ) {
		$this->types = $types;
	}

	/**
	 * Method types registry.
	 */
	public function types(): MethodTypes {
		return $this->types;
	}

	/**
	 * Zones (in order) and the "Everywhere else" methods.
	 *
	 * @return array{zones: array<int, array<string, mixed>>, other: array<string, mixed>}
	 */
	public function config(): array {
		if ( null !== $this->config ) {
			return $this->config;
		}
		global $wpdb;
		$p = $wpdb->prefix;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$zones     = $wpdb->get_results( "SELECT * FROM {$p}zestcart_shipping_zones ORDER BY position, id", ARRAY_A );
		$locations = $wpdb->get_results( "SELECT * FROM {$p}zestcart_shipping_zone_locations ORDER BY id", ARRAY_A );
		$methods   = $wpdb->get_results( "SELECT * FROM {$p}zestcart_shipping_methods ORDER BY position, id", ARRAY_A );
		// phpcs:enable

		$by_zone = array();
		foreach ( $methods ?: array() as $m ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$settings                         = json_decode( (string) $m['settings'], true );
			$by_zone[ (int) $m['zone_id'] ][] = array(
				'id'       => (int) $m['id'],
				'type'     => $m['method'],
				'title'    => $m['title'],
				'enabled'  => (bool) $m['enabled'],
				'settings' => is_array( $settings ) ? $settings : array(),
			);
		}
		$locs = array();
		foreach ( $locations ?: array() as $l ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$locs[ (int) $l['zone_id'] ][ $l['type'] ][] = $l['code'];
		}

		$out = array();
		foreach ( $zones ?: array() as $z ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$id    = (int) $z['id'];
			$out[] = array(
				'id'        => $id,
				'name'      => $z['name'],
				'countries' => $locs[ $id ]['country'] ?? array(),
				'states'    => $locs[ $id ]['state'] ?? array(),
				'postcodes' => $locs[ $id ]['postcode'] ?? array(),
				'methods'   => $by_zone[ $id ] ?? array(),
			);
		}

		$this->config = array(
			'zones' => $out,
			'other' => array(
				'id'      => self::OTHER_ZONE,
				'name'    => __( 'Everywhere else', 'zestcart' ),
				'methods' => $by_zone[ self::OTHER_ZONE ] ?? array(),
			),
		);
		return $this->config;
	}

	/**
	 * For an order the customer collects (a local pickup was chosen at checkout): the pickup
	 * address and hours set on that method ('' when none). Null when the order is delivered.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function pickup_for( array $order ): ?string {
		$id = (int) ( $order['id'] ?? 0 );
		if ( ! $id || empty( $order['shipping'] ) ) {
			return null;
		}
		$choice = json_decode( (string) zestcart()->orders->meta( $id, 'shipping_choice' ), true );
		if ( 'local_pickup' !== ( $choice['type'] ?? '' ) ) {
			return null;
		}
		$config = $this->config();
		foreach ( array_merge( array( $config['other'] ), $config['zones'] ) as $zone ) {
			foreach ( (array) ( $zone['methods'] ?? array() ) as $m ) {
				if ( (int) $m['id'] === (int) ( $choice['method_id'] ?? 0 ) ) {
					return trim( (string) ( $m['settings']['address'] ?? '' ) );
				}
			}
		}
		return '';
	}

	/**
	 * The zone for a destination (or "Everywhere else").
	 *
	 * @param array{country: string, state: string, postcode: string, city: string} $destination Normalised destination.
	 * @return array<string, mixed>
	 */
	public function zone_for( array $destination ): array {
		$config = $this->config();
		foreach ( $config['zones'] as $zone ) {
			if ( $this->zone_matches( $zone, $destination ) ) {
				return $zone;
			}
		}
		return $config['other'];
	}

	/**
	 * Where parcels leave from: the store's address (Settings → General).
	 *
	 * @since 0.1.7
	 * @return array{name: string, email: string, address1: string, city: string, state: string, postcode: string, country: string}
	 */
	public static function origin(): array {
		$s = zestcart()->settings;
		return array(
			'name'     => (string) $s->get( 'store_name' ),
			'email'    => (string) $s->get( 'store_email' ),
			'address1' => (string) $s->get( 'store_address1' ),
			'city'     => (string) $s->get( 'store_city' ),
			'state'    => (string) $s->get( 'store_state' ),
			'postcode' => (string) $s->get( 'store_postcode' ),
			'country'  => (string) $s->get( 'store_country' ),
		);
	}

	/**
	 * Shipping options for a package.
	 *
	 * @param array<string, mixed> $package lines, subtotal, quantity, weight, destination (normalised).
	 * @return array<int, array{id: string, method_id: int, type: string, service: string, label: string, cost: int, description: string}>
	 */
	public function rates( array $package ): array {
		if ( '' === ( $package['destination']['country'] ?? '' ) ) {
			return array();
		}
		$package['origin'] = $package['origin'] ?? self::origin();
		$zone              = $this->zone_for( $package['destination'] );
		$rates             = array();
		foreach ( $zone['methods'] as $method ) {
			$type = $this->types->get( $method['type'] );
			if ( ! $method['enabled'] || ! $type ) {
				continue;
			}
			$title = '' !== trim( (string) $method['title'] ) ? $method['title'] : $type->title();
			foreach ( $type->rates( $method['settings'] + array( '_method_id' => (int) $method['id'] ), $package ) as $rate ) {
				if ( ! isset( $rate['cost'] ) ) { // Add-on output: skip anything without a price.
					continue;
				}
				$service = preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) ( $rate['service'] ?? '' ) );
				$label   = trim( (string) ( $rate['label'] ?? '' ) );
				$rates[] = array(
					'id'          => 'm' . $method['id'] . ( '' !== $service ? ':' . $service : '' ),
					'method_id'   => $method['id'],
					'type'        => $method['type'],
					'service'     => $service,
					// A service's own name ("FedEx Ground") wins over the method's title.
					'label'       => '' !== $label ? $label : $title,
					'cost'        => max( 0, (int) $rate['cost'] ),
					'description' => (string) ( $rate['description'] ?? '' ),
				);
			}
		}

		/**
		 * Filters shipping options for a package.
		 *
		 * @param array $rates   Rates.
		 * @param array $package Package.
		 * @param array $zone    Matched zone.
		 */
		return (array) apply_filters( 'zestcart_shipping_rates', $rates, $package, $zone );
	}

	/**
	 * Replaces the whole configuration (admin save). Existing IDs are kept so shoppers' choices survive.
	 *
	 * @param array<string, mixed> $input { zones: [ { id?, name, countries[], states[], postcodes[], methods[] } ], other: { methods[] } }.
	 * @return true|WP_Error
	 */
	public function save( array $input ) {
		$errors = array();
		$zones  = array();
		foreach ( array_values( (array) ( $input['zones'] ?? array() ) ) as $i => $zone ) {
			$zone = (array) $zone;
			$name = trim( sanitize_text_field( (string) ( $zone['name'] ?? '' ) ) );
			if ( '' === $name ) {
				$errors[ "zones.$i.name" ] = __( 'Give this zone a name.', 'zestcart' );
			}
			$countries = array_values( array_unique( array_filter( array_map( static fn( $c ) => strtoupper( trim( (string) $c ) ), (array) ( $zone['countries'] ?? array() ) ), static fn( $c ) => (bool) preg_match( '/^[A-Z]{2}$/', $c ) ) ) );
			$states    = array();
			foreach ( (array) ( $zone['states'] ?? array() ) as $s ) {
				$parts = explode( ':', (string) $s, 2 );
				if ( 2 === count( $parts ) && preg_match( '/^[A-Z]{2}$/', strtoupper( $parts[0] ) ) && '' !== trim( $parts[1] ) ) {
					$country  = strtoupper( $parts[0] );
					$states[] = $country . ':' . Address::state_code( $country, $parts[1] );
				}
			}
			$postcodes = array_values( array_filter( array_map( static fn( $p ) => mb_substr( strtoupper( trim( sanitize_text_field( (string) $p ) ) ), 0, 100 ), (array) ( $zone['postcodes'] ?? array() ) ) ) );
			if ( ! $countries && ! $states && ! $postcodes ) {
				$errors[ "zones.$i.regions" ] = __( 'Add at least one country, state or postcode.', 'zestcart' );
			}
			$zones[] = array(
				'id'        => absint( $zone['id'] ?? 0 ),
				'name'      => mb_substr( $name, 0, 150 ),
				'countries' => $countries,
				'states'    => array_values( array_unique( $states ) ),
				'postcodes' => $postcodes,
				'methods'   => $this->clean_methods( (array) ( $zone['methods'] ?? array() ), "zones.$i", $errors ),
			);
		}
		$other = $this->clean_methods( (array) ( $input['other']['methods'] ?? array() ), 'other', $errors );

		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_shipping',
				__( 'Some shipping settings need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		global $wpdb;
		$p = $wpdb->prefix;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "DELETE FROM {$p}zestcart_shipping_zone_locations" );
		$wpdb->query( "DELETE FROM {$p}zestcart_shipping_methods" );
		$wpdb->query( "DELETE FROM {$p}zestcart_shipping_zones" );
		$ok = true;
		foreach ( $zones as $position => $zone ) {
			$row = array(
				'name'     => $zone['name'],
				'position' => $position,
			);
			if ( $zone['id'] ) {
				$row['id'] = $zone['id'];
			}
			$ok = $ok && false !== $wpdb->insert( "{$p}zestcart_shipping_zones", $row );
			$id = $zone['id'] ? $zone['id'] : (int) $wpdb->insert_id;
			foreach ( array(
				'country'  => $zone['countries'],
				'state'    => $zone['states'],
				'postcode' => $zone['postcodes'],
			) as $type => $codes ) {
				foreach ( $codes as $code ) {
					$ok = $ok && false !== $wpdb->insert(
						"{$p}zestcart_shipping_zone_locations",
						array(
							'zone_id' => $id,
							'type'    => $type,
							'code'    => $code,
						)
					);
				}
			}
			$ok = $ok && $this->insert_methods( $id, $zone['methods'] );
		}
		$ok = $ok && $this->insert_methods( self::OTHER_ZONE, $other );
		$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal.
		// phpcs:enable

		$this->config = null;
		if ( ! $ok ) {
			return new WP_Error( 'zestcart_db_error', __( 'Shipping settings could not be saved. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires after shipping zones and methods are saved.
		 */
		do_action( 'zestcart_shipping_saved' );
		return true;
	}

	/**
	 * Whether a zone covers a destination.
	 *
	 * @param array<string, mixed>                                                  $zone        Zone.
	 * @param array{country: string, state: string, postcode: string, city: string} $destination Destination.
	 */
	private function zone_matches( array $zone, array $destination ): bool {
		$regions = array_merge( $zone['countries'], $zone['states'] );
		if ( $regions ) {
			$in_region = in_array( $destination['country'], $zone['countries'], true );
			foreach ( $zone['states'] as $state ) {
				list( $country, $code ) = explode( ':', $state, 2 );
				if ( $country === $destination['country'] && Address::state_matches( $code, $country, $destination['state'] ) ) {
					$in_region = true;
				}
			}
			if ( ! $in_region ) {
				return false;
			}
		}
		if ( $zone['postcodes'] ) {
			foreach ( $zone['postcodes'] as $pattern ) {
				if ( Address::postcode_matches( $pattern, $destination['postcode'] ) ) {
					return true;
				}
			}
			return false;
		}
		return (bool) $regions;
	}

	/**
	 * Validates a zone's methods against their type's fields.
	 *
	 * @param array<int, mixed>     $methods Raw methods.
	 * @param string                $path    Error path prefix.
	 * @param array<string, string> $errors  Errors (by reference).
	 * @return array<int, array<string, mixed>>
	 */
	private function clean_methods( array $methods, string $path, array &$errors ): array {
		$out = array();
		foreach ( array_values( $methods ) as $i => $m ) {
			$m    = (array) $m;
			$type = $this->types->get( (string) ( $m['type'] ?? '' ) );
			if ( ! $type ) {
				$errors[ "$path.methods.$i.type" ] = __( 'Unknown shipping method.', 'zestcart' );
				continue;
			}
			$enabled  = ! empty( $m['enabled'] );
			$settings = array();
			foreach ( $type->fields() as $key => $field ) {
				// Missing from the request (an API client, a field added in an update): its default.
				$raw = ( (array) ( $m['settings'] ?? array() ) )[ $key ] ?? ( $field['default'] ?? null );
				switch ( $field['type'] ) {
					case 'money':
						if ( null === $raw || '' === $raw ) {
							$value = null;
						} elseif ( is_numeric( $raw ) && (int) $raw >= 0 ) {
							$value = (int) $raw;
						} else {
							$errors[ "$path.methods.$i.settings.$key" ] = __( 'Enter a valid amount.', 'zestcart' );
							$value                                      = null;
						}
						break;
					case 'toggle':
						$value = (bool) wp_validate_boolean( $raw );
						break;
					case 'textarea':
						$value = mb_substr( sanitize_textarea_field( (string) $raw ), 0, 1000 );
						break;
					default:
						$value = mb_substr( sanitize_text_field( (string) $raw ), 0, 200 );
				}
				if ( $enabled && ! empty( $field['required'] ) && ( null === $value || '' === $value ) ) {
					$errors[ "$path.methods.$i.settings.$key" ] = __( 'Required while this method is on.', 'zestcart' );
				}
				$settings[ $key ] = $value;
			}
			$out[] = array(
				'id'       => absint( $m['id'] ?? 0 ),
				'type'     => $type->id(),
				'title'    => mb_substr( trim( sanitize_text_field( (string) ( $m['title'] ?? '' ) ) ), 0, 150 ),
				'enabled'  => $enabled,
				'settings' => $settings,
			);
		}
		return $out;
	}

	/**
	 * Inserts methods for a zone.
	 *
	 * @param int                              $zone_id Zone ID.
	 * @param array<int, array<string, mixed>> $methods Clean methods.
	 */
	private function insert_methods( int $zone_id, array $methods ): bool {
		global $wpdb;
		foreach ( $methods as $position => $m ) {
			$row = array(
				'zone_id'  => $zone_id,
				'method'   => $m['type'],
				'title'    => $m['title'],
				'enabled'  => (int) $m['enabled'],
				'settings' => wp_json_encode( $m['settings'] ),
				'position' => $position,
			);
			if ( $m['id'] ) {
				$row['id'] = $m['id'];
			}
			if ( false === $wpdb->insert( "{$wpdb->prefix}zestcart_shipping_methods", $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
		}
		return true;
	}
}
