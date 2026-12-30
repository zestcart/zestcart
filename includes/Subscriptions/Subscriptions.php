<?php
/**
 * Subscriptions: records, lifecycle and renewals.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Subscriptions;

use ZestCart\Support\Sql;
use WP_Error;
use ZestCart\Orders\OrderRepository;
use ZestCart\Support\Currencies;
use ZestCart\Support\Money;
use ZestCart\Support\Time;

defined( 'ABSPATH' ) || exit;

/**
 * ZestCart keeps the schedule itself, so every payment method works and pausing,
 * cancelling and changing dates never depend on a provider:
 *
 * - Checkout creates one subscription per subscription line (status `pending`), linked
 *   to the order. When that order is paid it becomes `active`: with a trial, the first
 *   charge is when the trial ends; without one, the first period is already paid.
 * - Each due date the hourly runner creates a renewal order with the amounts fixed at
 *   sign-up (price, delivery, tax) and emails a payment link; the subscription is
 *   `on-hold` until it's paid, then `active` again with the next date. Unpaid after the
 *   grace period: cancelled. Gateways that can charge a saved card hook
 *   `zestcart_subscription_renewal_order` to pay it straight away.
 * - Dates count from an anchor (start of the first paid period), so a plan that started
 *   on the 31st bills on the last day of short months and the 31st again after.
 * - Statuses: pending, active, on-hold, paused, cancelled, expired. "Cancel at the end of
 *   the period" keeps it active and flags cancel_at_period_end.
 */
final class Subscriptions {

	public const OPTION       = 'zestcart_subscriptions';
	public const HOOK         = 'zestcart_subscriptions';
	public const PARENT_META  = '_subscription_ids';
	public const RENEWAL_META = '_subscription_renewal';
	public const SWITCH_META  = '_subscription_switch';
	public const STATUSES     = array( 'pending', 'active', 'on-hold', 'paused', 'cancelled', 'expired' );

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Orders.
	 */
	public function __construct( OrderRepository $orders ) {
		$this->orders = $orders;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'zestcart_order_paid', array( $this, 'on_paid' ) );
		add_action( 'zestcart_order_status_changed', array( $this, 'on_order_status' ), 10, 3 );
		add_action( self::HOOK, array( $this, 'cron' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Hourly, so renewals go out close to their time.
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * Stops the schedule (plugin deactivated).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Cron callback.
	 */
	public function cron(): void {
		$this->run();
	}

	/**
	 * Settings with defaults.
	 *
	 * @return array{customer_pause: bool, customer_cancel: bool, customer_switch: bool, reminder_days: int, grace_days: int, saver_enabled: bool, saver_percent: int, saver_payments: int}
	 */
	public static function settings(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'customer_pause'  => (bool) ( $s['customer_pause'] ?? true ),
			'customer_cancel' => (bool) ( $s['customer_cancel'] ?? true ),
			'customer_switch' => (bool) ( $s['customer_switch'] ?? true ),
			'reminder_days'   => max( 0, min( 30, (int) ( $s['reminder_days'] ?? 3 ) ) ),
			'grace_days'      => max( 1, min( 60, (int) ( $s['grace_days'] ?? 7 ) ) ),
			// Subscription saver: a discount offered when a customer goes to cancel.
			'saver_enabled'   => (bool) ( $s['saver_enabled'] ?? false ),
			'saver_percent'   => max( 1, min( 90, (int) ( $s['saver_percent'] ?? 20 ) ) ),
			'saver_payments'  => max( 1, min( 12, (int) ( $s['saver_payments'] ?? 3 ) ) ),
		);
	}

	/**
	 * Saves settings.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save_settings( array $input ) {
		$errors   = array();
		$reminder = (int) ( $input['reminder_days'] ?? 3 );
		$grace    = (int) ( $input['grace_days'] ?? 7 );
		if ( $reminder < 0 || $reminder > 30 ) {
			$errors['reminder_days'] = __( 'From 0 (off) to 30 days.', 'zestcart' );
		}
		if ( $grace < 1 || $grace > 60 ) {
			$errors['grace_days'] = __( 'From 1 to 60 days.', 'zestcart' );
		}
		$percent  = (int) ( $input['saver_percent'] ?? 20 );
		$payments = (int) ( $input['saver_payments'] ?? 3 );
		if ( $percent < 1 || $percent > 90 ) {
			$errors['saver_percent'] = __( 'From 1% to 90%.', 'zestcart' );
		}
		if ( $payments < 1 || $payments > 12 ) {
			$errors['saver_payments'] = __( 'From 1 to 12 payments.', 'zestcart' );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_settings',
				__( 'Check the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		update_option(
			self::OPTION,
			array(
				'customer_pause'  => ! empty( $input['customer_pause'] ),
				'customer_cancel' => ! empty( $input['customer_cancel'] ),
				'customer_switch' => ! array_key_exists( 'customer_switch', $input ) || ! empty( $input['customer_switch'] ),
				'reminder_days'   => $reminder,
				'grace_days'      => $grace,
				'saver_enabled'   => ! empty( $input['saver_enabled'] ),
				'saver_percent'   => $percent,
				'saver_payments'  => $payments,
			),
			false
		);
		return self::settings();
	}

	/**
	 * Table name.
	 *
	 * @param string $name Short name.
	 */
	private static function table( string $name = 'subscriptions' ): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_' . $name;
	}

	/**
	 * Now, UTC, as stored.
	 */
	private static function now(): string {
		return current_time( 'mysql', true );
	}

	// ---- Reading ----

	/**
	 * One subscription with its notes and orders.
	 *
	 * @param int $id ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Notes and related orders, for the detail screens.
	 *
	 * @param array<string, mixed> $sub Subscription.
	 * @return array<string, mixed>
	 */
	public function with_history( array $sub ): array {
		global $wpdb;
		$notes  = self::table( 'subscription_notes' );
		$meta   = $wpdb->prefix . 'zestcart_order_meta';
		$orders = $wpdb->prefix . 'zestcart_orders';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$sub['notes']  = array_map(
			static fn( $n ) => array(
				'id'         => (int) $n['id'],
				'note'       => $n['note'],
				'author'     => $n['author'],
				'created_at' => Time::iso( $n['created_at'] ),
			),
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$notes} WHERE subscription_id = %d ORDER BY id DESC", $sub['id'] ), ARRAY_A )
		);
		$ids           = array_filter( array_merge( array( (int) $sub['parent_order_id'] ), array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM {$meta} WHERE meta_key = %s AND meta_value = %s", self::RENEWAL_META, (string) $sub['id'] ) ) ) ) );
		$upgrades      = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT object_id FROM %i WHERE meta_key = %s AND meta_value = %s', $meta, self::SWITCH_META . '_for', (string) $sub['id'] ) ) );
		$ids           = array_merge( $ids, $upgrades );
		$sub['orders'] = array();
		if ( $ids ) {
			$ids           = array_values( array_map( 'intval', $ids ) );
			$marks         = Sql::marks( $ids );
			$sub['orders'] = array_map(
				static fn( $o ) => array(
					'id'         => (int) $o['id'],
					'number'     => $o['number'],
					'status'     => $o['status'],
					'total'      => (int) $o['total'],
					'currency'   => $o['currency'],
					'order_key'  => $o['order_key'],
					'role'       => (int) $o['id'] === (int) $sub['parent_order_id'] ? 'parent' : ( in_array( (int) $o['id'], $upgrades, true ) ? 'switch' : 'renewal' ),
					'created_at' => Time::iso( $o['created_at'] ),
				),
				$wpdb->get_results( $wpdb->prepare( "SELECT o.id, o.number, o.status, o.total, o.currency, o.created_at, k.meta_value AS order_key FROM {$orders} o LEFT JOIN {$meta} k ON k.object_id = o.id AND k.meta_key = %s WHERE o.id IN ({$marks}) ORDER BY o.id DESC", array_merge( array( '_order_key' ), $ids ) ), ARRAY_A )
			);
		}
		// phpcs:enable
		return $sub;
	}

	/**
	 * A page of subscriptions.
	 *
	 * @param array<string, mixed> $args status, search, customer_id, page, per_page.
	 * @return array{items: array<int, array<string, mixed>>, total: int, counts: array<string, int>}
	 */
	public function list( array $args = array() ): array {
		global $wpdb;
		$t      = self::table();
		$where  = array( '1=1' );
		$params = array();
		$status = (string) ( $args['status'] ?? '' );
		if ( in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( ! empty( $args['customer_id'] ) ) {
			$where[]  = 'customer_id = %d';
			$params[] = (int) $args['customer_id'];
		}
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(email LIKE %s OR name LIKE %s OR id = %d)';
			$params[] = $like;
			$params[] = $like;
			$params[] = (int) ltrim( $search, '#' );
		}
		$per   = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page  = max( 1, (int) ( $args['page'] ?? 1 ) );
		$sql   = implode( ' AND ', $where );
		$limit = $wpdb->prepare( 'LIMIT %d OFFSET %d', $per, ( $page - 1 ) * $per );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are in $sql.
		$rows   = $wpdb->get_results( $params ? $wpdb->prepare( "SELECT * FROM {$t} WHERE {$sql} ORDER BY id DESC {$limit}", $params ) : "SELECT * FROM {$t} WHERE {$sql} ORDER BY id DESC {$limit}", ARRAY_A );
		$total  = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$sql}", $params ) : "SELECT COUNT(*) FROM {$t} WHERE {$sql}" );
		$counts = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status", OBJECT_K );
		// phpcs:enable
		return array(
			'items'  => array_map( array( $this, 'hydrate' ), $rows ),
			'total'  => $total,
			'counts' => array_map( static fn( $c ) => (int) $c->n, $counts ),
		);
	}

