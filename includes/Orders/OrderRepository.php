<?php
/**
 * Order storage.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

use WP_Error;
use ZestCart\Catalog\Stock;
use ZestCart\Coupons\CouponRepository;
use ZestCart\Customers\CustomerRepository;
use ZestCart\Payments\Gateways;
use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes orders, their items, addresses and notes.
 */
final class OrderRepository {

	private const KEY_META = '_order_key';

	/**
	 * What an order key looks like: a fixed "zc_" marker and 20 random letters and digits. It is
	 * a value format, not a name in any shared namespace; it stays as it is so the links in
	 * emails already sent, and add-ons that check the format, keep working.
	 */
	public const KEY_PATTERN    = 'zc_[A-Za-z0-9]{20}';
	private const RELEASED_META = '_stock_released';
	private const INSTRUCT_META = '_payment_instructions';
	private const TAX_META      = '_tax_lines';
	private const COUPONS_META  = '_coupons';
	private const COUPON_META   = '_coupon';
	private const COUPONS_BACK  = '_coupons_released';

	/**
	 * Customer storage.
	 *
	 * @var CustomerRepository
	 */
	private CustomerRepository $customers;

	/**
	 * Coupons (usage counts).
	 *
	 * @var CouponRepository
	 */
	private CouponRepository $coupons;

	/**
	 * Constructor.
	 *
	 * @param CustomerRepository    $customers Customer storage.
	 * @param CouponRepository|null $coupons   Coupons.
	 */
	public function __construct( CustomerRepository $customers, ?CouponRepository $coupons = null ) {
		$this->customers = $customers;
		$this->coupons   = $coupons ?? new CouponRepository();
	}

	/**
	 * A new, random order key.
	 */
	public static function new_key(): string {
		return 'zc_' . wp_generate_password( 20, false );
	}

	/**
	 * Whether a string has the shape of an order key (see KEY_PATTERN).
	 *
	 * @param string $key Candidate.
	 */
	public static function is_key( string $key ): bool {
		return (bool) preg_match( '/^' . self::KEY_PATTERN . '$/', $key );
	}

