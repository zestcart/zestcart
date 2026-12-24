<?php
/**
 * Customer storage.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Customers;

use ZestCart\Orders\OrderStatus;

defined( 'ABSPATH' ) || exit;

/**
 * One customer per email address, guest or account holder.
 */
final class CustomerRepository {

	/**
	 * Table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_customers';
	}

	/**
	 * Finds or creates the customer for an email and refreshes their details.
	 *
	 * @param string               $email   Email.
	 * @param array<string, mixed> $details first_name, last_name, phone, billing, shipping.
	 * @return int Customer ID.
	 */
	public function upsert( string $email, array $details ): int {
		global $wpdb;
		$table = self::table();
		$email = strtolower( $email );
		$now   = current_time( 'mysql', true );
		$user  = get_user_by( 'email', $email );

		$data = array(
			'user_id'          => $user ? (int) $user->ID : null,
			'first_name'       => (string) ( $details['first_name'] ?? '' ),
			'last_name'        => (string) ( $details['last_name'] ?? '' ),
			'phone'            => (string) ( $details['phone'] ?? '' ),
			'billing_address'  => wp_json_encode( $details['billing'] ?? array() ),
			'shipping_address' => wp_json_encode( $details['shipping'] ?? array() ),
			'updated_at'       => $now,
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE email = %s", $email ) );
		if ( $id ) {
			// Someone checking out as a guest with an account holder's email must not
			// overwrite the name and addresses saved in that account.
			if ( $user && get_current_user_id() !== (int) $user->ID ) {
				$data = array(
					'user_id'    => (int) $user->ID,
					'updated_at' => $now,
				);
			}
			$wpdb->update( $table, $data, array( 'id' => $id ) );
			return $id;
		}
		$wpdb->insert(
			$table,
			$data + array(
				'email'      => $email,
				'created_at' => $now,
			)
		);
		// phpcs:enable
		return (int) $wpdb->insert_id;
	}

	/**
	 * One customer.
	 *
	 * @param int $id ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * The customer record of a WordPress user, created or linked (by email) on first use.
	 *
	 * Linking by email is not proof of anything: WordPress does not verify a registration address,
	 * so anyone can sign up as `victim@example.com` and be handed the customer row that address
	 * already had — with its orders, subscriptions and addresses. The row is therefore *attached*
	 * here but stays **unclaimed** until its owner proves the address (see `claim()`), and every
	 * read of order or subscription history goes through `claimed_for_user()` instead of this.
	 *
	 * A row created for a brand-new user starts unclaimed too. Otherwise someone could register
	 * with another person's address before that person ever orders, and see the guest orders
	 * placed with it later. The owner confirms with the link in the welcome email. (The
	 * `zestcart_new_customer_claimed` filter lets a sign-in that already proved the address, such
	 * as a social login, start claimed.)
	 *
	 * @param \WP_User $user User.
	 * @return array<string, mixed>
	 */
	public function for_user( \WP_User $user ): array {
		global $wpdb;
		$table = self::table();
		$email = strtolower( $user->user_email );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d ORDER BY id LIMIT 1", $user->ID ) );
		if ( ! $id ) {
			$id  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE email = %s", $email ) );
			$now = current_time( 'mysql', true );
			if ( $id ) {
				$wpdb->update(
					$table,
					array(
						'user_id'    => $user->ID,
						'updated_at' => $now,
					),
					array( 'id' => $id )
				);
			} else {
				$wpdb->insert(
					$table,
					array(
						'user_id'          => $user->ID,
						'email'            => $email,
						'first_name'       => (string) $user->first_name,
						'last_name'        => (string) $user->last_name,
						'billing_address'  => '{}',
						'shipping_address' => '{}',
						/**
						 * Whether a brand-new customer record starts with its email address confirmed.
						 *
						 * @param bool     $claimed Default false: the welcome email confirms it.
						 * @param \WP_User $user    The user.
						 */
						'claimed_at'       => apply_filters( 'zestcart_new_customer_claimed', false, $user ) ? $now : null,
						'created_at'       => $now,
						'updated_at'       => $now,
					)
				);
				$id = (int) $wpdb->insert_id;
			}
		}
		// phpcs:enable
		return (array) $this->find( $id );
	}

	/**
	 * The customer record to read order and subscription history from, or null when this user has
	 * not confirmed the address yet.
	 *
	 * Use this — never `for_user()` — for anything that exposes a customer's orders, subscriptions,
	 * downloads or saved addresses.
	 *
	 * @param \WP_User $user User.
	 * @return array<string, mixed>|null
	 */
	public function claimed_for_user( \WP_User $user ): ?array {
		$customer = $this->for_user( $user );

		return ! empty( $customer['claimed'] ) ? $customer : null;
	}

	/**
	 * Marks a customer record as belonging to the person who can read the address it holds.
	 *
	 * @param int $id Customer ID.
	 */
	public function claim( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->update(
			self::table(),
			array(
				'claimed_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Marks a customer record's address as not confirmed (after it changed without proof).
	 *
	 * @param int $id Customer ID.
	 */
	public function unclaim( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'claimed_at' => null,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Lets a record go from its user: it becomes a guest record for its address again.
	 *
	 * @param int $id Customer ID.
	 */
	public function detach( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'user_id'    => null,
				'claimed_at' => null,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Updates profile fields (name, phone, email, addresses).
	 *
	 * @param int                  $id     Customer ID.
	 * @param array<string, mixed> $fields Any of first_name, last_name, phone, email, billing, shipping.
	 */
	public function update( int $id, array $fields ): void {
		global $wpdb;
		$data = array( 'updated_at' => current_time( 'mysql', true ) );
		foreach ( array( 'first_name', 'last_name', 'phone' ) as $k ) {
			if ( array_key_exists( $k, $fields ) ) {
				$data[ $k ] = (string) $fields[ $k ];
			}
		}
		if ( array_key_exists( 'email', $fields ) ) {
			$data['email'] = strtolower( (string) $fields['email'] );
		}
		foreach ( array( 'billing', 'shipping' ) as $k ) {
			if ( array_key_exists( $k, $fields ) ) {
				$data[ $k . '_address' ] = wp_json_encode( (array) $fields[ $k ] );
			}
		}
		$wpdb->update( self::table(), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Casts a row.
	 *
	 * @param array<string, mixed> $r Row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $r ): array {
		$billing  = json_decode( (string) $r['billing_address'], true );
		$shipping = json_decode( (string) $r['shipping_address'], true );
		return array(
			'id'          => (int) $r['id'],
			'user_id'     => null === $r['user_id'] ? null : (int) $r['user_id'],
			'email'       => $r['email'],
			'first_name'  => $r['first_name'],
			'last_name'   => $r['last_name'],
			'phone'       => $r['phone'],
			'billing'     => is_array( $billing ) ? $billing : array(),
			'shipping'    => is_array( $shipping ) ? $shipping : array(),
			'order_count' => (int) $r['order_count'],
			'total_spent' => (int) $r['total_spent'],
			'marketing'   => ! empty( $r['marketing_opt_in'] ),
			'claimed'     => ! empty( $r['claimed_at'] ),
		);
	}

	/**
	 * The words next to the marketing tick box: the store's own, or the default.
	 */
	public static function marketing_label(): string {
		$label = trim( (string) zestcart()->settings->get( 'marketing_opt_in_label' ) );
		return '' !== $label ? $label : __( 'Email me news and offers', 'zestcart' );
	}

	/**
	 * Whether this email agreed to marketing emails.
	 *
	 * @param string $email Email.
	 */
	public function marketing( string $email ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT marketing_opt_in FROM {$table} WHERE email = %s", strtolower( $email ) ) );
	}

	/**
	 * Records a customer's choice about marketing emails: ticked at checkout, changed in
	 * My account or by the store, or an unsubscribe reported by an email service. Only
	 * customers ZestCart knows are recorded.
	 *
	 * @param string $email   Email.
	 * @param bool   $opt_in  Agreed (true) or withdrew (false).
	 * @param string $source  Where: checkout, account, admin, or an add-on's slug.
	 * @return bool Whether it changed.
	 */
	public function set_marketing( string $email, bool $opt_in, string $source = '' ): bool {
		global $wpdb;
		$table = self::table();
		$email = strtolower( $email );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, marketing_opt_in FROM {$table} WHERE email = %s", $email ), ARRAY_A );
		if ( ! $row || (bool) $row['marketing_opt_in'] === $opt_in ) {
			return false;
		}
		$wpdb->update(
			$table,
			array(
				'marketing_opt_in' => $opt_in ? 1 : 0,
				'updated_at'       => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $row['id'] )
		);
		// phpcs:enable

		/**
		 * Fires when a customer agrees to or withdraws from marketing emails. Email marketing
		 * add-ons subscribe or unsubscribe them here.
		 *
		 * @param string $email  Email.
		 * @param bool   $opt_in Agreed (true) or withdrew (false).
		 * @param string $source Where: checkout, account, admin, or an add-on's slug.
		 */
		do_action( 'zestcart_marketing_consent_changed', $email, $opt_in, $source );
		return true;
	}

	/**
	 * Recomputes order count, spend and last order date from the orders table.
	 *
	 * @param int $id Customer ID.
	 */
	public function refresh_stats( int $id ): void {
		global $wpdb;
		$orders  = $wpdb->prefix . 'zestcart_orders';
		$counted = OrderStatus::counted();
		$in      = implode( ',', array_fill( 0, count( $counted ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$stats = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS n, MAX(created_at) AS last_at
				 FROM {$orders} WHERE customer_id = %d AND status IN ({$in})",
				array_merge( array( $id ), $counted )
			),
			ARRAY_A
		);
		// Total spent in the store currency, orders in other currencies at the rate they were placed at.
		$spent = \ZestCart\Support\Currencies::sum_in_base(
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT currency, SUM((total - refunded_total) / exchange_rate) AS s
					 FROM {$orders} WHERE customer_id = %d AND status IN ({$in}) GROUP BY currency",
					array_merge( array( $id ), $counted )
				),
				ARRAY_A
			)
		);
		$wpdb->update(
			self::table(),
			array(
				'order_count'   => (int) $stats['n'],
				'total_spent'   => $spent,
				'last_order_at' => $stats['last_at'],
			),
			array( 'id' => $id )
		);
		// phpcs:enable
	}

	/**
	 * Paged list for the admin.
	 *
	 * @param array<string, mixed> $args search, page, per_page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function list( array $args ): array {
		global $wpdb;
		$table    = self::table();
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset   = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
		$search   = trim( (string) ( $args['search'] ?? '' ) );

		$where  = '1=1';
		$params = array();
		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where  = "(email LIKE %s OR CONCAT(first_name, ' ', last_name) LIKE %s OR phone LIKE %s)";
			$params = array( $like, $like, $like );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- WHERE built above from fixed fragments; values prepared.
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY COALESCE(last_order_at, created_at) DESC, id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, $offset ) ) ),
			ARRAY_A
		);
		$total = (int) ( $params
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) )
			: $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
		// phpcs:enable

		$items = array();
		foreach ( $rows ?: array() as $r ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$items[] = array(
				'id'            => (int) $r['id'],
				'email'         => $r['email'],
				'first_name'    => $r['first_name'],
				'last_name'     => $r['last_name'],
				'phone'         => $r['phone'],
				'has_account'   => null !== $r['user_id'],
				'billing'       => json_decode( (string) $r['billing_address'], true ) ?: (object) array(), // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
				'shipping'      => json_decode( (string) $r['shipping_address'], true ) ?: (object) array(), // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
				'order_count'   => (int) $r['order_count'],
				'total_spent'   => (int) $r['total_spent'],
				'marketing'     => ! empty( $r['marketing_opt_in'] ),
				'last_order_at' => $r['last_order_at'] ? \ZestCart\Support\Time::iso( $r['last_order_at'] ) : null,
				'created_at'    => \ZestCart\Support\Time::iso( $r['created_at'] ),
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
