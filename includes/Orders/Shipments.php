<?php
/**
 * Shipment tracking: carrier, tracking number and link on an order.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * An order's shipments, kept in its meta. Adding one writes an order note and fires
 * `zestcart_order_shipped`, which sends the customer the "Order shipped" email. Adding a
 * shipment doesn't change the order's status. Available as zestcart()->shipments.
 */
final class Shipments {

	public const META = 'shipments';

	/** Most shipments on one order. */
	public const MAX = 20;

	/**
	 * Carriers: id => [ name, tracking link with {number} ]. Add-ons and stores add their own
	 * with the `zestcart_shipping_carriers` filter.
	 *
	 * @return array<string, array{name: string, url: string}>
	 */
	public static function carriers(): array {
		$list = array(
			'india_post'     => array( 'India Post', 'https://www.indiapost.gov.in/_layouts/15/dop.portal.tracking/trackconsignment.aspx?consignmentnumber={number}' ),
			'delhivery'      => array( 'Delhivery', 'https://www.delhivery.com/track-v2/package/{number}' ),
			'bluedart'       => array( 'Blue Dart', 'https://www.bluedart.com/web/guest/trackdartresult?trackFor=0&trackNo={number}' ),
			'dtdc'           => array( 'DTDC', 'https://www.dtdc.in/trace.asp?strCnno={number}' ),
			'xpressbees'     => array( 'Xpressbees', 'https://www.xpressbees.com/shipment/tracking?awbNo={number}' ),
			'ecom_express'   => array( 'Ecom Express (Delhivery)', 'https://www.delhivery.com/track-v2/package/{number}' ),
			'shiprocket'     => array( 'Shiprocket', 'https://shiprocket.co/tracking/{number}' ),
			'dhl'            => array( 'DHL', 'https://www.dhl.com/global-en/home/tracking.html?tracking-id={number}' ),
			'fedex'          => array( 'FedEx', 'https://www.fedex.com/fedextrack/?trknbr={number}' ),
			'ups'            => array( 'UPS', 'https://www.ups.com/track?tracknum={number}' ),
			'usps'           => array( 'USPS', 'https://tools.usps.com/go/TrackConfirmAction?tLabels={number}' ),
			'royal_mail'     => array( 'Royal Mail', 'https://www.royalmail.com/track-your-item#/tracking-results/{number}' ),
			'canada_post'    => array( 'Canada Post', 'https://www.canadapost-postescanada.ca/track-reperage/en#/search?searchFor={number}' ),
			'australia_post' => array( 'Australia Post', 'https://auspost.com.au/mypost/track/#/details/{number}' ),
			'aramex'         => array( 'Aramex', 'https://www.aramex.com/track/results?ShipmentNumber={number}' ),
		);
		$out  = array();
		foreach ( $list as $id => [ $name, $url ] ) {
			$out[ $id ] = array(
				'name' => $name,
				'url'  => $url,
			);
		}
		/**
		 * Filters the carriers offered when adding a shipment.
		 *
		 * @param array $carriers id => { name, url } where url contains {number}.
		 */
		return (array) apply_filters( 'zestcart_shipping_carriers', $out );
	}

	/**
	 * An order's shipments, oldest first, each with its tracking link.
	 *
	 * @param int $order_id Order.
	 * @return array<int, array{id: string, carrier: string, carrier_name: string, number: string, url: string, shipped_at: string}>
	 */
	public function for_order( int $order_id ): array {
		$raw  = json_decode( (string) zestcart()->orders->meta( $order_id, self::META ), true );
		$list = is_array( $raw ) ? array_values( array_filter( $raw, 'is_array' ) ) : array();
		return array_map( array( $this, 'with_link' ), $list );
	}

	/**
	 * Adds the carrier's name and the tracking link.
	 *
	 * @param array<string, mixed> $s Stored shipment.
	 * @return array{id: string, carrier: string, carrier_name: string, number: string, url: string, shipped_at: string}
	 */
	private function with_link( array $s ): array {
		$carriers = self::carriers();
		$carrier  = (string) ( $s['carrier'] ?? 'other' );
		$known    = $carriers[ $carrier ] ?? null;
		$number   = (string) ( $s['number'] ?? '' );
		$url      = '' !== (string) ( $s['url'] ?? '' ) ? (string) $s['url'] : ( $known ? str_replace( '{number}', rawurlencode( $number ), $known['url'] ) : '' );
		return array(
			'id'           => (string) ( $s['id'] ?? '' ),
			'carrier'      => $carrier,
			'carrier_name' => $known ? $known['name'] : (string) ( $s['carrier_name'] ?? '' ),
			'number'       => $number,
			'url'          => $url,
			'shipped_at'   => (string) ( $s['shipped_at'] ?? '' ),
		);
	}