	/**
	 * DB row → API shape.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public function hydrate( array $row ): array {
		$plan      = Plan::from( json_decode( (string) $row['plan'], true ) );
		$recurring = json_decode( (string) $row['recurring'], true );
		$recurring = is_array( $recurring ) ? $recurring : array();
		$dt        = static fn( $v ) => $v ? Time::iso( (string) $v ) : null;
		$total     = (int) ( $recurring['total'] ?? 0 );
		return array(
			'id'                   => (int) $row['id'],
			'status'               => $row['status'],
			'customer_id'          => null === $row['customer_id'] ? null : (int) $row['customer_id'],
			'email'                => $row['email'],
			'currency'             => $row['currency'],
			'product_id'           => null === $row['product_id'] ? null : (int) $row['product_id'],
			'variant_id'           => null === $row['variant_id'] ? null : (int) $row['variant_id'],
			'name'                 => $row['name'],
			'variant_label'        => $row['variant_label'],
			'quantity'             => (int) $row['quantity'],
			'price'                => (int) $row['price'],
			'plan'                 => $plan,
			'recurring'            => $recurring,
			'recurring_total'      => $total,
			'summary'              => Plan::describe(
				array_merge(
					$plan,
					array(
						'trial_days' => 0,
						'signup_fee' => null,
					)
				),
				$total,
				(string) $row['currency']
			),
			'payment_method'       => $row['payment_method'],
			'parent_order_id'      => null === $row['parent_order_id'] ? null : (int) $row['parent_order_id'],
			'renewal_order_id'     => null === $row['renewal_order_id'] ? null : (int) $row['renewal_order_id'],
			'payments'             => (int) $row['payments'],
			'trial_end_at'         => $dt( $row['trial_end_at'] ),
			'next_payment_at'      => $dt( $row['next_payment_at'] ),
			'end_at'               => $dt( $row['end_at'] ),
			'cancel_at_period_end' => (bool) $row['cancel_at_period_end'],
			'paused_at'            => $dt( $row['paused_at'] ),
			'failed_attempts'      => (int) $row['failed_attempts'],
			// The saved card for automatic renewals, as shown to people ("Visa •••• 4242").
			'card'                 => self::token( $row )['label'] ?? null,
			'auto_renew'           => null !== self::token( $row ),
			'retry_at'             => $dt( $row['retry_at'] ?? null ),
			'billing'              => json_decode( (string) $row['billing'], true ) ?? array(),
			'shipping'             => json_decode( (string) $row['shipping'], true ),
			'created_at'           => $dt( $row['created_at'] ),
			'cancelled_at'         => $dt( $row['cancelled_at'] ),
			// Raw UTC values for the schedule maths.
			'_anchor_at'           => $row['anchor_at'],
			'_periods'             => (int) $row['periods'],
			'_next'                => $row['next_payment_at'],
			'_token'               => self::token( $row ),
		);
	}

	/**
	 * The saved payment method on a row: { gateway, data, label, saved_at }, or null.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>|null
	 */
	private static function token( array $row ): ?array {
		$t = json_decode( (string) ( $row['payment_token'] ?? '' ), true );
		return is_array( $t ) && ! empty( $t['gateway'] ) && is_array( $t['data'] ?? null ) ? $t : null;
	}