	/**
	 * Prefixed table name.
	 *
	 * @param string $name Name without the prefixes, such as "orders".
	 */
	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_' . $name;
	}

	/**
	 * Creates a pending order and takes its stock, all or nothing.
	 *
	 * @param array<string, mixed>                 $order Header: customer_id, email, currency, totals, payment_method, shipping_method,
	 *                                                    customer_note, ip_address, user_agent, created_via.
	 * @param array<int, array<string, mixed>>     $lines   Cart lines.
	 * @param array<string, array<string, string>> $addresses billing / shipping.
	 * @return array<string, mixed>|WP_Error The created order.
	 */
	public function create( array $order, array $lines, array $addresses ) {
		global $wpdb;
		$now = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' );

		// The rate the shopper saw, so totals can be reported in the store currency later.
		$rate = (float) ( $order['exchange_rate'] ?? \ZestCart\Support\Currencies::rate( (string) $order['currency'] ) );
		$ok   = false !== $wpdb->insert(
			self::table( 'orders' ),
			array(
				'number'             => 'tmp-' . wp_generate_password( 12, false ),
				'status'             => 'pending',
				'customer_id'        => $order['customer_id'],
				'email'              => $order['email'],
				'currency'           => $order['currency'],
				'exchange_rate'      => $rate > 0 ? $rate : 1.0,
				'subtotal'           => $order['totals']['subtotal'],
				'discount_total'     => $order['totals']['discount'],
				'shipping_total'     => $order['totals']['shipping'],
				'tax_total'          => $order['totals']['tax'],
				'total'              => $order['totals']['total'],
				'prices_include_tax' => (int) zestcart()->settings->get( 'prices_include_tax' ),
				'payment_method'     => $order['payment_method'],
				'shipping_method'    => $order['shipping_method'] ?? '',
				'customer_note'      => $order['customer_note'] ?? '',
				'ip_address'         => $order['ip_address'] ?? '',
				'user_agent'         => mb_substr( (string) ( $order['user_agent'] ?? '' ), 0, 255 ),
				'created_via'        => $order['created_via'] ?? 'checkout',
				'created_at'         => $now,
				'updated_at'         => $now,
			)
		);
		$id   = (int) $wpdb->insert_id;

		if ( $ok ) {
			/**
			 * Filters the human-facing order number. Default: 1000 + ID.
			 *
			 * @param string $number Order number.
			 * @param int    $id     Order ID.
			 */
			$number = (string) apply_filters( 'zestcart_order_number', (string) ( 1000 + $id ), $id );
			$ok     = false !== $wpdb->update( self::table( 'orders' ), array( 'number' => $number ), array( 'id' => $id ) );
		}

		// Take one use of each coupon. The row lock holds until COMMIT, so two orders can't both take the last use.
		$used_up = null;
		foreach ( (array) ( $order['coupons'] ?? array() ) as $coupon ) {
			if ( ! $ok ) {
				break;
			}
			if ( ! $this->coupons->reserve( (int) $coupon['id'] ) ) {
				$used_up = (string) $coupon['code'];
				$ok      = false;
				break;
			}
			$ok = false !== $wpdb->insert(
				self::table( 'order_meta' ),
				array(
					'object_id'  => $id,
					'meta_key'   => self::COUPON_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => (string) $coupon['code'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		}
		if ( $ok && ! empty( $order['coupons'] ) ) {
			$ok = false !== $wpdb->insert(
				self::table( 'order_meta' ),
				array(
					'object_id'  => $id,
					'meta_key'   => self::COUPONS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => wp_json_encode( array_values( $order['coupons'] ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		}

		$short = null;
		Stock::context( 'order', $id );
		foreach ( $lines as $line ) {
			if ( ! $ok ) {
				break;
			}
			if ( ! Stock::reduce( (int) $line['product_id'], $line['variant_id'] ? (int) $line['variant_id'] : null, (int) $line['quantity'] ) ) {
				$short = $line;
				$ok    = false;
				break;
			}
			$ok = false !== $wpdb->insert(
				self::table( 'order_items' ),
				array(
					'order_id'       => $id,
					'type'           => 'product',
					'product_id'     => $line['product_id'],
					'variant_id'     => $line['variant_id'],
					'name'           => $line['name'],
					'sku'            => $line['sku'],
					'quantity'       => $line['quantity'],
					'unit_price'     => $line['unit_price'],
					'unit_cost'      => array_key_exists( 'unit_cost', $line ) ? ( null === $line['unit_cost'] ? null : (int) $line['unit_cost'] ) : ( $line['product_id'] ? zestcart()->products->unit_cost( (int) $line['product_id'], $line['variant_id'] ? (int) $line['variant_id'] : null ) : null ),
					'subtotal'       => $line['line_total'],
					'discount_total' => (int) ( $line['discount'] ?? 0 ),
					'tax_total'      => (int) ( $line['tax'] ?? 0 ),
					'total'          => $line['line_total'] - (int) ( $line['discount'] ?? 0 ),
					'meta'           => wp_json_encode(
						array(
							'variant_label' => $line['variant_label'],
							'image'         => $line['image'],
						) + ( empty( $line['data'] ) ? array() : array( 'data' => (array) $line['data'] ) ) // Add-on data from the cart line, kept for the add-on.
					),
				)
			);
		}

		foreach ( $addresses as $type => $address ) {
			if ( ! $ok ) {
				break;
			}
			$ok = false !== $wpdb->insert(
				self::table( 'order_addresses' ),
				array_merge(
					$address,
					array(
						'order_id' => $id,
						'type'     => $type,
					)
				)
			);
		}

		if ( $ok && ! empty( $order['fields'] ) ) {
			$ok = false !== $wpdb->insert(
				self::table( 'order_meta' ),
				array(
					'object_id'  => $id,
					'meta_key'   => CheckoutFields::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => wp_json_encode( array_values( $order['fields'] ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		}
		if ( $ok && ! empty( $order['tax_lines'] ) ) {
			$ok = false !== $wpdb->insert(
				self::table( 'order_meta' ),
				array(
					'object_id'  => $id,
					'meta_key'   => self::TAX_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => wp_json_encode( $order['tax_lines'] ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		}
		if ( $ok ) {
			$ok = false !== $wpdb->insert(
				self::table( 'order_meta' ),
				array(
					'object_id'  => $id,
					'meta_key'   => self::KEY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => self::new_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		}

		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			Stock::discard_events();
			if ( null !== $used_up ) {
				/* translators: %s: coupon code. */
				return new WP_Error( 'zestcart_coupon_used_up', sprintf( __( 'Sorry, coupon %s has just been used up. Remove it to continue.', 'zestcart' ), $used_up ), array( 'status' => 409 ) );
			}
			if ( $short ) {
				$name = $short['name'] . ( $short['variant_label'] ? ' – ' . $short['variant_label'] : '' );
				/* translators: %s: product name. */
				return new WP_Error( 'zestcart_insufficient_stock', sprintf( __( 'Sorry, %s just sold out. Please review your cart.', 'zestcart' ), $name ), array( 'status' => 409 ) );
			}
			return new WP_Error( 'zestcart_db_error', __( 'We couldn’t place your order. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
		Stock::flush_events();

		$this->add_note( $id, __( 'Order placed.', 'zestcart' ) );
		if ( $order['customer_id'] ) {
			$this->customers->refresh_stats( (int) $order['customer_id'] );
		}

		/**
		 * Fires after an order is created (still pending payment).
		 *
		 * @param int $id Order ID.
		 */
		do_action( 'zestcart_order_created', $id );

		return (array) $this->find( $id );
	}

	/**
	 * Saves an order from another system exactly as it was: its number, status, dates, totals,
	 * items, addresses and notes. Unlike create(), it takes no stock, uses no coupons and sends
	 * no emails, so past orders can be brought in safely.
	 *
	 * @param array<string, mixed>                 $order     number, status, customer_id, email, currency, totals
	 *                                                        (subtotal, discount, shipping, tax, total, refunded),
	 *                                                        prices_include_tax, payment_method, payment_reference,
	 *                                                        shipping_method, customer_note, ip_address, user_agent,
	 *                                                        created_at, paid_at, completed_at, order_key, coupons, tax_lines.
	 * @param array<int, array<string, mixed>>     $items     type ('product' or 'fee'), product_id, variant_id, name, variant_label,
	 *                                                        sku, quantity, unit_price, subtotal, discount, tax, total.
	 * @param array<string, array<string, string>> $addresses billing / shipping.
	 * @param array<int, array<string, mixed>>     $notes     content, customer (bool), created_at.
	 * @return int|WP_Error Order ID.
	 */
	public function import( array $order, array $items, array $addresses, array $notes = array() ) {
		global $wpdb;
		$now    = current_time( 'mysql', true );
		$status = in_array( $order['status'] ?? '', array_keys( OrderStatus::labels() ), true ) ? $order['status'] : 'on-hold';
		$number = mb_substr( (string) ( $order['number'] ?? '' ), 0, 40 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$wpdb->query( 'START TRANSACTION' );
		$ok = false !== $wpdb->insert(
			self::table( 'orders' ),
			array(
				'number'             => 'tmp-' . wp_generate_password( 12, false ),
				'status'             => $status,
				'customer_id'        => is_numeric( $order['customer_id'] ?? null ) ? (int) $order['customer_id'] : null,
				'email'              => strtolower( (string) ( $order['email'] ?? '' ) ),
				'currency'           => (string) $order['currency'],
				'exchange_rate'      => (float) ( $order['exchange_rate'] ?? 1 ) > 0 ? (float) ( $order['exchange_rate'] ?? 1 ) : 1.0,
				'subtotal'           => (int) $order['totals']['subtotal'],
				'discount_total'     => (int) $order['totals']['discount'],
				'shipping_total'     => (int) $order['totals']['shipping'],
				'tax_total'          => (int) $order['totals']['tax'],
				'total'              => (int) $order['totals']['total'],
				'refunded_total'     => (int) ( $order['totals']['refunded'] ?? 0 ),
				'prices_include_tax' => (int) ! empty( $order['prices_include_tax'] ),
				'payment_method'     => mb_substr( (string) ( $order['payment_method'] ?? '' ), 0, 50 ),
				'payment_reference'  => mb_substr( (string) ( $order['payment_reference'] ?? '' ), 0, 190 ),
				'shipping_method'    => mb_substr( (string) ( $order['shipping_method'] ?? '' ), 0, 100 ),
				'customer_note'      => (string) ( $order['customer_note'] ?? '' ),
				'ip_address'         => mb_substr( (string) ( $order['ip_address'] ?? '' ), 0, 45 ),
				'user_agent'         => mb_substr( (string) ( $order['user_agent'] ?? '' ), 0, 255 ),
				'created_via'        => 'import',
				'created_at'         => (string) ( $order['created_at'] ?? $now ),
				'updated_at'         => $now,
				'paid_at'            => $order['paid_at'] ?? null,
				'completed_at'       => $order['completed_at'] ?? null,
			)
		);
		$id = (int) $wpdb->insert_id;

		// Keep the old number unless a ZestCart order already has it.
		if ( $ok ) {
			$taken  = '' === $number || (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . self::table( 'orders' ) . ' WHERE number = %s', $number ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$number = $taken ? (string) apply_filters( 'zestcart_order_number', (string) ( 1000 + $id ), $id ) : $number;
			$ok     = false !== $wpdb->update( self::table( 'orders' ), array( 'number' => $number ), array( 'id' => $id ) );
		}
		foreach ( $items as $item ) {
			if ( ! $ok ) {
				break;
			}
			$ok = false !== $wpdb->insert(
				self::table( 'order_items' ),
				array(
					'order_id'       => $id,
					'type'           => 'fee' === ( $item['type'] ?? '' ) ? 'fee' : 'product',
					'product_id'     => is_numeric( $item['product_id'] ?? null ) ? (int) $item['product_id'] : null,
					'variant_id'     => is_numeric( $item['variant_id'] ?? null ) ? (int) $item['variant_id'] : null,
					'name'           => mb_substr( (string) $item['name'], 0, 255 ),
					'sku'            => '' !== (string) ( $item['sku'] ?? '' ) ? (string) $item['sku'] : null,
					'quantity'       => (int) $item['quantity'],
					'unit_price'     => (int) $item['unit_price'],
					'unit_cost'      => is_numeric( $item['unit_cost'] ?? null ) ? (int) $item['unit_cost'] : null,
					'subtotal'       => (int) $item['subtotal'],
					'discount_total' => (int) ( $item['discount'] ?? 0 ),
					'tax_total'      => (int) ( $item['tax'] ?? 0 ),
					'total'          => (int) $item['total'],
					'meta'           => wp_json_encode(
						array(
							'variant_label' => (string) ( $item['variant_label'] ?? '' ),
							'image'         => $item['image'] ?? null,
						)
					),
				)
			);
		}
		foreach ( $addresses as $type => $address ) {
			if ( ! $ok || ! in_array( $type, array( 'billing', 'shipping' ), true ) ) {
				continue;
			}
			$ok = false !== $wpdb->insert( self::table( 'order_addresses' ), array_merge( array_intersect_key( $address, array_flip( array( 'first_name', 'last_name', 'company', 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'phone', 'email' ) ) ), array( 'order_id' => $id, 'type' => $type ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		$meta = array(
			self::KEY_META => '' !== (string) ( $order['order_key'] ?? '' ) ? (string) $order['order_key'] : self::new_key(),
		);
		if ( ! empty( $order['coupons'] ) ) {
			$meta[ self::COUPONS_META ] = wp_json_encode( array_values( $order['coupons'] ) );
		}
		if ( ! empty( $order['tax_lines'] ) ) {
			$meta[ self::TAX_META ] = wp_json_encode( array_values( $order['tax_lines'] ) );
		}
		foreach ( $meta as $key => $value ) {
			if ( $ok ) {
				$ok = false !== $wpdb->insert(
					self::table( 'order_meta' ),
					array(
						'object_id'  => $id,
						'meta_key'   => $key,
						'meta_value' => $value,
					)
				);
			}
		}
		foreach ( $notes as $note ) {
			if ( $ok ) {
				$ok = false !== $wpdb->insert(
					self::table( 'order_notes' ),
					array(
						'order_id'         => $id,
						'author_id'        => null,
						'is_customer_note' => (int) ! empty( $note['customer'] ),
						'content'          => (string) $note['content'],
						'created_at'       => (string) ( $note['created_at'] ?? $now ),
					)
				);
			}
		}
		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'zestcart_db_error', __( 'The order could not be saved.', 'zestcart' ), array( 'status' => 500 ) );
		}
		$wpdb->query( 'COMMIT' );
		// phpcs:enable

		/**
		 * Fires after an order is imported from another system (no stock taken, no emails sent).
		 *
		 * @param int   $id    Order ID.
		 * @param array $order The header it was made from.
		 */
		do_action( 'zestcart_order_imported', $id, $order );
		return $id;
	}

	/**
	 * One order with items, addresses and notes.
	 *
	 * @param int $id Order ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$orders = self::table( 'orders' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$orders} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$items_table = self::table( 'order_items' );
		$items       = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$items_table} WHERE order_id = %d ORDER BY id", $id ), ARRAY_A );
		$addr_table  = self::table( 'order_addresses' );
		$addresses   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$addr_table} WHERE order_id = %d", $id ), ARRAY_A );
		$notes_table = self::table( 'order_notes' );
		$notes       = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$notes_table} WHERE order_id = %d ORDER BY created_at DESC, id DESC", $id ), ARRAY_A );
		// phpcs:enable

		$order          = $this->hydrate( $row );
		$order['items'] = array_map(
			static function ( array $i ): array {
				$meta = json_decode( (string) $i['meta'], true );
				$item = array(
					'id'            => (int) $i['id'],
					'product_id'    => null === $i['product_id'] ? null : (int) $i['product_id'],
					'variant_id'    => null === $i['variant_id'] ? null : (int) $i['variant_id'],
					'name'          => $i['name'],
					'variant_label' => $meta['variant_label'] ?? '',
					'image'         => $meta['image'] ?? null,
					'sku'           => $i['sku'],
					'quantity'      => (int) $i['quantity'],
					'unit_price'    => (int) $i['unit_price'],
					'unit_cost'     => null === ( $i['unit_cost'] ?? null ) ? null : (int) $i['unit_cost'],
					'subtotal'      => (int) $i['subtotal'],
					'discount'      => (int) $i['discount_total'],
					'total'         => (int) $i['total'],
				);
				if ( ! empty( $meta['data'] ) && is_array( $meta['data'] ) ) {
					$item['data'] = $meta['data']; // Add-on data from the cart line.
				}
				return $item;
			},
			$items ?: array() // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		);

		$order['billing']  = null;
		$order['shipping'] = null;
		foreach ( $addresses ?: array() as $a ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$type = $a['type'];
			unset( $a['id'], $a['order_id'], $a['type'] );
			$order[ $type ] = $a;
		}

		$order['notes'] = array_map(
			static function ( array $n ): array {
				$author = $n['author_id'] ? get_userdata( (int) $n['author_id'] ) : false;
				return array(
					'id'               => (int) $n['id'],
					'content'          => $n['content'],
					'is_customer_note' => (bool) $n['is_customer_note'],
					'author'           => $author ? $author->display_name : null,
					'created_at'       => \ZestCart\Support\Time::iso( $n['created_at'] ),
				);
			},
			$notes ?: array() // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		);

		$order['order_key']            = (string) $this->get_meta( $id, self::KEY_META );
		$order['payment_instructions'] = (string) $this->get_meta( $id, self::INSTRUCT_META );
		$tax_lines                     = json_decode( (string) $this->get_meta( $id, self::TAX_META ), true );
		$order['tax_lines']            = is_array( $tax_lines ) ? $tax_lines : array();
		$coupons                       = json_decode( (string) $this->get_meta( $id, self::COUPONS_META ), true );
		$order['coupons']              = is_array( $coupons ) ? $coupons : array();
		$automatic                     = json_decode( (string) $this->get_meta( $id, 'automatic_discounts' ), true );
		$order['automatic_discounts']  = is_array( $automatic ) ? $automatic : array();
		$fields                        = json_decode( (string) $this->get_meta( $id, CheckoutFields::META ), true );
		$order['fields']               = is_array( $fields ) ? $fields : array();
		return $order;
	}

	/**
	 * Names of what discounted an order: coupon codes, then automatic discounts.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return string[]
	 */
	public static function discount_names( array $order ): array {
		return array_values(
			array_unique(
				array_merge(
					array_map( 'strval', array_column( (array) ( $order['coupons'] ?? array() ), 'code' ) ),
					array_map( 'strval', array_column( (array) ( $order['automatic_discounts'] ?? array() ), 'label' ) )
				)
			)
		);
	}

	/**
	 * Records the payment method chosen when paying for an existing order.
	 *
	 * @param int    $id     Order ID.
	 * @param string $method Gateway ID.
	 */
	public function set_payment_method( int $id, string $method ): void {
		global $wpdb;
		$wpdb->update( self::table( 'orders' ), array( 'payment_method' => $method ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Finds an order by its customer-facing number (e.g. from a payment provider webhook).
	 *
	 * @param string $number Order number.
	 * @return array<string, mixed>|null
	 */
	public function find_by_number( string $number ): ?array {
		global $wpdb;
		$table = self::table( 'orders' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE number = %s", $number ) );
		return $id ? $this->find( $id ) : null;
	}

	/**
	 * Finds an order by its secret key (shopper confirmation links).
	 *
	 * @param string $key Order key.
	 * @return array<string, mixed>|null
	 */
	public function find_by_key( string $key ): ?array {
		global $wpdb;
		$table = self::table( 'order_meta' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT object_id FROM {$table} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::KEY_META, $key ) );
		return $id ? $this->find( $id ) : null;
	}

	/**
	 * Paged list for the admin.
	 *
	 * @param array<string, mixed> $args status ('any'), search, customer_id, page, per_page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, counts: array<string, int>}
	 */
	public function list( array $args ): array {
		global $wpdb;
		$orders = self::table( 'orders' );
		$addr   = self::table( 'order_addresses' );
		$items  = self::table( 'order_items' );

		$where  = array( '1=1' );
		$params = array();
		$status = (string) ( $args['status'] ?? 'any' );
		if ( isset( OrderStatus::labels()[ $status ] ) ) {
			$where[]  = 'o.status = %s';
			$params[] = $status;
		}
		if ( ! empty( $args['customer_id'] ) ) {
			$where[]  = 'o.customer_id = %d';
			$params[] = (int) $args['customer_id'];
		}
		// Orders with an order label (by slug).
		$label = sanitize_key( (string) ( $args['label'] ?? '' ) );
		if ( '' !== $label ) {
			$where[]  = "EXISTS (SELECT 1 FROM {$wpdb->prefix}zestcart_order_meta lm WHERE lm.object_id = o.id AND lm.meta_key = 'labels' AND lm.meta_value LIKE %s)";
			$params[] = '%' . $wpdb->esc_like( '"' . $label . '"' ) . '%';
		}
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( ltrim( $search, '#' ) ) . '%';
			$where[]  = "(o.number LIKE %s OR o.email LIKE %s OR CONCAT(b.first_name, ' ', b.last_name) LIKE %s)";
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$where_sql = implode( ' AND ', $where );
		$per_page  = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset    = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;

		$from = "{$orders} o LEFT JOIN {$addr} b ON b.order_id = o.id AND b.type = 'billing'";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- WHERE built above from fixed fragments; values prepared.
		$rows       = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.*, b.first_name, b.last_name,
					( SELECT SUM(quantity) FROM {$items} i WHERE i.order_id = o.id AND i.type = 'product' ) AS item_count
				 FROM {$from} WHERE {$where_sql} ORDER BY o.created_at DESC, o.id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);
		$total      = (int) ( $params
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$from} WHERE {$where_sql}", $params ) )
			: $wpdb->get_var( "SELECT COUNT(*) FROM {$orders}" ) );
		$count_rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$orders} GROUP BY status", ARRAY_A );
		// phpcs:enable

		$counts = array_fill_keys( array_keys( OrderStatus::labels() ), 0 );
		foreach ( $count_rows ?: array() as $c ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$counts[ $c['status'] ] = (int) $c['n'];
		}
		$counts['any'] = array_sum( $counts );

		$list = array();
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$item               = $this->hydrate( $row );
			$item['customer']   = trim( $row['first_name'] . ' ' . $row['last_name'] );
			$item['item_count'] = (int) $row['item_count'];
			$list[]             = $item;
		}
		return array(
			'items'  => $list,
			'total'  => $total,
			'counts' => $counts,
		);
	}

	/**
	 * Moves an order to a new status, handling stock, timestamps and notes.
	 *
	 * Two requests changing the same order at once (a payment webhook and the shopper's return from
	 * the payment page, often milliseconds apart) can't both do it: the change is written only if the
	 * order still has the status this request read, and the request that loses does nothing more (no
	 * second stock movement, email, webhook or download grant).
	 *
	 * @param int                  $id     Order ID.
	 * @param string               $status Target status.
	 * @param string               $note   Optional note explaining the change.
	 * @param array<string, mixed> $extra  More order columns to save with the change, only if it happens.
	 * @return true|WP_Error
	 */
	public function set_status( int $id, string $status, string $note = '', array $extra = array() ) {
		global $wpdb;
		$order = $this->find( $id );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$from = $order['status'];
		if ( $from === $status ) {
			return true;
		}
		if ( ! OrderStatus::can( $from, $status ) ) {
			$labels = OrderStatus::labels();
			return new WP_Error(
				'zestcart_bad_transition',
				/* translators: 1: current status, 2: target status. */
				sprintf( __( 'A %1$s order can’t be changed to %2$s.', 'zestcart' ), $labels[ $from ], $labels[ $status ] ?? $status ),
				array( 'status' => 409 )
			);
		}

		$table   = self::table( 'orders' );
		$claimed = false;

		// A failed order retried as pending takes its stock again, all or nothing, before anything changes.
		if ( 'pending' === $status && $this->get_meta( $id, self::RELEASED_META ) ) {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// Claim the change first, inside the transaction, so a request racing this one can't take the stock too.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$claimed = 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status = %s', $table, $status, current_time( 'mysql', true ), $id, $from ) );
			if ( ! $claimed ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return true; // Another request changed this order first.
			}
			Stock::context( 'order', $id );
			foreach ( $order['items'] as $item ) {
				if ( $item['product_id'] && ! Stock::reduce( $item['product_id'], $item['variant_id'], $item['quantity'] ) ) {
					$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					Stock::discard_events();
					return new WP_Error( 'zestcart_insufficient_stock', __( 'Not enough stock to reopen this order.', 'zestcart' ), array( 'status' => 409 ) );
				}
			}
			if ( $this->get_meta( $id, self::COUPONS_BACK ) ) {
				foreach ( $order['coupons'] as $coupon ) {
					if ( ! $this->coupons->reserve( (int) $coupon['id'] ) ) {
						$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						Stock::discard_events();
						/* translators: %s: coupon code. */
						return new WP_Error( 'zestcart_coupon_used_up', sprintf( __( 'Coupon %s has no uses left, so this order can’t be reopened.', 'zestcart' ), $coupon['code'] ), array( 'status' => 409 ) );
					}
				}
			}
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Stock::flush_events();
			$this->set_meta( $id, self::RELEASED_META, '' );
			$this->set_meta( $id, self::COUPONS_BACK, '' );
		}

		$now  = current_time( 'mysql', true );
		$data = array(
			'status'     => $status,
			'updated_at' => $now,
		);
		// Paid when it reaches processing (except cash on delivery, paid on completion, unless
		// there's nothing to pay: a free order with "cash on delivery" still ticked).
		if ( null === $order['paid_at'] && ( 'completed' === $status || ( 'processing' === $status && ( 'cod' !== $order['payment_method'] || 0 === (int) $order['total'] ) ) ) ) {
			$data['paid_at'] = $now;
		}
		if ( 'completed' === $status ) {
			$data['completed_at'] = $now;
		}
		if ( 'refunded' === $status ) {
			$data['refunded_total'] = $order['total'];
		}
		$data  = array_merge( $extra, $data );
		$where = array( 'id' => $id );
		if ( ! $claimed ) {
			$where['status'] = $from; // Only if no other request changed it since it was read.
		}
		$changed = $wpdb->update( $table, $data, $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $changed ) {
			return new WP_Error( 'zestcart_db_error', __( 'The order couldn’t be updated. Try again.', 'zestcart' ), array( 'status' => 500 ) );
		}
		if ( ! $claimed && 1 !== (int) $changed ) {
			return true; // Another request changed this order first; it handles stock, emails and hooks.
		}

		// Hand stock back once.
		if ( in_array( $status, OrderStatus::releases_stock(), true ) && ! $this->get_meta( $id, self::RELEASED_META ) ) {
			Stock::context( 'returned', $id, $status );
			foreach ( $order['items'] as $item ) {
				if ( $item['product_id'] ) {
					Stock::restore( $item['product_id'], $item['variant_id'], $item['quantity'] );
				}
			}
			$this->set_meta( $id, self::RELEASED_META, '1' );
		}
		// …and coupon uses, once.
		if ( $order['coupons'] && in_array( $status, OrderStatus::releases_stock(), true ) && ! $this->get_meta( $id, self::COUPONS_BACK ) ) {
			foreach ( $order['coupons'] as $coupon ) {
				$this->coupons->release( (int) $coupon['id'] );
			}
			$this->set_meta( $id, self::COUPONS_BACK, '1' );
		}

		$labels = OrderStatus::labels();
		/* translators: 1: old status, 2: new status. */
		$text = sprintf( __( 'Status changed from %1$s to %2$s.', 'zestcart' ), $labels[ $from ], $labels[ $status ] );
		$this->add_note( $id, trim( $text . ' ' . $note ), false, get_current_user_id() ? get_current_user_id() : null );

		if ( $order['customer_id'] ) {
			$this->customers->refresh_stats( (int) $order['customer_id'] );
		}

		/**
		 * Fires after an order changes status.
		 *
		 * @param int    $id     Order ID.
		 * @param string $from   Old status.
		 * @param string $status New status.
		 */
		do_action( 'zestcart_order_status_changed', $id, $from, $status );

		/**
		 * Fires when an order reaches a specific status, e.g. `zestcart_order_status_completed`.
		 *
		 * @param int    $id   Order ID.
		 * @param string $from Old status.
		 */
		do_action( "zestcart_order_status_{$status}", $id, $from );

		if ( isset( $data['paid_at'] ) ) {
			/**
			 * Fires once, when an order is first marked as paid (by a gateway or by hand).
			 *
			 * @param int $id Order ID.
			 */
			do_action( 'zestcart_order_paid', $id );
		}
		return true;
	}

	/**
	 * Gateways call this when the provider confirms payment (in process() or a webhook).
	 * Safe to call twice: an order that's already paid is left alone.
	 *
	 * @param int    $id        Order ID.
	 * @param string $reference Provider's payment ID.
	 * @return true|WP_Error
	 */
	public function payment_complete( int $id, string $reference = '' ) {
		global $wpdb;
		$order = $this->find( $id );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		// Saved with the change to paid, so only the request that marks the order paid writes it: a
		// second confirmation arriving at the same time can't overwrite the reference refunds use.
		$extra = '' !== $reference ? array( 'payment_reference' => mb_substr( sanitize_text_field( $reference ), 0, 190 ) ) : array();
		if ( 'cancelled' === $order['status'] && null === $order['paid_at'] && '' === (string) $this->get_meta( $id, '_late_payment' ) ) {
			// The shopper paid after we gave up on the order (e.g. it was released after the hold time).
			// Don't silently reopen it (the stock may be gone); flag it loudly so the owner refunds or ships.
			if ( $extra && '' === (string) $order['payment_reference'] ) {
				$wpdb->update( self::table( 'orders' ), $extra, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the refund needs it.
			}
			$this->set_meta( $id, '_late_payment', '' !== $reference ? $reference : '1' );
			/* translators: %s: provider payment ID. */
			$this->add_note( $id, sprintf( __( '⚠ Payment received after this order was cancelled (reference %s). Refund the customer, or reopen and fulfil the order.', 'zestcart' ), '' !== $reference ? $reference : '—' ) );

			/**
			 * Fires when a payment arrives for an order that was already cancelled.
			 *
			 * @param int    $id        Order ID.
			 * @param string $reference Provider payment ID.
			 */
			do_action( 'zestcart_order_paid_after_cancel', $id, $reference );
			return true;
		}
		if ( null !== $order['paid_at'] || ! in_array( $order['status'], array( 'pending', 'on-hold', 'failed' ), true ) ) {
			return true; // Already paid, or moved on: leave it alone.
		}
		if ( 'failed' === $order['status'] ) {
			$reopened = $this->set_status( $id, 'pending' );
			if ( is_wp_error( $reopened ) ) {
				return $reopened;
			}
		}
		/* translators: %s: provider payment ID. */
		$note = '' !== $reference ? sprintf( __( 'Payment reference: %s.', 'zestcart' ), $reference ) : '';
		return $this->set_status( $id, 'processing', $note, $extra );
	}

	/**
	 * Refunds part or all of a paid order, through the gateway when it can.
	 * A full refund moves the order to Refunded and puts the stock back.
	 *
	 * @param int      $id          Order ID.
	 * @param int      $amount      Minor units.
	 * @param string   $reason      Why.
	 * @param bool     $via_gateway Send the money back through the payment provider.
	 * @param Gateways $gateways    Gateway registry.
	 * @return true|WP_Error
	 */
	public function refund( int $id, int $amount, string $reason, bool $via_gateway, Gateways $gateways ) {
		global $wpdb;
		$order = $this->find( $id );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'Order not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		if ( null === $order['paid_at'] || ! in_array( $order['status'], array( 'processing', 'completed' ), true ) ) {
			return new WP_Error( 'zestcart_not_refundable', __( 'Only paid orders can be refunded.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$remaining = $order['total'] - $order['refunded_total'];
		if ( $amount < 1 || $amount > $remaining ) {
			/* translators: %s: refundable amount. */
			return new WP_Error( 'zestcart_bad_refund_amount', sprintf( __( 'Refund between 0.01 and %s.', 'zestcart' ), Money::format( $remaining, $order['currency'] ) ), array( 'status' => 422 ) );
		}

		$gateway = $gateways->get( (string) $order['payment_method'] );
		$how     = __( 'manually', 'zestcart' );
		if ( $via_gateway ) {
			if ( ! $gateway || ! in_array( 'refunds', $gateway->supports(), true ) ) {
				return new WP_Error( 'zestcart_refunds_unsupported', __( 'This payment method can’t refund automatically. Refund the customer yourself, then record it manually.', 'zestcart' ), array( 'status' => 409 ) );
			}
			$result = $gateway->process_refund( $order, $amount, $reason );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			/* translators: %s: payment method name. */
			$how = sprintf( __( 'through %s', 'zestcart' ), $gateway->title() );
		}

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'orders' ) . ' SET refunded_total = refunded_total + %d, updated_at = %s WHERE id = %d', $amount, current_time( 'mysql', true ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		/* translators: 1: amount, 2: how, 3: reason. */
		$note = sprintf( __( 'Refunded %1$s %2$s.', 'zestcart' ), Money::format( $amount, $order['currency'] ), $how );
		$this->add_note( $id, trim( $note . ( '' !== $reason ? ' ' . sprintf( /* translators: %s: reason. */ __( 'Reason: %s', 'zestcart' ), $reason ) : '' ) ), false, get_current_user_id() ? get_current_user_id() : null );

		if ( $amount === $remaining ) {
			$this->set_status( $id, 'refunded' );
		} elseif ( $order['customer_id'] ) {
			$this->customers->refresh_stats( (int) $order['customer_id'] );
		}

		/**
		 * Fires after a refund is recorded.
		 *
		 * @param int    $id     Order ID.
		 * @param int    $amount Minor units refunded.
		 * @param string $reason Reason.
		 */
		do_action( 'zestcart_order_refunded', $id, $amount, $reason );
		return true;
	}

	/**
	 * Adds a note to the order timeline.
	 *
	 * @param int      $id          Order ID.
	 * @param string   $content     Note text.
	 * @param bool     $to_customer Whether the customer can see it.
	 * @param int|null $author_id   User who wrote it (null = system).
	 */
	public function add_note( int $id, string $content, bool $to_customer = false, ?int $author_id = null ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table( 'order_notes' ),
			array(
				'order_id'         => $id,
				'author_id'        => $author_id,
				'is_customer_note' => (int) $to_customer,
				'content'          => $content,
				'created_at'       => current_time( 'mysql', true ),
			)
		);
		$note_id = (int) $wpdb->insert_id;

		/**
		 * Fires after a note is added (e.g. to email notes sent to the customer).
		 *
		 * @param int    $id          Order ID.
		 * @param int    $note_id     Note ID.
		 * @param string $content     Note text.
		 * @param bool   $to_customer Whether the customer can see it.
		 */
		do_action( 'zestcart_order_note_added', $id, $note_id, $content, $to_customer );
		return $note_id;
	}

	/**
	 * Reads an order meta value (for gateways and add-ons). Keys starting with "_" are reserved for ZestCart.
	 *
	 * @param int    $id  Order ID.
	 * @param string $key Meta key.
	 */
	public function meta( int $id, string $key ): ?string {
		return $this->get_meta( $id, $key );
	}

	/**
	 * Writes an order meta value.
	 *
	 * @param int    $id    Order ID.
	 * @param string $key   Meta key.
	 * @param string $value Value.
	 */
	public function update_meta( int $id, string $key, string $value ): void {
		$this->set_meta( $id, $key, $value );
	}

	/**
	 * Stores the payment instructions shown to the shopper.
	 *
	 * @param int    $id   Order ID.
	 * @param string $text Instructions.
	 */
	public function set_payment_instructions( int $id, string $text ): void {
		$this->set_meta( $id, self::INSTRUCT_META, $text );
	}

	/**
	 * Casts an orders row.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		$int = static fn( $v ) => null === $v ? null : (int) $v;
		$dt  = static fn( $v ) => $v ? \ZestCart\Support\Time::iso( (string) $v ) : null;
		return array(
			'id'                => (int) $row['id'],
			'number'            => $row['number'],
			'status'            => $row['status'],
			'customer_id'       => $int( $row['customer_id'] ),
			'email'             => $row['email'],
			'currency'          => $row['currency'],
			'subtotal'          => (int) $row['subtotal'],
			'discount_total'    => (int) $row['discount_total'],
			'shipping_total'    => (int) $row['shipping_total'],
			'tax_total'         => (int) $row['tax_total'],
			'total'             => (int) $row['total'],
			'refunded_total'    => (int) $row['refunded_total'],
			'exchange_rate'     => (float) ( $row['exchange_rate'] ?? 1 ),
			'base_total'        => \ZestCart\Support\Currencies::order_to_base( (int) $row['total'], (string) $row['currency'], (float) ( $row['exchange_rate'] ?? 1 ) ),
			'payment_method'    => $row['payment_method'],
			'payment_reference' => $row['payment_reference'],
			'shipping_method'   => $row['shipping_method'],
			'customer_note'     => (string) $row['customer_note'],
			'created_via'       => $row['created_via'],
			'created_at'        => $dt( $row['created_at'] ),
			'updated_at'        => $dt( $row['updated_at'] ),
			'paid_at'           => $dt( $row['paid_at'] ),
			'completed_at'      => $dt( $row['completed_at'] ),
		);
	}

	/**
	 * Reads one meta value.
	 *
	 * @param int    $id  Order ID.
	 * @param string $key Meta key.
	 */
	private function get_meta( int $id, string $key ): ?string {
		global $wpdb;
		$table = self::table( 'order_meta' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE object_id = %d AND meta_key = %s LIMIT 1", $id, $key ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Writes one meta value.
	 *
	 * @param int    $id    Order ID.
	 * @param string $key   Meta key.
	 * @param string $value Value.
	 */
	private function set_meta( int $id, string $key, string $value ): void {
		global $wpdb;
		$table = self::table( 'order_meta' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$wpdb->delete(
			$table,
			array(
				'object_id' => $id,
				'meta_key'  => $key,
			)
		);
		$wpdb->insert(
			$table,
			array(
				'object_id'  => $id,
				'meta_key'   => $key,
				'meta_value' => $value,
			)
		);
		// phpcs:enable
	}
}