	/**
	 * Adds a shipment.
	 *
	 * @param int                  $order_id Order.
	 * @param array<string, mixed> $input    carrier (an id, or "other" with carrier_name), number, url (optional; "other" only).
	 * @param bool                 $notify   Email the customer.
	 * @return array<string, mixed>|WP_Error The shipment, or `zestcart_invalid_shipment` with data.fields.
	 */
	public function add( int $order_id, array $input, bool $notify = true ) {
		$order = zestcart()->orders->find( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$errors   = array();
		$carriers = self::carriers();
		$carrier  = sanitize_key( (string) ( $input['carrier'] ?? '' ) );
		$name     = mb_substr( trim( sanitize_text_field( (string) ( $input['carrier_name'] ?? '' ) ) ), 0, 60 );
		$number   = mb_substr( trim( sanitize_text_field( (string) ( $input['number'] ?? '' ) ) ), 0, 100 );
		$url      = '';
		if ( ! isset( $carriers[ $carrier ] ) ) {
			if ( 'other' !== $carrier ) {
				$errors['carrier'] = __( 'Choose a carrier.', 'zestcart' );
			} elseif ( '' === $name ) {
				$errors['carrier_name'] = __( 'Enter the carrier’s name.', 'zestcart' );
			}
			$url = esc_url_raw( trim( (string) ( $input['url'] ?? '' ) ), array( 'http', 'https' ) );
			if ( '' !== trim( (string) ( $input['url'] ?? '' ) ) && '' === $url ) {
				$errors['url'] = __( 'Enter a full link starting with https://.', 'zestcart' );
			}
		}
		if ( '' === $number ) {
			$errors['number'] = __( 'Enter the tracking number.', 'zestcart' );
		}
		$list = $this->stored( $order_id );
		if ( count( $list ) >= self::MAX ) {
			/* translators: %d: maximum number of shipments. */
			$errors['number'] = sprintf( __( 'An order can have at most %d shipments.', 'zestcart' ), self::MAX );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_shipment',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		$shipment = array(
			'id'         => wp_generate_password( 8, false ),
			'carrier'    => isset( $carriers[ $carrier ] ) ? $carrier : 'other',
			'number'     => $number,
			'shipped_at' => gmdate( 'c' ),
		);
		if ( 'other' === $shipment['carrier'] ) {
			$shipment['carrier_name'] = $name;
			$shipment['url']          = $url;
		}
		$list[] = $shipment;
		zestcart()->orders->update_meta( $order_id, self::META, (string) wp_json_encode( $list ) );
		$shipment = $this->with_link( $shipment );

		/* translators: 1: carrier, 2: tracking number. */
		zestcart()->orders->add_note( $order_id, sprintf( __( 'Shipped with %1$s, tracking number %2$s.', 'zestcart' ), $shipment['carrier_name'], $number ), false, get_current_user_id() ?: null ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found

		/**
		 * Fires after a shipment is added to an order. ZestCart emails the customer when $notify is true.
		 *
		 * @param int   $order_id Order ID.
		 * @param array $shipment id, carrier, carrier_name, number, url, shipped_at.
		 * @param bool  $notify   Whether to email the customer.
		 */
		do_action( 'zestcart_order_shipped', $order_id, $shipment, $notify );
		return $shipment;
	}

	/**
	 * Removes a shipment (a typo, or a parcel that never left).
	 *
	 * @param int    $order_id    Order.
	 * @param string $shipment_id Shipment.
	 */
	public function remove( int $order_id, string $shipment_id ): bool {
		$list = $this->stored( $order_id );
		$left = array_values( array_filter( $list, static fn( $s ) => ( $s['id'] ?? '' ) !== $shipment_id ) );
		if ( count( $left ) === count( $list ) ) {
			return false;
		}
		zestcart()->orders->update_meta( $order_id, self::META, (string) wp_json_encode( $left ) );
		return true;
	}

	/**
	 * Shipments as stored.
	 *
	 * @param int $order_id Order.
	 * @return array<int, array<string, mixed>>
	 */
	private function stored( int $order_id ): array {
		$raw = json_decode( (string) zestcart()->orders->meta( $order_id, self::META ), true );
		return is_array( $raw ) ? array_values( array_filter( $raw, 'is_array' ) ) : array();
	}
}
