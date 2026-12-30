<?php
/**
 * Shipping labels bought from courier add-ons, on the order screen or automatically.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Shipping\Carrier;

defined( 'ABSPATH' ) || exit;

/**
 * An order's labels live in its meta (`shipping_labels`); the files sit in the protected
 * uploads folder and are only served to people who handle orders. Creating a label adds its
 * tracking number as a shipment (so the customer gets the "Order shipped" email) and a note.
 * Available as zestcart()->shipping_labels.
 *
 * @since 0.1.7
 */
final class ShippingLabels {

	public const META = 'shipping_labels';

	/** Most labels on one order. */
	public const MAX = 20;

	private const FORMATS = array(
		'pdf' => 'application/pdf',
		'png' => 'image/png',
		'gif' => 'image/gif',
		'zpl' => 'text/plain',
	);

	/**
	 * Hooks.
	 */
	public function init(): void {
		// Processing = ready to ship: paid orders, and cash-on-delivery orders that aren't paid yet.
		add_action( 'zestcart_order_status_processing', array( $this, 'maybe_schedule' ) );
		add_action( 'zestcart_auto_shipping_label', array( $this, 'auto' ) );
		add_action( 'admin_post_zestcart_shipping_label', array( $this, 'serve' ) );
	}

	// ---- Which couriers can label an order ----

	/**
	 * Courier methods that can buy labels, with their services. The one the customer chose
	 * comes first, with their service as the default.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<int, array{method_id: int, title: string, carrier: string, services: array<string, string>, service: string}>
	 */
	public function options( array $order ): array {
		$choice = $this->choice( (int) $order['id'] );
		$config = zestcart()->shipping->config();
		$picked = array(); // One method per courier: the one the customer chose, else the first.
		foreach ( array_merge( array_column( $config['zones'], 'methods' ), array( $config['other']['methods'] ) ) as $list ) {
			foreach ( $list as $m ) {
				$type = zestcart()->shipping->types()->get( (string) $m['type'] );
				if ( ! $type instanceof Carrier || ! $m['enabled'] || ! $type->supports_labels( $m['settings'] ) ) {
					continue;
				}
				$mine = (int) ( $choice['method_id'] ?? 0 ) === (int) $m['id'];
				if ( ! isset( $picked[ $m['type'] ] ) || $mine ) {
					$picked[ $m['type'] ] = array( $m, $type, $mine );
				}
			}
		}
		$out = array();
		foreach ( $picked as [ $m, $type, $mine ] ) {
			$services = array();
			foreach ( $type->services() as $code => $name ) {
				if ( $type->offers( $m['settings'], (string) $code ) ) {
					$services[ (string) $code ] = $name;
				}
			}
			$option = array(
				'method_id' => (int) $m['id'],
				'title'     => '' !== trim( (string) $m['title'] ) ? (string) $m['title'] : $type->title(),
				'carrier'   => $type->carrier(),
				'services'  => $services,
				'service'   => $mine && isset( $services[ (string) ( $choice['service'] ?? '' ) ] ) ? (string) $choice['service'] : (string) array_key_first( $services ),
			);
			if ( $mine ) {
				array_unshift( $out, $option );
			} else {
				$out[] = $option;
			}
		}
		return $out;
	}

	/**
	 * A shipping method by ID, from any zone.
	 *
	 * @param int $method_id Method.
	 * @return array<string, mixed>|null
	 */
	private static function method( int $method_id ): ?array {
		$config = zestcart()->shipping->config();
		foreach ( array_merge( array_column( $config['zones'], 'methods' ), array( $config['other']['methods'] ) ) as $list ) {
			foreach ( $list as $m ) {
				if ( (int) $m['id'] === $method_id ) {
					return $m;
				}
			}
		}
		return null;
	}

	/**
	 * The delivery option the customer chose at checkout.
	 *
	 * @param int $order_id Order.
	 * @return array{rate_id?: string, method_id?: int, type?: string, service?: string, label?: string}
	 */
	public function choice( int $order_id ): array {
		$c = json_decode( (string) zestcart()->orders->meta( $order_id, 'shipping_choice' ), true );
		return is_array( $c ) ? $c : array();
	}

