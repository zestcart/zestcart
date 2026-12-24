<?php
/**
 * Personal data requests: WordPress's Tools → Export / Erase Personal Data.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Customers;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a shopper's customer record, orders, subscriptions and saved carts. Erasing removes
 * saved carts at once; orders and the customer record are kept for tax records unless
 * Settings → General → "Remove personal data from orders" is on. Then finished orders keep
 * their totals, country and region but lose names, addresses, phone, email, note and IP.
 * Orders still in progress are never changed. (Reviews have their own exporter and eraser.)
 */
final class Privacy {

	/** Orders per export page. */
	private const PAGE = 25;

	/** What an erased email address becomes. */
	public const ERASED_EMAIL = 'deleted@site.invalid';

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
	}

	/**
	 * Prefixed table name.
	 *
	 * @param string $name Table name without the prefix and "zestcart_".
	 */
	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_' . $name;
	}

	/**
	 * Registers the exporters.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function exporters( array $exporters ): array {
		$exporters['zestcart-customer'] = array(
			'exporter_friendly_name' => __( 'ZestCart customer', 'zestcart' ),
			'callback'               => array( $this, 'export_customer' ),
		);
		$exporters['zestcart-orders']   = array(
			'exporter_friendly_name' => __( 'ZestCart orders', 'zestcart' ),
			'callback'               => array( $this, 'export_orders' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function erasers( array $erasers ): array {
		$erasers['zestcart'] = array(
			'eraser_friendly_name' => __( 'ZestCart orders, customers and carts', 'zestcart' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Name/value pairs, leaving out empty values.
	 *
	 * @param array<string, mixed> $pairs Label => value.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function pairs( array $pairs ): array {
		$out = array();
		foreach ( $pairs as $name => $value ) {
			if ( null !== $value && '' !== trim( (string) $value ) ) {
				$out[] = array(
					'name'  => (string) $name,
					'value' => (string) $value,
				);
			}
		}
		return $out;
	}

	/**
	 * An address as one line.
	 *
	 * @param mixed $a Address array.
	 */
	private static function address( $a ): string {
		if ( ! is_array( $a ) ) {
			return '';
		}
		$parts = array( trim( ( $a['first_name'] ?? '' ) . ' ' . ( $a['last_name'] ?? '' ) ), $a['company'] ?? '', $a['line1'] ?? '', $a['line2'] ?? '', $a['city'] ?? '', $a['state'] ?? '', $a['postcode'] ?? '', $a['country'] ?? '', $a['phone'] ?? '' );
		return implode( ', ', array_filter( array_map( 'strval', $parts ), static fn( $p ) => '' !== trim( $p ) ) );
	}

	/**
	 * Customer record, subscriptions and saved carts.
	 *
	 * @param string $email Email.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_customer( string $email ): array {
		global $wpdb;
		$data = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$c = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zestcart_customers WHERE email = %s", $email ), ARRAY_A );
		if ( $c ) {
			$data[] = array(
				'group_id'    => 'zestcart-customer',
				'group_label' => __( 'Customer', 'zestcart' ),
				'item_id'     => 'zestcart-customer-' . $c['id'],
				'data'        => self::pairs(
					array(
						__( 'Email', 'zestcart' )          => $c['email'],
						__( 'Name', 'zestcart' )           => trim( $c['first_name'] . ' ' . $c['last_name'] ),
						__( 'Phone', 'zestcart' )          => $c['phone'],
						__( 'Billing address', 'zestcart' ) => self::address( json_decode( (string) $c['billing_address'], true ) ),
						__( 'Shipping address', 'zestcart' ) => self::address( json_decode( (string) $c['shipping_address'], true ) ),
						__( 'Orders', 'zestcart' )         => $c['order_count'],
						__( 'Marketing emails', 'zestcart' ) => $c['marketing_opt_in'] ? __( 'Agreed', 'zestcart' ) : __( 'Not agreed', 'zestcart' ),
						__( 'Customer since', 'zestcart' ) => $c['created_at'],
					)
				),
			);
		}
		$subs = $wpdb->get_results( $wpdb->prepare( "SELECT id, status, created_at FROM {$wpdb->prefix}zestcart_subscriptions WHERE email = %s", $email ), ARRAY_A );
		foreach ( $subs ?: array() as $s ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$sub    = zestcart()->subscriptions->find( (int) $s['id'] );
			$data[] = array(
				'group_id'    => 'zestcart-subscriptions',
				'group_label' => __( 'Subscriptions', 'zestcart' ),
				'item_id'     => 'zestcart-subscription-' . $s['id'],
				'data'        => self::pairs(
					array(
						__( 'Subscription', 'zestcart' ) => '#' . $s['id'] . ( $sub && ! empty( $sub['name'] ) ? ' · ' . $sub['name'] : '' ),
						__( 'Status', 'zestcart' )       => $s['status'],
						__( 'Started', 'zestcart' )      => $s['created_at'],
					)
				),
			);
		}
		$carts = $wpdb->get_results( $wpdb->prepare( "SELECT id, items, created_at FROM {$wpdb->prefix}zestcart_carts WHERE email = %s", $email ), ARRAY_A );
		// phpcs:enable
		foreach ( $carts ?: array() as $cart ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$items  = json_decode( (string) $cart['items'], true );
			$names  = is_array( $items ) ? array_filter( array_map( static fn( $i ) => is_array( $i ) ? (string) ( $i['name'] ?? '' ) : '', $items ) ) : array();
			$data[] = array(
				'group_id'    => 'zestcart-carts',
				'group_label' => __( 'Saved carts', 'zestcart' ),
				'item_id'     => 'zestcart-cart-' . $cart['id'],
				'data'        => self::pairs(
					array(
						__( 'Items', 'zestcart' )   => implode( ', ', $names ),
						__( 'Started', 'zestcart' ) => $cart['created_at'],
					)
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Orders, a page at a time.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_orders( string $email, int $page = 1 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}zestcart_orders WHERE email = %s ORDER BY id LIMIT %d OFFSET %d", $email, self::PAGE, ( max( 1, $page ) - 1 ) * self::PAGE ) );
		$data = array();
		foreach ( $ids as $id ) {
			$o = zestcart()->orders->find( (int) $id );
			if ( ! $o ) {
				continue;
			}
			// IP address and browser aren't part of the order as the admin reads it.
			$raw    = $wpdb->get_row( $wpdb->prepare( "SELECT ip_address, user_agent FROM {$wpdb->prefix}zestcart_orders WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$items  = array_map( static fn( $i ) => $i['name'] . ' × ' . $i['quantity'], (array) ( $o['items'] ?? array() ) );
			$data[] = array(
				'group_id'    => 'zestcart-orders',
				'group_label' => __( 'Orders', 'zestcart' ),
				'item_id'     => 'zestcart-order-' . $o['id'],
				'data'        => self::pairs(
					array(
						__( 'Order', 'zestcart' )         => '#' . $o['number'],
						__( 'Date', 'zestcart' )          => $o['created_at'],
						__( 'Status', 'zestcart' )        => $o['status'],
						__( 'Items', 'zestcart' )         => implode( ', ', $items ),
						__( 'Total', 'zestcart' )         => \ZestCart\Support\Money::format( (int) $o['total'], (string) $o['currency'] ),
						__( 'Email', 'zestcart' )         => $o['email'],
						__( 'Billing address', 'zestcart' ) => self::address( $o['billing'] ?? null ),
						__( 'Shipping address', 'zestcart' ) => self::address( $o['shipping'] ?? null ),
						__( 'Customer note', 'zestcart' ) => $o['customer_note'] ?? '',
						__( 'IP address', 'zestcart' )    => $raw['ip_address'] ?? '',
						__( 'Browser', 'zestcart' )       => $raw['user_agent'] ?? '',
					)
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $ids ) < self::PAGE,
		);
	}

	/**
	 * Erases what can be erased.
	 *
	 * @param string $email Email.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( string $email ): array {
		global $wpdb;
		$removed  = false;
		$retained = false;
		$messages = array();
		$orders_t = self::table( 'orders' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		// Saved and abandoned carts.
		if ( $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zestcart_carts WHERE email = %s", $email ) ) ) {
			$removed = true;
		}

		$erase_orders = (bool) zestcart()->settings->get( 'privacy_erase_orders' );
		$open         = array( 'pending', 'processing', 'on-hold' );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT id, status FROM {$orders_t} WHERE email = %s", $email ), ARRAY_A ) ?: array(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$active_subs  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zestcart_subscriptions WHERE email = %s AND status IN ('active','pending','on-hold','paused')", $email ) );

		if ( $rows && ! $erase_orders ) {
			$retained   = true;
			$messages[] = __( 'Orders were kept for your tax records. To remove personal data from finished orders too, turn on Settings → General → Remove personal data from orders.', 'zestcart' );
		} elseif ( $rows ) {
			$kept = 0;
			foreach ( $rows as $row ) {
				if ( in_array( $row['status'], $open, true ) ) {
					++$kept;
					continue;
				}
				$id = (int) $row['id'];
				$wpdb->update(
					$orders_t,
					array(
						'email'         => self::ERASED_EMAIL,
						'customer_id'   => null,
						'customer_note' => '',
						'ip_address'    => '',
						'user_agent'    => '',
					),
					array( 'id' => $id )
				);
				// Keep country, region and postcode for tax reports.
				$wpdb->update(
					self::table( 'order_addresses' ),
					array(
						'first_name' => '',
						'last_name'  => '',
						'company'    => '',
						'line1'      => '',
						'line2'      => '',
						'city'       => '',
						'phone'      => '',
						'email'      => '',
					),
					array( 'order_id' => $id )
				);
				$wpdb->update( self::table( 'downloads' ), array( 'email' => self::ERASED_EMAIL ), array( 'order_id' => $id ) );
				zestcart()->orders->add_note( $id, __( 'Personal data removed on request.', 'zestcart' ) );
				$removed = true;
			}
			if ( $kept ) {
				$retained = true;
				/* translators: %d: number of orders. */
				$messages[] = sprintf( _n( '%d order is still in progress, so it was kept as it is. Erase again once it’s finished.', '%d orders are still in progress, so they were kept as they are. Erase again once they’re finished.', $kept, 'zestcart' ), $kept );
			}
		}

		// The customer record goes once no order or subscription still needs it.
		$still = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$orders_t} WHERE email = %s", $email ) );
		if ( ! $still && ! $active_subs ) {
			if ( $wpdb->delete( self::table( 'customers' ), array( 'email' => $email ) ) ) {
				$removed = true;
			}
		} elseif ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}zestcart_customers WHERE email = %s", $email ) ) ) {
			$retained = true;
		}
		if ( $active_subs ) {
			$retained   = true;
			$messages[] = __( 'The customer has an active subscription, so their customer record was kept. Cancel it first to erase everything.', 'zestcart' );
		}
		// phpcs:enable

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}
}