	/**
	 * Stores the payment method a gateway saved while an order was paid, on every
	 * subscription that order started or renews. Later renewals charge it automatically.
	 *
	 * @param int                  $order_id Order the customer paid.
	 * @param string               $gateway  Gateway ID.
	 * @param array<string, mixed> $data     What the gateway needs to charge it again (customer and card IDs).
	 * @param string               $label    How people see it, e.g. "Visa •••• 4242".
	 */
	public function save_payment_token( int $order_id, string $gateway, array $data, string $label ): void {
		global $wpdb;
		$ids     = $this->parent_ids( $order_id );
		$renewal = (int) $this->orders->meta( $order_id, self::RENEWAL_META );
		if ( $renewal ) {
			$ids[] = $renewal;
		}
		foreach ( array_unique( $ids ) as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				self::table(),
				array(
					'payment_token'  => wp_json_encode(
						array(
							'gateway'  => $gateway,
							'data'     => $data,
							'label'    => $label,
							'saved_at' => self::now(),
						)
					),
					'payment_method' => $gateway,
					'updated_at'     => self::now(),
				),
				array( 'id' => $id )
			);
			/* translators: %s: card, e.g. "Visa •••• 4242". */
			$this->add_note( $id, sprintf( __( '%s saved; renewals are charged to it automatically.', 'zestcart' ), '' !== $label ? $label : __( 'Payment method', 'zestcart' ) ) );
		}
	}

	/**
	 * Forgets a subscription's saved payment method: renewals go back to a payment link.
	 *
	 * @param int $id Subscription ID.
	 */
	public function forget_payment_token( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'payment_token' => null,
				'updated_at'    => self::now(),
			),
			array( 'id' => $id )
		);
	}

	// ---- Creating and starting ----

	/**
	 * Creates the subscriptions for a new order's subscription lines. They wait (pending)
	 * until the order is paid.
	 *
	 * @param array<string, mixed>                 $order     The order just created.
	 * @param array<int, array<string, mixed>>     $lines     Cart lines (with `subscription`).
	 * @param array<string, array<string, mixed>>  $recurring Renewal amounts per line key (CartService::recurring()).
	 * @param array<string, array<string, string>> $addresses billing (with email), shipping.
	 * @return array<int, int> Subscription IDs.
	 */
	public function create_for_order( array $order, array $lines, array $recurring, array $addresses ): array {
		global $wpdb;
		$ids = array();
		$now = self::now();
		foreach ( $lines as $line ) {
			if ( empty( $line['subscription'] ) || ! isset( $recurring[ $line['key'] ] ) ) {
				continue;
			}
			$sub = $line['subscription'];
			$ok  = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::table(),
				array(
					'status'          => 'pending',
					'customer_id'     => $order['customer_id'],
					'email'           => $order['email'],
					'currency'        => $order['currency'],
					'exchange_rate'   => Currencies::rate( (string) $order['currency'] ) > 0 ? Currencies::rate( (string) $order['currency'] ) : 1,
					'product_id'      => $line['product_id'],
					'variant_id'      => $line['variant_id'],
					'name'            => $line['name'],
					'variant_label'   => (string) ( $sub['variant_label'] ?? '' ),
					'quantity'        => (int) $line['quantity'],
					'price'           => (int) $sub['price'],
					'plan'            => wp_json_encode( $sub['plan'] ),
					'recurring'       => wp_json_encode( $recurring[ $line['key'] ] ),
					'payment_method'  => (string) $order['payment_method'],
					'parent_order_id' => (int) $order['id'],
					'billing'         => wp_json_encode( $addresses['billing'] ?? array() ),
					'shipping'        => isset( $addresses['shipping'] ) ? wp_json_encode( $addresses['shipping'] ) : null,
					'created_at'      => $now,
					'updated_at'      => $now,
				)
			);
			if ( $ok ) {
				$ids[] = (int) $wpdb->insert_id;
				/* translators: %s: order number. */
				$this->add_note( (int) $wpdb->insert_id, sprintf( __( 'Started with order #%s; waiting for the first payment.', 'zestcart' ), $order['number'] ) );
			}
		}
		if ( $ids ) {
			$this->orders->update_meta( (int) $order['id'], self::PARENT_META, wp_json_encode( $ids ) );
		}
		return $ids;
	}

	/**
	 * Whether a shopper may have a product's free trial: not when their account, or any of their
	 * email addresses (ignoring a "+tag"), already had one for this product, in any variant.
	 *
	 * @param int                $product_id  Product ID.
	 * @param int                $customer_id Customer record ID (0 for none).
	 * @param array<int, string> $emails      The shopper's email addresses.
	 */
	public function trial_allowed( int $product_id, int $customer_id, array $emails ): bool {
		global $wpdb;
		$plain = array_values( array_unique( array_filter( array_map( array( \ZestCart\Coupons\CouponRepository::class, 'plain_email' ), array_map( 'strval', $emails ) ) ) ) );
		$plain = array_pad( array_slice( $plain, 0, 3 ), 3, '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$used = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE product_id = %d AND trial_end_at IS NOT NULL
				   AND ( ( %d > 0 AND customer_id = %d )
				         OR LOWER( CONCAT( SUBSTRING_INDEX( SUBSTRING_INDEX( email, '@', 1 ), '+', 1 ), '@', SUBSTRING_INDEX( email, '@', -1 ) ) ) IN ( %s, %s, %s ) )
				 LIMIT 1",
				self::table(),
				$product_id,
				$customer_id,
				$customer_id,
				$plain[0],
				$plain[1],
				$plain[2]
			)
		);
		/**
		 * Filters whether a shopper gets a product's free trial. By default, once per product.
		 *
		 * @param bool               $allowed     Allowed.
		 * @param int                $product_id  Product ID.
		 * @param int                $customer_id Customer record ID (0 when not known yet).
		 * @param array<int, string> $emails      The shopper's email addresses.
		 */
		return (bool) apply_filters( 'zestcart_subscription_trial_allowed', ! $used, $product_id, $customer_id, $emails );
	}

	/**
	 * Subscription IDs started by an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, int>
	 */
	private function parent_ids( int $order_id ): array {
		$ids = json_decode( (string) $this->orders->meta( $order_id, self::PARENT_META ), true );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * An order was paid: start its subscriptions, or count a renewal.
	 *
	 * @param int $order_id Order ID.
	 */
	public function on_paid( int $order_id ): void {
		foreach ( $this->parent_ids( $order_id ) as $id ) {
			$this->activate( $id );
		}
		$renewal = (int) $this->orders->meta( $order_id, self::RENEWAL_META );
		if ( $renewal ) {
			$this->renewed( $renewal, $order_id );
		}
		$upgrade = json_decode( (string) $this->orders->meta( $order_id, self::SWITCH_META ), true );
		if ( is_array( $upgrade ) ) {
			$this->switch_paid( $order_id, $upgrade );
		}
	}

	/**
	 * First payment arrived.
	 *
	 * @param int $id Subscription ID.
	 */
	private function activate( int $id ): void {
		global $wpdb;
		$sub = $this->find( $id );
		if ( ! $sub || 'pending' !== $sub['status'] ) {
			return;
		}
		$plan = $sub['plan'];
		$now  = self::now();
		$data = array(
			'status'     => 'active',
			'updated_at' => $now,
		);
		if ( $plan['trial_days'] > 0 ) {
			$trial_end               = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) + (int) $plan['trial_days'] * DAY_IN_SECONDS );
			$data['trial_end_at']    = $trial_end;
			$data['anchor_at']       = $trial_end;
			$data['periods']         = 0;
			$data['payments']        = 0;
			$data['next_payment_at'] = $trial_end;
		} else {
			$data['anchor_at'] = $now;
			$data['periods']   = 1;
			$data['payments']  = 1;
			$data              = array_merge( $data, $this->schedule_after_payment( $plan, $now, 1, 1 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$changed = $wpdb->update(
			self::table(),
			$data,
			array(
				'id'     => $id,
				'status' => 'pending',
			)
		);
		if ( $changed ) {
			$this->add_note(
				$id,
				$plan['trial_days'] > 0
				/* translators: %s: date. */
				? sprintf( __( 'Active. Free trial until %s.', 'zestcart' ), self::date( (string) $data['trial_end_at'] ) )
				: __( 'Active. First payment received.', 'zestcart' )
			);
			/**
			 * Fires when a subscription starts (its first order was paid).
			 *
			 * @param int $id Subscription ID.
			 */
			do_action( 'zestcart_subscription_activated', $id );
		}
	}

	/**
	 * Next date and end date after $payments payments, counting periods from the anchor.
	 *
	 * @param array<string, mixed> $plan     Plan.
	 * @param string               $anchor   Anchor (UTC).
	 * @param int                  $periods  Periods since the anchor that are now paid.
	 * @param int                  $payments Payments so far.
	 * @return array{next_payment_at: string|null, end_at: string|null}
	 */
	private function schedule_after_payment( array $plan, string $anchor, int $periods, int $payments ): array {
		$next = Plan::advance( $plan, $anchor, $periods );
		if ( null !== $plan['length'] && $payments >= (int) $plan['length'] ) {
			// All payments made: it runs to the end of this period, then expires.
			return array(
				'next_payment_at' => null,
				'end_at'          => $next,
			);
		}
		return array(
			'next_payment_at' => $next,
			'end_at'          => null,
		);
	}

	/**
	 * A renewal order was paid.
	 *
	 * @param int $id       Subscription ID.
	 * @param int $order_id Renewal order.
	 */
	private function renewed( int $id, int $order_id ): void {
		global $wpdb;
		$sub = $this->find( $id );
		// Only the renewal it's waiting for counts, once: paying an order fires both "paid" and "processing".
		if ( ! $sub || 'on-hold' !== $sub['status'] || (int) $sub['renewal_order_id'] !== $order_id ) {
			return;
		}
		$order    = $this->orders->find( $order_id );
		$plan     = $sub['plan'];
		$payments = $sub['payments'] + 1;
		$periods  = $sub['_periods'] + 1;
		$anchor   = (string) $sub['_anchor_at'];
		$schedule = $this->schedule_after_payment( $plan, $anchor, $periods, $payments );
		// Paid so late that the next date has already gone: start a fresh period from today.
		if ( null !== $schedule['next_payment_at'] && strtotime( $schedule['next_payment_at'] . ' UTC' ) <= time() ) {
			$anchor   = self::now();
			$periods  = 1;
			$schedule = $this->schedule_after_payment( $plan, $anchor, $periods, $payments );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array_merge(
				$schedule,
				array(
					'status'           => 'active',
					'anchor_at'        => $anchor,
					'periods'          => $periods,
					'payments'         => $payments,
					'renewal_order_id' => null,
					'failed_attempts'  => 0,
					'retry_at'         => null,
					'payment_method'   => $order ? (string) $order['payment_method'] : $sub['payment_method'],
					'updated_at'       => self::now(),
				)
			),
			array( 'id' => $id )
		);
		$this->add_note(
			$id,
			null === $schedule['next_payment_at']
				/* translators: 1: order number, 2: date. */
				? sprintf( __( 'Renewal order #%1$s paid. That was the last payment; it ends on %2$s.', 'zestcart' ), $order['number'] ?? $order_id, self::date( (string) $schedule['end_at'] ) )
				/* translators: 1: order number, 2: date. */
				: sprintf( __( 'Renewal order #%1$s paid. Next payment %2$s.', 'zestcart' ), $order['number'] ?? $order_id, self::date( (string) $schedule['next_payment_at'] ) )
		);
		/**
		 * Fires after a renewal is paid.
		 *
		 * @param int $id       Subscription ID.
		 * @param int $order_id Renewal order ID.
		 */
		do_action( 'zestcart_subscription_renewed', $id, $order_id );
	}

	/**
	 * Parent order processing/completed → start (cash on delivery is accepted before it's paid).
	 * Parent order cancelled/failed before it was paid → the subscription never starts.
	 * A renewal order cancelled → the subscription is cancelled.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public function on_order_status( int $order_id, string $from, string $to ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		// Cash on delivery moves to processing before it's paid: the order is accepted, so the subscription starts (or renews).
		if ( in_array( $to, array( 'processing', 'completed' ), true ) ) {
			$this->on_paid( $order_id );
			return;
		}
		if ( ! in_array( $to, array( 'cancelled', 'failed' ), true ) ) {
			return;
		}
		foreach ( $this->parent_ids( $order_id ) as $id ) {
			$sub = $this->find( $id );
			if ( $sub && 'pending' === $sub['status'] ) {
				/* translators: %s: order status. */
				$this->end( $id, 'cancelled', sprintf( __( 'The first order was %s, so the subscription didn’t start.', 'zestcart' ), $to ), false );
			}
		}
		$renewal = (int) $this->orders->meta( $order_id, self::RENEWAL_META );
		// A saved-card charge the provider declined later (e.g. Razorpay's webhook).
		if ( $renewal && 'failed' === $to && $this->charging !== $order_id ) {
			$sub = $this->find( $renewal );
			if ( $sub && 'on-hold' === $sub['status'] && (int) $sub['renewal_order_id'] === $order_id ) {
				$this->charge_failed( $renewal, $order_id, '' );
			}
		}
		if ( $renewal && 'cancelled' === $to ) {
			$sub = $this->find( $renewal );
			if ( $sub && 'on-hold' === $sub['status'] && (int) $sub['renewal_order_id'] === $order_id ) {
				$this->end( $renewal, 'cancelled', __( 'The renewal order was cancelled.', 'zestcart' ), true );
			}
		}
	}

	// ---- Changes by the customer or the store ----

	/**
	 * Pauses billing. Dates stand still; on resume an overdue payment is due straight away.
	 *
	 * @param int    $id Subscription ID.
	 * @param string $by Who (for the note).
	 * @return array<string, mixed>|WP_Error
	 */
	public function pause( int $id, string $by ) {
		return $this->change(
			$id,
			array( 'active' ),
			array(
				'status'    => 'paused',
				'paused_at' => self::now(),
			),
			/* translators: %s: who. */
			sprintf( __( 'Paused by %s.', 'zestcart' ), $by ),
			'zestcart_subscription_paused'
		);
	}

	/**
	 * Resumes a paused subscription.
	 *
	 * @param int    $id Subscription ID.
	 * @param string $by Who.
	 * @return array<string, mixed>|WP_Error
	 */
	public function resume( int $id, string $by ) {
		$sub = $this->find( $id );
		if ( ! $sub ) {
			return $this->missing();
		}
		$data = array(
			'status'    => 'active',
			'paused_at' => null,
		);
		if ( $sub['_next'] && strtotime( $sub['_next'] . ' UTC' ) < time() ) {
			$data['next_payment_at'] = self::now();
		}
		/* translators: %s: who. */
		return $this->change( $id, array( 'paused' ), $data, sprintf( __( 'Resumed by %s.', 'zestcart' ), $by ), 'zestcart_subscription_resumed' );
	}

	/**
	 * Cancels now, or at the end of the paid period.
	 *
	 * @param int    $id            Subscription ID.
	 * @param bool   $at_period_end Keep it until the next payment date.
	 * @param string $by            Who.
	 * @return array<string, mixed>|WP_Error
	 */
	public function cancel( int $id, bool $at_period_end, string $by ) {
		$sub = $this->find( $id );
		if ( ! $sub ) {
			return $this->missing();
		}
		if ( $at_period_end && 'active' === $sub['status'] && $sub['_next'] ) {
			// A plan change waiting for payment won't happen now: cancel its order.
			$this->drop_switch_order( $sub, __( 'The subscription is set to cancel.', 'zestcart' ) );
			return $this->change(
				$id,
				array( 'active' ),
				array( 'cancel_at_period_end' => 1 ),
				/* translators: 1: who, 2: date. */
				sprintf( __( 'Set to cancel on %2$s by %1$s.', 'zestcart' ), $by, self::date( (string) $sub['_next'] ) ),
				'zestcart_subscription_cancel_scheduled'
			);
		}
		if ( ! in_array( $sub['status'], array( 'pending', 'active', 'on-hold', 'paused' ), true ) ) {
			return $this->not_now();
		}
		/* translators: %s: who. */
		$this->end( $id, 'cancelled', sprintf( __( 'Cancelled by %s.', 'zestcart' ), $by ), true );
		return (array) $this->find( $id );
	}

	/**
	 * Undoes "cancel at the end of the period".
	 *
	 * @param int    $id Subscription ID.
	 * @param string $by Who.
	 * @return array<string, mixed>|WP_Error
	 */
	public function keep( int $id, string $by ) {
		$sub = $this->find( $id );
		if ( ! $sub || ! $sub['cancel_at_period_end'] ) {
			return $sub ? $this->not_now() : $this->missing();
		}
		/* translators: %s: who. */
		return $this->change( $id, array( 'active' ), array( 'cancel_at_period_end' => 0 ), sprintf( __( 'Kept by %s (no longer cancelling).', 'zestcart' ), $by ), 'zestcart_subscription_kept' );
	}

	/**
	 * Moves the next payment date (store only).
	 *
	 * @param int    $id   Subscription ID.
	 * @param string $date Y-m-d (store timezone).
	 * @param string $by   Who.
	 * @return array<string, mixed>|WP_Error
	 */
	public function set_next_payment( int $id, string $date, string $by ) {
		$sub = $this->find( $id );
		if ( ! $sub ) {
			return $this->missing();
		}
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( ! $d || $d->getTimestamp() < strtotime( 'today' ) ) {
			return new WP_Error( 'zestcart_bad_date', __( 'Choose today or a later date.', 'zestcart' ), array( 'status' => 422 ) );
		}
		// Keep the time of day of the current schedule so the hour the runner picks it up doesn't jump.
		$time = $sub['_next'] ? gmdate( 'H:i:s', (int) strtotime( $sub['_next'] . ' UTC' ) ) : '09:00:00';
		$utc  = gmdate( 'Y-m-d H:i:s', $d->getTimestamp() + ( (int) strtotime( '1970-01-01 ' . $time . ' UTC' ) ) );
		return $this->change(
			$id,
			array( 'active', 'paused' ),
			array(
				'next_payment_at' => $utc,
				'anchor_at'       => $utc,
				'periods'         => 0,
				'reminded_for'    => null,
			),
			/* translators: 1: who, 2: date. */
			sprintf( __( 'Next payment moved to %2$s by %1$s.', 'zestcart' ), $by, self::date( $utc ) ),
			'zestcart_subscription_date_changed'
		);
	}

	/**
	 * Applies a change when the subscription is in one of $from.
	 *
	 * @param int                  $id     Subscription ID.
	 * @param array<int, string>   $from   Allowed current statuses.
	 * @param array<string, mixed> $data   Columns to set.
	 * @param string               $note   Note.
	 * @param string               $action Action to fire.
	 * @return array<string, mixed>|WP_Error
	 */
	private function change( int $id, array $from, array $data, string $note, string $action ) {
		global $wpdb;
		$sub = $this->find( $id );
		if ( ! $sub ) {
			return $this->missing();
		}
		if ( ! in_array( $sub['status'], $from, true ) ) {
			return $this->not_now();
		}
		$data['updated_at'] = self::now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			$data,
			array(
				'id'     => $id,
				'status' => $sub['status'],
			)
		);
		$this->add_note( $id, $note );
		/**
		 * Fires after a subscription changes (paused, resumed, cancel scheduled, kept, date changed).
		 *
		 * @param int $id Subscription ID.
		 */
		do_action( $action, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- always one of the documented zestcart_subscription_* actions.
		return (array) $this->find( $id );
	}

	/**
	 * Ends a subscription (cancelled or expired).
	 *
	 * @param int    $id     Subscription ID.
	 * @param string $status cancelled|expired.
	 * @param string $note   Why.
	 * @param bool   $email  Tell the customer.
	 */
	private function end( int $id, string $status, string $note, bool $email ): void {
		global $wpdb;
		$sub = $this->find( $id );
		if ( ! $sub || in_array( $sub['status'], array( 'cancelled', 'expired' ), true ) ) {
			return;
		}
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = %s, next_payment_at = NULL, cancel_at_period_end = 0, cancelled_at = %s, updated_at = %s WHERE id = %d AND status = %s", $status, self::now(), self::now(), $id, $sub['status'] ) );
		if ( ! $changed ) {
			return;
		}
		$this->add_note( $id, $note );
		// An unpaid renewal order goes with it.
		if ( $sub['renewal_order_id'] ) {
			$renewal = $this->orders->find( (int) $sub['renewal_order_id'] );
			if ( $renewal && 'pending' === $renewal['status'] ) {
				$this->orders->set_status( (int) $renewal['id'], 'cancelled', __( 'Subscription ended.', 'zestcart' ) );
			}
		}
		$this->drop_switch_order( $sub, __( 'Subscription ended.', 'zestcart' ) );
		if ( $email && 'cancelled' === $status ) {
			$order = (int) ( $sub['renewal_order_id'] ?? 0 ) ? (int) $sub['renewal_order_id'] : (int) $sub['parent_order_id'];
			if ( $order ) {
				zestcart()->emails->queue( 'subscription_cancelled', $order, array( 'subscription' => $this->find( $id ) ) );
				zestcart()->emails->queue( 'subscription_cancelled_admin', $order, array( 'subscription' => $this->find( $id ) ) );
			}
		}
		/**
		 * Fires when a subscription is cancelled or expires.
		 *
		 * @param int    $id     Subscription ID.
		 * @param string $status cancelled|expired.
		 */
		do_action( 'zestcart_subscription_ended', $id, $status );
	}

	// ---- The hourly runner ----

	/**
	 * Does what's due: reminders, renewals, scheduled cancellations, expiries and
	 * unpaid renewals past the grace period. Returns counts.
	 *
	 * @param int|null $now Unix time (tests pass a future time).
	 * @return array<string, int>
	 */
	public function run( ?int $now = null ): array {
		global $wpdb;
		$t           = self::table();
		$now         = $now ?? time();
		$this->clock = $now;
		$at          = gmdate( 'Y-m-d H:i:s', $now );
		$s           = self::settings();
		$done        = array(
			'reminded'  => 0,
			'renewed'   => 0,
			'cancelled' => 0,
			'expired'   => 0,
			'lapsed'    => 0,
			'retried'   => 0,
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// 1. Cancel-at-period-end that reached its date.
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'active' AND cancel_at_period_end = 1 AND next_payment_at <= %s LIMIT 200", $at ) ) as $id ) {
			$this->end( (int) $id, 'cancelled', __( 'Cancelled at the end of the paid period, as asked.', 'zestcart' ), true );
			++$done['cancelled'];
		}

		// 2. Fixed-length plans that ran their course.
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'active' AND next_payment_at IS NULL AND end_at <= %s LIMIT 200", $at ) ) as $id ) {
			$this->end( (int) $id, 'expired', __( 'All payments made; the subscription has ended.', 'zestcart' ), false );
			++$done['expired'];
		}

		// 3. Renewals due.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, next_payment_at FROM {$t} WHERE status = 'active' AND cancel_at_period_end = 0 AND next_payment_at <= %s ORDER BY next_payment_at LIMIT 100", $at ), ARRAY_A ) as $row ) {
			// Claim it first so two overlapping runs can't both bill it.
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'on-hold', updated_at = %s WHERE id = %d AND status = 'active' AND next_payment_at = %s", $at, $row['id'], $row['next_payment_at'] ) );
			if ( $claimed && ! is_wp_error( $this->renew( (int) $row['id'] ) ) ) {
				++$done['renewed'];
			}
		}

		// 4. Reminders before a payment (trials ending, renewals coming up).
		if ( $s['reminder_days'] > 0 ) {
			$until = gmdate( 'Y-m-d H:i:s', $now + $s['reminder_days'] * DAY_IN_SECONDS );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, next_payment_at FROM {$t} WHERE status = 'active' AND cancel_at_period_end = 0 AND next_payment_at > %s AND next_payment_at <= %s AND ( reminded_for IS NULL OR reminded_for <> next_payment_at ) LIMIT 200", $at, $until ), ARRAY_A ) as $row ) {
				$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET reminded_for = next_payment_at WHERE id = %d AND next_payment_at = %s AND ( reminded_for IS NULL OR reminded_for <> next_payment_at )", $row['id'], $row['next_payment_at'] ) );
				$sub     = $claimed ? $this->find( (int) $row['id'] ) : null;
				$order   = $sub ? (int) $sub['parent_order_id'] : 0;
				if ( $sub && $order ) {
					zestcart()->emails->queue( 'subscription_reminder', $order, array( 'subscription' => $sub ) );
					++$done['reminded'];
				}
			}
		}

		// 5. Retry declined saved-card renewals that are due another go.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, retry_at FROM {$t} WHERE status = 'on-hold' AND retry_at IS NOT NULL AND retry_at <= %s LIMIT 100", $at ), ARRAY_A ) as $row ) {
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET retry_at = NULL WHERE id = %d AND retry_at = %s", $row['id'], $row['retry_at'] ) );
			$sub     = $claimed ? $this->find( (int) $row['id'] ) : null;
			$order   = $sub && $sub['renewal_order_id'] ? $this->orders->find( (int) $sub['renewal_order_id'] ) : null;
			if ( $sub && $order && in_array( $order['status'], array( 'pending', 'failed' ), true ) && $sub['_token'] ) {
				$this->charge( $sub, (int) $order['id'], $sub['failed_attempts'] + 1 );
				++$done['retried'];
			}
		}

		// 6. Renewals not paid within the grace period (counted from the due date, which stays set while on hold).
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - $s['grace_days'] * DAY_IN_SECONDS );
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT s.id FROM {$t} s JOIN {$wpdb->prefix}zestcart_orders o ON o.id = s.renewal_order_id WHERE s.status = 'on-hold' AND o.status IN ('pending','failed') AND s.next_payment_at <= %s LIMIT 200", $cutoff ) ) as $id ) {
			/* translators: %d: days. */
			$this->end( (int) $id, 'cancelled', sprintf( _n( 'The renewal wasn’t paid within %d day.', 'The renewal wasn’t paid within %d days.', $s['grace_days'], 'zestcart' ), $s['grace_days'] ), true );
			++$done['lapsed'];
		}
		// phpcs:enable
		$this->clock = null;
		return $done;
	}

	/**
	 * Creates the renewal order for a claimed (on-hold) subscription and asks for payment.
	 *
	 * @param int $id Subscription ID.
	 * @return int|WP_Error Renewal order ID.
	 */
	public function renew( int $id ) {
		global $wpdb;
		$sub = $this->find( $id );
		if ( ! $sub || 'on-hold' !== $sub['status'] ) {
			return $this->not_now();
		}
		$r         = $sub['recurring'];
		$price     = (int) $sub['price'];
		$qty       = (int) $sub['quantity'];
		$line      = array(
			'key'           => 'sub' . $id,
			'product_id'    => $sub['product_id'],
			'variant_id'    => $sub['variant_id'],
			'name'          => $sub['name'],
			'variant_label' => trim( $sub['variant_label'] . ( '' !== $sub['variant_label'] ? ' · ' : '' ) . $sub['summary'] ),
			'sku'           => null,
			'image'         => null,
			'quantity'      => $qty,
			'unit_price'    => $price,
			'line_total'    => $price * $qty,
			'discount'      => 0,
			'tax'           => (int) ( $r['line_tax'] ?? 0 ),
		);
		$header    = array(
			'customer_id'     => $sub['customer_id'],
			'email'           => $sub['email'],
			'currency'        => $sub['currency'],
			'totals'          => array(
				'subtotal' => (int) ( $r['subtotal'] ?? $price * $qty ),
				'discount' => 0,
				'shipping' => (int) ( $r['shipping'] ?? 0 ),
				'tax'      => (int) ( $r['tax'] ?? 0 ),
				'total'    => (int) ( $r['total'] ?? $price * $qty ),
			),
			'payment_method'  => $sub['payment_method'],
			'shipping_method' => (string) ( $r['shipping_method'] ?? '' ),
			'tax_lines'       => (array) ( $r['tax_lines'] ?? array() ),
			'coupons'         => array(),
			'fields'          => array(),
			'created_via'     => 'renewal',
		);
		$addresses = array( 'billing' => (array) $sub['billing'] );
		if ( is_array( $sub['shipping'] ) && $sub['shipping'] ) {
			$addresses['shipping'] = $sub['shipping'];
		}

		// Subscription saver: a percentage off this payment, for as many payments as offered.
		$saver = (array) ( $r['saver'] ?? array() );
		if ( (int) ( $saver['left'] ?? 0 ) > 0 ) {
			$pct                           = max( 0, min( 90, (int) $saver['percent'] ) ) / 100;
			$off                           = (int) round( (int) $header['totals']['subtotal'] * $pct );
			$old_tax                       = (int) $line['tax'];
			$line['tax']                   = (int) round( $old_tax * ( 1 - $pct ) );
			$included                      = (int) $header['totals']['total'] === (int) $header['totals']['subtotal'] + (int) $header['totals']['shipping'];
			$header['totals']['discount'] += $off;
			$header['totals']['tax']      -= $old_tax - $line['tax'];
			$header['totals']['total']     = max( 0, (int) $header['totals']['total'] - $off - ( $included ? 0 : $old_tax - $line['tax'] ) );
			$line['discount']              = $off;
			$saver['left']                 = (int) $saver['left'] - 1;
			$r['saver']                    = $saver;
		}
		// A plan switch's adjustment for the rest of the last period: extra as its own line, credit as a discount.
		$lines  = array( $line );
		$adjust = (int) ( $r['adjustment'] ?? 0 );
		if ( $adjust > 0 ) {
			$lines[]                       = array(
				'key'           => 'sub' . $id . 'switch',
				'product_id'    => null,
				'variant_id'    => null,
				'name'          => __( 'Plan change for the rest of the last period', 'zestcart' ),
				'variant_label' => '',
				'sku'           => null,
				'image'         => null,
				'quantity'      => 1,
				'unit_price'    => $adjust,
				'line_total'    => $adjust,
				'discount'      => 0,
				'tax'           => 0,
			);
			$header['totals']['subtotal'] += $adjust;
			$header['totals']['total']    += $adjust;
		} elseif ( $adjust < 0 ) {
			$credit                        = min( -$adjust, (int) $header['totals']['subtotal'] );
			$header['totals']['discount'] += $credit;
			$header['totals']['total']     = max( 0, (int) $header['totals']['total'] - $credit );
		}
		/**
		 * Filters a renewal order before it's created (e.g. to apply a loyalty discount).
		 *
		 * @param array $header Order header.
		 * @param array $line   The one line.
		 * @param array $sub    Subscription.
		 */
		$header = (array) apply_filters( 'zestcart_subscription_renewal_data', $header, $line, $sub );
		$order  = $this->orders->create( $header, $lines, $addresses );
		$t      = self::table();
		if ( is_wp_error( $order ) ) {
			// Usually out of stock. Keep it active and try again tomorrow; after the grace period it lapses.
			$fails = $sub['failed_attempts'] + 1;
			$s     = self::settings();
			if ( $fails > $s['grace_days'] ) {
				$this->end( $id, 'cancelled', __( 'Couldn’t create the renewal order for too long.', 'zestcart' ), true );
				return $order;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'active', failed_attempts = %d, next_payment_at = %s, updated_at = %s WHERE id = %d", $fails, gmdate( 'Y-m-d H:i:s', $this->time() + DAY_IN_SECONDS ), self::now(), $id ) );
			/* translators: %s: reason. */
			$this->add_note( $id, sprintf( __( 'Couldn’t create the renewal order: %s Trying again tomorrow.', 'zestcart' ), $order->get_error_message() ) );
			return $order;
		}
		$order_id = (int) $order['id'];
		$this->orders->update_meta( $order_id, self::RENEWAL_META, (string) $id );
		if ( 0 !== $adjust || isset( $r['saver'] ) ) {
			unset( $r['adjustment'] );
			if ( isset( $r['saver'] ) && (int) $r['saver']['left'] <= 0 ) {
				unset( $r['saver'] );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $t, array( 'recurring' => wp_json_encode( $r ) ), array( 'id' => $id ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$t,
			array(
				'renewal_order_id' => $order_id,
				'updated_at'       => self::now(),
			),
			array( 'id' => $id )
		);
		/* translators: %s: order number. */
		$this->add_note( $id, sprintf( __( 'Renewal order #%s created; waiting for payment.', 'zestcart' ), $order['number'] ) );

		/**
		 * Fires with each new renewal order. Gateways that can charge a saved payment method
		 * pay it here (call zestcart()->orders->payment_complete()); otherwise the customer
		 * gets the payment link.
		 *
		 * @param array $order Renewal order.
		 * @param array $sub   Subscription.
		 */
		do_action( 'zestcart_subscription_renewal_order', $order, $this->find( $id ) );

		$after = $this->orders->find( $order_id );
		if ( $after && null === $after['paid_at'] ) {
			$fresh = (array) $this->find( $id );
			if ( ! $fresh['_token'] || 'none' === $this->charge( $fresh, $order_id, 1 ) ) {
				zestcart()->emails->queue( 'subscription_renewal_due', $order_id, array( 'subscription' => $fresh ) );
			}
		}
		return $order_id;
	}

	/**
	 * The order a saved-card charge is in progress for (so our own "failed" status change
	 * isn't handled twice).
	 *
	 * @var int
	 */
	private int $charging = 0;

	/**
	 * The runner's "now" while it runs (tests pass a future time), so retries are
	 * scheduled from the same clock the runner checks them against.
	 *
	 * @var int|null
	 */
	private ?int $clock = null;

	/**
	 * Current Unix time for scheduling.
	 */
	private function time(): int {
		return $this->clock ?? time();
	}

	/**
	 * Charges the saved payment method for a renewal order.
	 *
	 * @param array<string, mixed> $sub      Subscription (with _token).
	 * @param int                  $order_id Renewal order.
	 * @param int                  $attempt  Attempt number (1, 2, 3).
	 * @return string paid | pending | failed | none (no usable gateway: send the link instead).
	 */
	private function charge( array $sub, int $order_id, int $attempt ): string {
		$token   = $sub['_token'];
		$gateway = $token ? zestcart()->gateways->get( (string) $token['gateway'] ) : null;
		$order   = $this->orders->find( $order_id );
		if ( ! $gateway || ! $gateway->enabled() || ! $order || ! $gateway->can_save_payment_method( (int) $order['total'], (string) $order['currency'] ) ) {
			if ( $token ) {
				/* translators: %s: card. */
				$this->add_note( (int) $sub['id'], sprintf( __( 'Couldn’t charge %s automatically (the payment method is switched off); sent the payment link instead.', 'zestcart' ), $token['label'] ) );
			}
			return 'none';
		}
		$this->charging = $order_id;
		$result         = $gateway->charge_renewal( $order, (array) $token['data'], $attempt );
		$status         = (string) $result['status'];
		if ( 'paid' === $status ) {
			$this->orders->add_note( $order_id, __( 'Renewal charged to the saved payment method.', 'zestcart' ) );
			$this->orders->payment_complete( $order_id, (string) ( $result['reference'] ?? '' ) );
		} elseif ( 'pending' === $status ) {
			/* translators: %s: card. */
			$this->add_note( (int) $sub['id'], sprintf( __( 'Charging %s; waiting for the provider to confirm.', 'zestcart' ), $token['label'] ) );
			if ( ! empty( $result['reference'] ) ) {
				$this->orders->update_meta( $order_id, '_renewal_charge', (string) $result['reference'] );
			}
		} else {
			if ( 'failed' !== ( $order['status'] ) ) {
				$this->orders->set_status( $order_id, 'failed', __( 'The saved payment method was declined.', 'zestcart' ) );
			}
			$this->charge_failed( (int) $sub['id'], $order_id, (string) ( $result['message'] ?? '' ) );
		}
		$this->charging = 0;
		return $status;
	}

	/**
	 * A saved-card renewal was declined: note it, schedule a retry (after 1 day, then
	 * 3 more), and email the payment link on the first failure and when retries run out.
	 *
	 * @param int    $id       Subscription ID.
	 * @param int    $order_id Renewal order.
	 * @param string $message  Provider's reason, for the customer.
	 */
	private function charge_failed( int $id, int $order_id, string $message ): void {
		global $wpdb;
		$sub = $this->find( $id );
		if ( ! $sub ) {
			return;
		}
		$attempt = $sub['failed_attempts'] + 1;
		$waits   = array(
			1 => DAY_IN_SECONDS,
			2 => 3 * DAY_IN_SECONDS,
		);
		$retry   = isset( $waits[ $attempt ] ) ? gmdate( 'Y-m-d H:i:s', $this->time() + $waits[ $attempt ] ) : null;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'failed_attempts' => $attempt,
				'retry_at'        => $retry,
				'updated_at'      => self::now(),
			),
			array( 'id' => $id )
		);
		$why = '' !== $message ? $message : __( 'declined', 'zestcart' );
		$this->add_note(
			$id,
			$retry
				/* translators: 1: attempt number, 2: reason, 3: date. */
				? sprintf( __( 'Automatic payment %1$d failed (%2$s). Trying again on %3$s.', 'zestcart' ), $attempt, $why, self::date( $retry ) )
				/* translators: 1: attempt number, 2: reason. */
				: sprintf( __( 'Automatic payment %1$d failed (%2$s). No more automatic tries; the customer has the payment link.', 'zestcart' ), $attempt, $why )
		);
		if ( 1 === $attempt || null === $retry ) {
			zestcart()->emails->queue(
				'subscription_renewal_due',
				$order_id,
				array(
					'subscription' => $this->find( $id ),
					'card_failed'  => '' !== $message ? $message : __( 'Your bank declined the payment.', 'zestcart' ),
				)
			);
		}
	}

	/**
	 * Bills now instead of waiting for the date (store only).
	 *
	 * @param int    $id Subscription ID.
	 * @param string $by Who.
	 * @return int|WP_Error Renewal order ID.
	 */
	public function renew_now( int $id, string $by ) {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'on-hold', next_payment_at = %s, updated_at = %s WHERE id = %d AND status = 'active'", self::now(), self::now(), $id ) );
		if ( ! $claimed ) {
			return $this->find( $id ) ? $this->not_now() : $this->missing();
		}
		/* translators: %s: who. */
		$this->add_note( $id, sprintf( __( 'Renewed early by %s.', 'zestcart' ), $by ) );
		return $this->renew( $id );
	}

	// ---- Subscription saver ----

	/**
	 * The offer shown when this customer goes to cancel, or null: the saver is on, the
	 * subscription is active and paid for, and it hasn't taken the offer before.
	 *
	 * @param array<string, mixed> $sub Subscription.
	 * @return array{percent: int, payments: int}|null
	 */
	public function saver_offer( array $sub ): ?array {
		$s = self::settings();
		if ( ! $s['saver_enabled'] || 'active' !== $sub['status'] || ! empty( $sub['cancel_at_period_end'] ) || ! empty( $sub['recurring']['saver_used'] ) || (int) $sub['price'] <= 0 ) {
			return null;
		}
		return array(
			'percent'  => $s['saver_percent'],
			'payments' => $s['saver_payments'],
		);
	}

	/**
	 * The customer takes the offer: the discount applies to their next payments.
	 *
	 * @param int $id Subscription.
	 * @return array<string, mixed>|WP_Error
	 */
	public function accept_saver( int $id ) {
		global $wpdb;
		$sub   = $this->find( $id );
		$offer = $sub ? $this->saver_offer( $sub ) : null;
		if ( ! $sub || ! $offer ) {
			return new WP_Error( 'zestcart_no_offer', __( 'This offer isn’t available any more.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$r               = $sub['recurring'];
		$r['saver']      = array(
			'percent' => $offer['percent'],
			'left'    => $offer['payments'],
		);
		$r['saver_used'] = true;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'recurring'  => wp_json_encode( $r ),
				'updated_at' => self::now(),
			),
			array( 'id' => $id )
		);
		/* translators: 1: percent, 2: number of payments. */
		$this->add_note( $id, sprintf( _n( 'Stayed after the cancellation offer: %1$d%% off the next %2$d payment.', 'Stayed after the cancellation offer: %1$d%% off the next %2$d payments.', $offer['payments'], 'zestcart' ), $offer['percent'], $offer['payments'] ) );

		/**
		 * Fires when a customer takes the offer instead of cancelling.
		 *
		 * @param int   $id    Subscription ID.
		 * @param array $offer percent, payments.
		 */
		do_action( 'zestcart_subscription_saved', $id, $offer );
		return (array) $this->find( $id );
	}

	// ---- Switching plans ----

	/**
	 * Plans this subscription can switch to: the other variants of its product (for example
	 * Plan: Basic / Pro / Business). Each comes with its new price and the one-off adjustment
	 * for the rest of the current period, added to (or taken off) the next payment.
	 *
	 * @param array<string, mixed> $sub Subscription.
	 * @return array<int, array{variant_id: int, label: string, price: int, adjustment: int}>
	 */
	public function switch_options( array $sub ): array {
		if ( 'active' !== $sub['status'] || ! empty( $sub['cancel_at_period_end'] ) || ! $sub['product_id'] || ! $sub['variant_id'] || $sub['renewal_order_id'] ) {
			return array();
		}
		$p = zestcart()->products->find( (int) $sub['product_id'] );
		if ( ! $p || 'active' !== $p['status'] || 'variable' !== $p['type'] || empty( $p['subscription']['enabled'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $p['variants'] as $v ) {
			if ( (int) $v['id'] === (int) $sub['variant_id'] || null === $v['price'] || 'out_of_stock' === $v['stock_status'] ) {
				continue;
			}
			$price = $this->in_currency( (int) $v['price'], $sub );
			$out[] = array(
				'variant_id' => (int) $v['id'],
				'label'      => implode( ' / ', array_map( 'strval', (array) $v['attributes'] ) ),
				'price'      => $price,
				'adjustment' => $this->proration( $sub, $price ),
			);
		}
		return $out;
	}

	/**
	 * A price in the store currency → the subscription's currency, at its own rate.
	 *
	 * @param int                  $minor Store-currency amount.
	 * @param array<string, mixed> $sub   Subscription.
	 */
	private function in_currency( int $minor, array $sub ): int {
		global $wpdb;
		$base = Currencies::base();
		if ( $sub['currency'] === $base ) {
			return $minor;
		}
		$t    = self::table();
		$rate = (float) $wpdb->get_var( $wpdb->prepare( "SELECT exchange_rate FROM {$t} WHERE id = %d", (int) $sub['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rate = $rate > 0 ? $rate : 1.0;
		return (int) round( $minor / ( 10 ** Currencies::decimals( $base ) ) * $rate * ( 10 ** Currencies::decimals( (string) $sub['currency'] ) ) );
	}

	/**
	 * The one-off difference for the rest of the current period: positive is added to the
	 * next payment, negative comes off it. Nothing during a free trial.
	 *
	 * @param array<string, mixed> $sub       Subscription.
	 * @param int                  $new_price New price per unit.
	 */
	public function proration( array $sub, int $new_price ): int {
		$next = $sub['next_payment_at'] ? (int) strtotime( (string) $sub['next_payment_at'] ) : 0;
		$now  = $this->time();
		if ( ! $next || $next <= $now || ( $sub['trial_end_at'] && (int) strtotime( (string) $sub['trial_end_at'] ) > $now ) ) {
			return 0;
		}
		$days   = array(
			'day'   => 1,
			'week'  => 7,
			'month' => 30.4375,
			'year'  => 365.25,
		);
		$length = max( 1, (int) $sub['plan']['interval'] ) * ( $days[ $sub['plan']['period'] ] ?? 30.4375 ) * DAY_IN_SECONDS;
		$left   = min( 1.0, ( $next - $now ) / $length );
		return (int) round( ( $new_price - (int) $sub['price'] ) * (int) $sub['quantity'] * $left );
	}

	/**
	 * Switches to another variant of the same product. The new price applies from the next
	 * payment, which also carries the adjustment for the rest of this period.
	 *
	 * @param int    $id         Subscription.
	 * @param int    $variant_id New variant.
	 * @param string $by         Who switched (for the note).
	 * @param int    $paid_with  The order that already paid the difference (customer upgrades), or 0
	 *                           to add it to (or take it off) the next payment.
	 * @return array<string, mixed>|WP_Error The subscription.
	 */
	public function switch_to( int $id, int $variant_id, string $by, int $paid_with = 0 ) {
		global $wpdb;
		$sub = $this->find( $id );
		if ( ! $sub ) {
			return $this->not_now();
		}
		$option = null;
		foreach ( $this->switch_options( $sub ) as $o ) {
			if ( $o['variant_id'] === $variant_id ) {
				$option = $o;
			}
		}
		if ( ! $option ) {
			return new WP_Error( 'zestcart_cannot_switch', __( 'That plan isn’t available for this subscription right now.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$r               = $sub['recurring'];
		$qty             = (int) $sub['quantity'];
		$old_sub         = (int) ( $r['subtotal'] ?? (int) $sub['price'] * $qty );
		$new_sub         = $option['price'] * $qty;
		$factor          = $old_sub > 0 ? $new_sub / $old_sub : 1.0;
		$old_ltax        = (int) ( $r['line_tax'] ?? 0 );
		$new_ltax        = (int) round( $old_ltax * $factor );
		$included        = (int) ( $r['total'] ?? 0 ) === $old_sub + (int) ( $r['shipping'] ?? 0 );
		$r['subtotal']   = $new_sub;
		$r['line_tax']   = $new_ltax;
		$r['tax']        = (int) ( $r['tax'] ?? 0 ) - $old_ltax + $new_ltax;
		$r['total']      = (int) ( $r['total'] ?? 0 ) - $old_sub + $new_sub + ( $included ? 0 : $new_ltax - $old_ltax );
		$r['adjustment'] = (int) ( $r['adjustment'] ?? 0 ) + ( $paid_with ? 0 : $option['adjustment'] );
		unset( $r['switch_order'] );
		if ( ! empty( $r['tax_lines'] ) && $old_ltax > 0 ) {
			foreach ( $r['tax_lines'] as &$tl ) {
				$tl['amount'] = (int) round( (int) ( $tl['amount'] ?? 0 ) * $new_ltax / $old_ltax );
			}
			unset( $tl );
		}
		$from = '' !== $sub['variant_label'] ? $sub['variant_label'] : $sub['name'];
		$t    = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$t,
			array(
				'variant_id'    => $variant_id,
				'variant_label' => $option['label'],
				'price'         => $option['price'],
				'recurring'     => wp_json_encode( $r ),
				'updated_at'    => self::now(),
			),
			array( 'id' => $id )
		);
		$adj = $paid_with ? 0 : $option['adjustment'];
		$this->add_note(
			$id,
			$paid_with
				? sprintf(
					/* translators: 1: old plan, 2: new plan, 3: who, 4: order number. */
					__( 'Switched from %1$s to %2$s by %3$s. The difference for the rest of this period was paid with order #%4$s.', 'zestcart' ),
					$from,
					$option['label'],
					$by,
					(string) ( $this->orders->find( $paid_with )['number'] ?? $paid_with )
				)
				: ( 0 === $adj
				/* translators: 1: old plan, 2: new plan, 3: who. */
				? sprintf( __( 'Switched from %1$s to %2$s by %3$s.', 'zestcart' ), $from, $option['label'], $by )
				: sprintf(
					/* translators: 1: old plan, 2: new plan, 3: who, 4: amount, e.g. +₹250.00 or −₹100.00. */
					__( 'Switched from %1$s to %2$s by %3$s. Next payment adjusted by %4$s for the rest of this period.', 'zestcart' ),
					$from,
					$option['label'],
					$by,
					( $adj > 0 ? '+' : '−' ) . Money::format( abs( $adj ), (string) $sub['currency'] )
				) )
		);

		/**
		 * Fires after a subscription switches plan.
		 *
		 * @param int   $id     Subscription ID.
		 * @param array $option variant_id, label, price, adjustment.
		 * @param array $before The subscription before the switch.
		 */
		do_action( 'zestcart_subscription_switched', $id, $option, $sub );
		return (array) $this->find( $id );
	}

	/**
	 * A customer's plan change. A cheaper plan (or the same price) switches now, and the credit
	 * for the rest of this period comes off the next payment. A dearer plan is paid for first:
	 * an order for the difference for the rest of this period, charged to the saved payment
	 * method when there is one. The plan changes when that order is paid, so cancelling after
	 * an upgrade never leaves the difference unpaid. An unpaid upgrade order is cancelled like
	 * any unpaid order, and a newer choice replaces it.
	 *
	 * @param int    $id         Subscription.
	 * @param int    $variant_id New variant.
	 * @param string $by         Who (for the notes).
	 * @return array{subscription: array<string, mixed>, pay_url: string}|WP_Error pay_url is set while the upgrade waits for payment.
	 */
	public function request_switch( int $id, int $variant_id, string $by ) {
		global $wpdb;
		$sub = $this->find( $id );
		if ( ! $sub ) {
			return $this->not_now();
		}
		$option = null;
		foreach ( $this->switch_options( $sub ) as $o ) {
			if ( $o['variant_id'] === $variant_id ) {
				$option = $o;
			}
		}
		if ( ! $option ) {
			return new WP_Error( 'zestcart_cannot_switch', __( 'That plan isn’t available for this subscription right now.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$this->drop_switch_order( $sub, __( 'Replaced by a newer plan choice.', 'zestcart' ) );
		if ( $option['adjustment'] <= 0 ) {
			$done = $this->switch_to( $id, $variant_id, $by );
			return is_wp_error( $done ) ? $done : array(
				'subscription' => $done,
				'pay_url'      => '',
			);
		}

		$adj   = (int) $option['adjustment'];
		$order = $this->orders->create(
			array(
				'customer_id'     => $sub['customer_id'],
				'email'           => $sub['email'],
				'currency'        => $sub['currency'],
				'totals'          => array(
					'subtotal' => $adj,
					'discount' => 0,
					'shipping' => 0,
					'tax'      => 0,
					'total'    => $adj,
				),
				'payment_method'  => $sub['payment_method'],
				'shipping_method' => '',
				'tax_lines'       => array(),
				'coupons'         => array(),
				'fields'          => array(),
				'created_via'     => 'subscription_switch',
			),
			array(
				array(
					'key'           => 'sub' . $id . 'switch',
					'product_id'    => null,
					'variant_id'    => null,
					/* translators: %s: new plan. */
					'name'          => sprintf( __( 'Change to %s for the rest of this period', 'zestcart' ), $option['label'] ),
					'variant_label' => (string) $sub['name'],
					'sku'           => null,
					'image'         => null,
					'quantity'      => 1,
					'unit_price'    => $adj,
					'line_total'    => $adj,
					'discount'      => 0,
					'tax'           => 0,
				),
			),
			array( 'billing' => (array) $sub['billing'] )
		);
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$order_id = (int) $order['id'];
		$this->orders->update_meta(
			$order_id,
			self::SWITCH_META,
			(string) wp_json_encode(
				array(
					'subscription' => $id,
					'variant_id'   => $variant_id,
					'by'           => $by,
				)
			)
		);
		$this->orders->update_meta( $order_id, self::SWITCH_META . '_for', (string) $id );
		$r                 = $sub['recurring'];
		$r['switch_order'] = $order_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'recurring'  => wp_json_encode( $r ),
				'updated_at' => self::now(),
			),
			array( 'id' => $id )
		);
		$this->add_note(
			$id,
			sprintf(
				/* translators: 1: new plan, 2: who, 3: amount, 4: order number. */
				__( 'Change to %1$s asked for by %2$s. It applies once order #%4$s (%3$s for the rest of this period) is paid.', 'zestcart' ),
				$option['label'],
				$by,
				Money::format( $adj, (string) $sub['currency'] ),
				$order['number']
			)
		);

		// A saved card pays it straight away; otherwise (or if it's declined) the customer pays on the checkout page.
		$token   = $sub['_token'];
		$gateway = $token ? zestcart()->gateways->get( (string) $token['gateway'] ) : null;
		if ( $token && $gateway && $gateway->enabled() && $gateway->can_save_payment_method( $adj, (string) $sub['currency'] ) ) {
			$result = $gateway->charge_renewal( $order, (array) $token['data'], 1 );
			if ( 'paid' === $result['status'] ) {
				$this->orders->add_note( $order_id, __( 'Charged to the saved payment method.', 'zestcart' ) );
				$this->orders->payment_complete( $order_id, (string) ( $result['reference'] ?? '' ) );
			} elseif ( 'pending' === $result['status'] ) {
				$this->orders->add_note( $order_id, __( 'Charging the saved payment method; waiting for the provider to confirm.', 'zestcart' ) );
				return array(
					'subscription' => (array) $this->find( $id ),
					'pay_url'      => '',
				);
			} else {
				/* translators: %s: provider's reason. */
				$this->orders->add_note( $order_id, sprintf( __( 'The saved payment method was declined: %s', 'zestcart' ), (string) ( $result['message'] ?? '' ) ) );
			}
		}
		$after = $this->orders->find( $order_id );
		return array(
			'subscription' => (array) $this->find( $id ),
			'pay_url'      => $after && null === $after['paid_at'] ? \ZestCart\Frontend\PaymentReturn::pay_url( $after ) : '',
		);
	}

	/**
	 * An upgrade order was paid: make the switch it paid for. If the subscription or plan changed
	 * in the meantime (cancelled, replaced by another choice), the store is told to refund it.
	 *
	 * @param int                  $order_id Order.
	 * @param array<string, mixed> $request  subscription, variant_id, by.
	 */
	private function switch_paid( int $order_id, array $request ): void {
		$order = $this->orders->find( $order_id );
		// Paid for real (cash on delivery moves to processing before payment), and only once.
		if ( ! $order || null === $order['paid_at'] || '' !== (string) $this->orders->meta( $order_id, self::SWITCH_META . '_done' ) ) {
			return;
		}
		$this->orders->update_meta( $order_id, self::SWITCH_META . '_done', '1' );
		$id   = (int) ( $request['subscription'] ?? 0 );
		$sub  = $this->find( $id );
		$done = $sub && (int) ( $sub['recurring']['switch_order'] ?? 0 ) === $order_id
			? $this->switch_to( $id, (int) ( $request['variant_id'] ?? 0 ), (string) ( $request['by'] ?? __( 'the customer', 'zestcart' ) ), $order_id )
			: null;
		if ( ! is_array( $done ) ) {
			$note = __( 'This order paid for a plan change that can no longer be made (the subscription or the plan changed in the meantime). Refund it.', 'zestcart' );
			$this->orders->add_note( $order_id, $note );
			if ( $sub ) {
				$this->add_note( $id, $note );
			}
		}
	}

	/**
	 * Cancels a subscription's unpaid upgrade order, if it has one.
	 *
	 * @param array<string, mixed> $sub  Subscription.
	 * @param string               $note Why (order note).
	 */
	private function drop_switch_order( array $sub, string $note ): void {
		global $wpdb;
		$order_id = (int) ( $sub['recurring']['switch_order'] ?? 0 );
		if ( ! $order_id ) {
			return;
		}
		$order = $this->orders->find( $order_id );
		if ( $order && null === $order['paid_at'] && in_array( $order['status'], array( 'pending', 'failed', 'on-hold' ), true ) ) {
			$this->orders->set_status( $order_id, 'cancelled', $note );
		}
		$r = $sub['recurring'];
		unset( $r['switch_order'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table(), array( 'recurring' => wp_json_encode( $r ) ), array( 'id' => (int) $sub['id'] ) );
	}

	// ---- Notes and helpers ----

	/**
	 * Adds a timeline note.
	 *
	 * @param int    $id   Subscription ID.
	 * @param string $note Text.
	 */
	public function add_note( int $id, string $note ): void {
		global $wpdb;
		$user = wp_get_current_user();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table( 'subscription_notes' ),
			array(
				'subscription_id' => $id,
				'note'            => $note,
				'author'          => $user->exists() ? $user->display_name : __( 'System', 'zestcart' ),
				'created_at'      => self::now(),
			)
		);
	}

	/**
	 * A stored UTC datetime as a date in the store's format and timezone.
	 *
	 * @param string $utc UTC datetime.
	 */
	public static function date( string $utc ): string {
		return wp_date( (string) get_option( 'date_format' ), (int) strtotime( $utc . ' UTC' ) );
	}

	/**
	 * Not found.
	 */
	private function missing(): WP_Error {
		return new WP_Error( 'zestcart_not_found', __( 'Subscription not found.', 'zestcart' ), array( 'status' => 404 ) );
	}

	/**
	 * Wrong state for that change.
	 */
	private function not_now(): WP_Error {
		return new WP_Error( 'zestcart_subscription_state', __( 'That can’t be done to this subscription right now.', 'zestcart' ), array( 'status' => 409 ) );
	}
}