	/**
	 * The order's items as lines the packer reads (today's product weights and sizes).
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<int, array<string, mixed>>
	 */
	public function lines( array $order ): array {
		$resolver = new \ZestCart\Catalog\Purchasable( zestcart()->products );
		$lines    = array();
		foreach ( (array) $order['items'] as $item ) {
			if ( ! $item['product_id'] ) {
				continue;
			}
			$r = $resolver->resolve( (int) $item['product_id'], $item['variant_id'] ? (int) $item['variant_id'] : null );
			if ( ! $r['needs_shipping'] ) {
				continue;
			}
			$lines[] = array(
				'key'         => (string) $item['id'],
				'name'        => (string) $item['name'],
				'sku'         => (string) ( $item['sku'] ?? '' ),
				'quantity'    => (int) $item['quantity'],
				'unit_weight' => (float) $r['weight'],
				'dimensions'  => $r['dimensions'] ?? array( 0.0, 0.0, 0.0 ),
				'unit_value'  => (int) $item['quantity'] > 0 ? (int) round( (int) $item['total'] / (int) $item['quantity'] ) : 0,
			);
		}
		return $lines;
	}

	// ---- Labels ----

	/**
	 * An order's labels, newest last.
	 *
	 * @param int $order_id Order.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_order( int $order_id ): array {
		$raw = json_decode( (string) zestcart()->orders->meta( $order_id, self::META ), true );
		return is_array( $raw ) ? array_values( array_filter( $raw, 'is_array' ) ) : array();
	}

	/**
	 * Labels as the admin sees them: no file paths or courier data, a download link each.
	 *
	 * @param int $order_id Order.
	 * @return array<int, array<string, mixed>>
	 */
	public function present( int $order_id ): array {
		return array_map(
			static function ( array $l ) use ( $order_id ): array {
				$files = array();
				foreach ( array_keys( (array) ( $l['files'] ?? array() ) ) as $i ) {
					// Not wp_nonce_url(): it HTML-escapes the "&", and this URL goes out as JSON.
					$files[] = add_query_arg(
						array(
							'action'   => 'zestcart_shipping_label',
							'order'    => $order_id,
							'label'    => $l['id'],
							'file'     => $i,
							'_wpnonce' => wp_create_nonce( 'zestcart_shipping_label_' . $order_id ),
						),
						admin_url( 'admin-post.php' )
					);
				}
				return array(
					'id'         => (string) $l['id'],
					'carrier'    => (string) ( $l['carrier_name'] ?? '' ),
					'service'    => (string) ( $l['service_name'] ?? '' ),
					'tracking'   => (string) ( $l['tracking'] ?? '' ),
					'parcels'    => (int) ( $l['parcels'] ?? 1 ),
					'cost'       => isset( $l['cost'] ) ? (int) $l['cost'] : null,
					'currency'   => (string) ( $l['currency'] ?? '' ),
					'created_at' => (string) ( $l['created_at'] ?? '' ),
					'voided'     => ! empty( $l['voided'] ),
					'files'      => $files,
				);
			},
			$this->for_order( $order_id )
		);
	}

	/**
	 * The parcels a label would be bought for, so the owner can check weights first.
	 *
	 * @param array<string, mixed> $order     Order.
	 * @param int                  $method_id Method.
	 * @return array<int, array<string, mixed>>
	 */
	public function parcels( array $order, int $method_id ): array {
		$m    = self::method( $method_id );
		$type = $m ? zestcart()->shipping->types()->get( (string) $m['type'] ) : null;
		return $type instanceof Carrier ? $type->parcels( $m['settings'], $this->lines( $order ) ) : array();
	}

	/**
	 * Buys a label.
	 *
	 * @param int                  $order_id Order.
	 * @param array<string, mixed> $input    method_id, service, parcels (optional: [{ weight, dimensions }] to override packing), notify.
	 * @return array<string, mixed>|WP_Error The stored label.
	 */
	public function create( int $order_id, array $input ) {
		$order = zestcart()->orders->find( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$to = (array) ( $order['shipping'] ?? $order['billing'] ?? array() );
		if ( '' === (string) ( $to['line1'] ?? '' ) || '' === (string) ( $to['country'] ?? '' ) ) {
			return new WP_Error( 'zestcart_label_no_address', __( 'This order has no delivery address.', 'zestcart' ), array( 'status' => 400 ) );
		}
		$labels = $this->for_order( $order_id );
		if ( count( $labels ) >= self::MAX ) {
			/* translators: %d: most labels. */
			return new WP_Error( 'zestcart_label_limit', sprintf( __( 'An order can have at most %d labels.', 'zestcart' ), self::MAX ), array( 'status' => 400 ) );
		}
		$m    = self::method( (int) ( $input['method_id'] ?? 0 ) );
		$type = $m ? zestcart()->shipping->types()->get( (string) $m['type'] ) : null;
		if ( ! $type instanceof Carrier || ! $type->supports_labels( $m['settings'] ) ) {
			return new WP_Error( 'zestcart_label_carrier', __( 'Choose a courier that can create labels.', 'zestcart' ), array( 'status' => 400 ) );
		}
		$services = $type->services();
		$service  = (string) ( $input['service'] ?? '' );
		if ( ! isset( $services[ $service ] ) ) {
			return new WP_Error( 'zestcart_label_service', __( 'Choose a service.', 'zestcart' ), array( 'status' => 400 ) );
		}

		$lines   = $this->lines( $order );
		$parcels = $type->parcels( $m['settings'], $lines );
		if ( ! empty( $input['parcels'] ) && is_array( $input['parcels'] ) ) {
			$parcels = array();
			foreach ( array_slice( $input['parcels'], 0, 50 ) as $p ) {
				$p    = (array) $p;
				$dims = array_map( static fn( $d ) => max( 0.0, (float) $d ), array_slice( array_pad( (array) ( $p['dimensions'] ?? array() ), 3, 0 ), 0, 3 ) );
				if ( (float) ( $p['weight'] ?? 0 ) <= 0 ) {
					return new WP_Error( 'zestcart_label_weight', __( 'Enter a weight for every parcel.', 'zestcart' ), array( 'status' => 400 ) );
				}
				$parcels[] = array(
					'weight'     => (float) $p['weight'],
					'dimensions' => $dims,
					'box'        => '',
					'items'      => array(),
				);
			}
		}
		if ( ! $parcels ) {
			return new WP_Error( 'zestcart_label_nothing', __( 'Nothing in this order needs delivery.', 'zestcart' ), array( 'status' => 400 ) );
		}

		$origin   = \ZestCart\Shipping\ShippingService::origin();
		$shipment = array(
			'order'     => array(
				'id'       => (int) $order['id'],
				'number'   => (string) $order['number'],
				'currency' => (string) $order['currency'],
				'total'    => (int) $order['total'],
			),
			'service'   => $service,
			/* translators: %s: order number. */
			'reference' => sprintf( __( 'Order %s', 'zestcart' ), $order['number'] ),
			'from'      => array(
				'name'     => $origin['name'],
				'company'  => $origin['name'],
				'email'    => $origin['email'],
				'phone'    => '',
				'address1' => $origin['address1'],
				'address2' => '',
				'city'     => $origin['city'],
				'state'    => $origin['state'],
				'postcode' => $origin['postcode'],
				'country'  => $origin['country'],
			),
			'to'        => array(
				'name'     => trim( ( $to['first_name'] ?? '' ) . ' ' . ( $to['last_name'] ?? '' ) ),
				'company'  => (string) ( $to['company'] ?? '' ),
				'email'    => (string) ( '' !== (string) ( $to['email'] ?? '' ) ? $to['email'] : $order['email'] ),
				'phone'    => (string) ( '' !== (string) ( $to['phone'] ?? '' ) ? $to['phone'] : ( $order['billing']['phone'] ?? '' ) ),
				'address1' => (string) $to['line1'],
				'address2' => (string) ( $to['line2'] ?? '' ),
				'city'     => (string) ( $to['city'] ?? '' ),
				'state'    => (string) ( $to['state'] ?? '' ),
				'postcode' => (string) ( $to['postcode'] ?? '' ),
				'country'  => (string) $to['country'],
			),
			'parcels'   => $parcels,
			'items'     => array_map(
				static fn( $l ) => array(
					'name'           => $l['name'],
					'sku'            => $l['sku'],
					'quantity'       => $l['quantity'],
					'unit_value'     => $l['unit_value'],
					'unit_weight'    => $l['unit_weight'],
					'origin_country' => $origin['country'],
				),
				$lines
			),
		);
		/**
		 * Filters a shipment before a label is bought (to add a phone number, say).
		 *
		 * @param array $shipment Shipment.
		 * @param array $order    Order.
		 * @param int   $method_id Method.
		 */
		$shipment = (array) apply_filters( 'zestcart_shipping_label_request', $shipment, $order, (int) $m['id'] );

		$result = $type->create_label( $m['settings'], $shipment );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$tracking = trim( (string) ( $result['tracking'] ?? '' ) );
		if ( '' === $tracking || empty( $result['files'] ) ) {
			return new WP_Error( 'zestcart_label_empty', __( 'The courier didn’t send a label back. Check your courier account before trying again.', 'zestcart' ), array( 'status' => 502 ) );
		}

		// Only label files (PDF, PNG, ZPL: see FORMATS) are written, in the protected downloads folder.
		$base = \ZestCart\Catalog\Downloads::base_dir();
		$id   = strtolower( wp_generate_password( 10, false ) );
		$dir  = $base . '/labels-' . bin2hex( random_bytes( 16 ) );
		if ( '' === $base || ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'zestcart_label_storage', __( 'The label couldn’t be saved. Check that the uploads folder is writable.', 'zestcart' ), array( 'status' => 500 ) );
		}
		$files = array();
		foreach ( array_values( (array) $result['files'] ) as $i => $f ) {
			$format  = strtolower( (string) ( $f['format'] ?? 'pdf' ) );
			$format  = isset( self::FORMATS[ $format ] ) ? $format : 'pdf';
			$path    = sprintf( '%s/label-%s-%d.%s', $dir, sanitize_file_name( (string) $order['number'] ), $i + 1, $format );
			$content = (string) ( $f['content'] ?? '' );
			// Never write code, an archive, or a PDF with JavaScript or attachments: the same check as
			// downloads, made before anything is written.
			if ( '' === $content || true !== \ZestCart\Support\Storage::check_bytes( $content, basename( $path ) ) ) {
				continue;
			}
			file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$files[] = $path;
		}

		$carriers = Shipments::carriers();
		$carrier  = $type->carrier();
		$shipped  = zestcart()->shipments->add(
			$order_id,
			isset( $carriers[ $carrier ] )
				? array(
					'carrier' => $carrier,
					'number'  => $tracking,
				)
				: array(
					'carrier'      => 'other',
					'carrier_name' => $type->title(),
					'number'       => $tracking,
				),
			(bool) ( $input['notify'] ?? true )
		);

		$label    = array(
			'id'           => $id,
			'method_id'    => (int) $m['id'],
			'type'         => $type->id(),
			'carrier'      => $carrier,
			'carrier_name' => $type->title(),
			'service'      => $service,
			'service_name' => $services[ $service ],
			'tracking'     => $tracking,
			'numbers'      => array_values( array_map( 'strval', (array) ( $result['numbers'] ?? array( $tracking ) ) ) ),
			'parcels'      => count( $parcels ),
			'cost'         => isset( $result['cost'] ) ? (int) $result['cost'] : null,
			'currency'     => (string) ( $result['currency'] ?? '' ),
			'reference'    => (string) ( $result['reference'] ?? $tracking ),
			'data'         => (array) ( $result['data'] ?? array() ),
			'files'        => $files,
			'shipment_id'  => is_wp_error( $shipped ) ? '' : (string) $shipped['id'],
			'created_at'   => gmdate( 'c' ),
			'voided'       => false,
		);
		$labels[] = $label;
		zestcart()->orders->update_meta( $order_id, self::META, (string) wp_json_encode( $labels ) );
		/* translators: 1: courier, 2: service, 3: tracking number. */
		zestcart()->orders->add_note( $order_id, sprintf( __( 'Shipping label created: %1$s %2$s, tracking number %3$s.', 'zestcart' ), $type->title(), $services[ $service ], $tracking ), false, get_current_user_id() ?: null ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found

		/**
		 * Fires after a shipping label is bought.
		 *
		 * @param int   $order_id Order.
		 * @param array $label    Stored label.
		 */
		do_action( 'zestcart_shipping_label_created', $order_id, $label );
		return $label;
	}

	/**
	 * Cancels a label with the courier, removes its tracking number and deletes its files.
	 *
	 * @param int    $order_id Order.
	 * @param string $label_id Label.
	 * @return true|WP_Error
	 */
	public function void( int $order_id, string $label_id ) {
		$labels = $this->for_order( $order_id );
		foreach ( $labels as $i => $l ) {
			if ( $l['id'] !== $label_id ) {
				continue;
			}
			if ( ! empty( $l['voided'] ) ) {
				return true;
			}
			$m    = self::method( (int) $l['method_id'] );
			$type = zestcart()->shipping->types()->get( (string) ( $m['type'] ?? $l['type'] ) );
			if ( ! $type instanceof Carrier ) {
				return new WP_Error( 'zestcart_label_carrier', __( 'The courier’s add-on isn’t active, so the label can’t be cancelled here.', 'zestcart' ), array( 'status' => 400 ) );
			}
			$done = $type->void_label( (array) ( $m['settings'] ?? array() ), $l );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			foreach ( (array) $l['files'] as $file ) {
				if ( is_string( $file ) && file_exists( $file ) ) {
					wp_delete_file( $file );
				}
			}
			if ( '' !== (string) $l['shipment_id'] ) {
				zestcart()->shipments->remove( $order_id, (string) $l['shipment_id'] );
			}
			$labels[ $i ]['voided'] = true;
			$labels[ $i ]['files']  = array();
			zestcart()->orders->update_meta( $order_id, self::META, (string) wp_json_encode( $labels ) );
			/* translators: 1: courier, 2: tracking number. */
			zestcart()->orders->add_note( $order_id, sprintf( __( 'Shipping label cancelled: %1$s, tracking number %2$s.', 'zestcart' ), (string) $l['carrier_name'], (string) $l['tracking'] ), false, get_current_user_id() ?: null ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			/**
			 * Fires after a shipping label is cancelled.
			 *
			 * @param int   $order_id Order.
			 * @param array $label    Label.
			 */
			do_action( 'zestcart_shipping_label_voided', $order_id, $l );
			return true;
		}
		return new WP_Error( 'zestcart_not_found', __( 'Label not found.', 'zestcart' ), array( 'status' => 404 ) );
	}

	// ---- Automatic labels ----

	/**
	 * When an order moves to Processing with a courier service whose method creates labels
	 * automatically, buys it in the background (so a slow courier doesn't hold up the payment).
	 *
	 * @param int $order_id Order.
	 */
	public function maybe_schedule( int $order_id ): void {
		$choice = $this->choice( $order_id );
		$m      = self::method( (int) ( $choice['method_id'] ?? 0 ) );
		if ( ! $m || empty( $m['settings']['auto_labels'] ) || '' === (string) ( $choice['service'] ?? '' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( 'zestcart_auto_shipping_label', array( $order_id ) ) ) {
			wp_schedule_single_event( time(), 'zestcart_auto_shipping_label', array( $order_id ) );
		}
	}

	/**
	 * Buys the automatic label; a failure is written on the order for the owner.
	 *
	 * @param int $order_id Order.
	 */
	public function auto( int $order_id ): void {
		if ( $this->for_order( $order_id ) ) {
			return; // Already labelled (by hand, or an earlier run).
		}
		$order = zestcart()->orders->find( $order_id );
		if ( ! $order || ! in_array( $order['status'], array( 'processing', 'on-hold' ), true ) ) {
			return;
		}
		$choice = $this->choice( $order_id );
		$made   = $this->create(
			$order_id,
			array(
				'method_id' => (int) ( $choice['method_id'] ?? 0 ),
				'service'   => (string) ( $choice['service'] ?? '' ),
				'notify'    => true,
			)
		);
		if ( is_wp_error( $made ) ) {
			/* translators: %s: reason. */
			zestcart()->orders->add_note( $order_id, sprintf( __( '⚠ The shipping label wasn’t created automatically: %s Create it from the order’s Shipping label card.', 'zestcart' ), $made->get_error_message() ) );
		}
	}

	// ---- Files ----

	/**
	 * Sends a label file to someone who handles orders.
	 */
	public function serve(): void {
		$order_id = absint( $_GET['order'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		if ( ! Plugin::can_handle_orders() || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) ( $_GET['_wpnonce'] ?? '' ) ) ), 'zestcart_shipping_label_' . $order_id ) ) {
			wp_die( esc_html__( 'Sorry, you can’t download this label.', 'zestcart' ), '', array( 'response' => 403 ) );
		}
		$label_id = sanitize_key( (string) wp_unslash( $_GET['label'] ?? '' ) );
		$index    = absint( $_GET['file'] ?? 0 );
		foreach ( $this->for_order( $order_id ) as $l ) {
			$path   = $l['id'] === $label_id ? \ZestCart\Support\Storage::current_path( (string) ( $l['files'][ $index ] ?? '' ) ) : '';
			$real   = '' === $path ? false : realpath( $path );
			$inside = false;
			// uploads/zestcart/downloads, or the folder versions before 0.1.15 used (left in place).
			foreach ( \ZestCart\Support\Storage::read_dirs( 'downloads' ) as $dir ) {
				$root   = realpath( $dir );
				$inside = $inside || ( false !== $real && false !== $root && str_starts_with( $real, trailingslashit( $root ) ) );
			}
			if ( ! $inside || ! is_file( (string) $real ) ) {
				continue;
			}
			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			nocache_headers();
			header( 'Content-Type: ' . ( self::FORMATS[ $ext ] ?? 'application/octet-stream' ) );
			header( 'Content-Disposition: ' . ( 'zpl' === $ext ? 'attachment' : 'inline' ) . '; filename="' . basename( $path ) . '"' );
			header( 'Content-Length: ' . (string) filesize( $path ) );
			header( 'X-Content-Type-Options: nosniff' );
			readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			exit;
		}
		wp_die( esc_html__( 'That label file isn’t available any more.', 'zestcart' ), '', array( 'response' => 404 ) );
	}

	// ---- REST ----

	/**
	 * Routes: GET/POST /orders/{id}/shipping-labels, DELETE /orders/{id}/shipping-labels/{label}.
	 */
	public static function register_routes(): void {
		register_rest_route(
			'zestcart/v1',
			'/orders/(?P<id>\d+)/shipping-labels',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => array( Plugin::class, 'can_handle_orders' ),
					'callback'            => static function ( WP_REST_Request $r ) {
						$order = zestcart()->orders->find( (int) $r['id'] );
						if ( ! $order ) {
							return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
						}
						$labels  = zestcart()->shipping_labels;
						$options = $labels->options( $order );
						foreach ( $options as $i => $o ) {
							$options[ $i ]['parcels'] = $labels->parcels( $order, $o['method_id'] );
						}
						return array(
							'options'     => $options,
							'labels'      => $labels->present( (int) $order['id'] ),
							'weight_unit' => (string) zestcart()->settings->get( 'weight_unit' ),
							'dim_unit'    => (string) zestcart()->settings->get( 'dimension_unit' ),
						);
					},
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => array( Plugin::class, 'can_handle_orders' ),
					'callback'            => static function ( WP_REST_Request $r ) {
						$made = zestcart()->shipping_labels->create( (int) $r['id'], (array) $r->get_json_params() );
						if ( is_wp_error( $made ) ) {
							return $made;
						}
						return zestcart()->shipping_labels->present( (int) $r['id'] );
					},
				),
			)
		);
		register_rest_route(
			'zestcart/v1',
			'/orders/(?P<id>\d+)/shipping-labels/(?P<label>[a-z0-9]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'permission_callback' => array( Plugin::class, 'can_handle_orders' ),
				'callback'            => static function ( WP_REST_Request $r ) {
					$done = zestcart()->shipping_labels->void( (int) $r['id'], (string) $r['label'] );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					return zestcart()->shipping_labels->present( (int) $r['id'] );
				},
			)
		);
	}
}
