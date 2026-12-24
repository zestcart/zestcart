<?php
/**
 * Webhooks: tell other systems (accounting, a warehouse, Zapier, your own app) when something
 * happens in the store, by POSTing signed JSON to their URL.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Webhooks;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Rest\SettingsController;

defined( 'ABSPATH' ) || exit;

/**
 * Webhooks live in one option; each event becomes one row per subscribed webhook in
 * zestcart_webhook_deliveries, sent in the background by WP-Cron and retried on failure
 * (after 1 min, 5 min, 30 min, 2 h and 12 h). A webhook whose deliveries keep failing for good
 * is turned off.
 *
 * Every request carries:
 * - X-ZestCart-Topic: e.g. order.paid
 * - X-ZestCart-Delivery: the delivery's ID (the same on retries, so receivers can skip repeats)
 * - X-ZestCart-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>" with the secret>
 *
 * Body: { id, topic, created_at, store, data }.
 */
final class Webhooks {

	public const OPTION = 'zestcart_webhooks';

	public const HOOK = 'zestcart_webhooks_run';

	/** Topics a webhook can follow. */
	public const TOPICS = array(
		'order.created',
		'order.paid',
		'order.status_changed',
		'order.refunded',
		'order.shipped',
		'product.saved',
		'product.deleted',
		'stock.low',
		'stock.out',
		'customer.registered',
		'subscription.activated',
		'subscription.renewed',
		'subscription.ended',
	);

	/**
	 * Topics webhooks can follow: the built-in ones plus any an add-on adds.
	 *
	 * @return string[]
	 */
	public static function topics(): array {
		/**
		 * Filters the topics webhooks can follow. Add your own, then send them with Webhooks::dispatch().
		 *
		 * @param string[] $topics Topics, e.g. order.paid.
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'zestcart_webhook_topics', self::TOPICS ) ) ) );
	}

	/** Most webhooks. */
	public const MAX = 20;

	/** Seconds to wait before each retry. */
	private const RETRIES = array( 60, 300, 1800, 7200, 43200 );

	/** Deliveries failing for good in a row before a webhook is turned off. */
	private const DISABLE_AFTER = 5;

	/** Days to keep delivery logs. */
	private const KEEP_DAYS = 30;

	/**
	 * Delivery log table.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_webhook_deliveries';
	}

	// ── Setup ──────────────────────────────────────────────────────────

	/**
	 * Listens for store events and runs the queue.
	 */
	public static function init(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'zestcart_order_created', self::order_listener( 'order.created' ) );
		add_action( 'zestcart_order_paid', self::order_listener( 'order.paid' ) );
		add_action( 'zestcart_order_status_changed', self::order_listener( 'order.status_changed' ), 20, 3 );
		add_action( 'zestcart_order_refunded', self::order_listener( 'order.refunded' ), 20, 3 );
		add_action( 'zestcart_order_shipped', self::order_listener( 'order.shipped' ), 20, 2 );
		add_action(
			'zestcart_product_saved',
			static function ( $id ) {
				self::dispatch( 'product.saved', static fn() => array( 'product' => zestcart()->products->find( (int) $id ) ) );
			},
			20
		);
		add_action(
			'zestcart_product_deleted',
			static function ( $id ) {
				self::dispatch( 'product.deleted', static fn() => array( 'product' => array( 'id' => (int) $id ) ) );
			},
			20
		);
		add_action( 'zestcart_low_stock', self::stock_listener( 'stock.low' ), 20, 3 );
		add_action( 'zestcart_out_of_stock', self::stock_listener( 'stock.out' ), 20, 2 );
		add_action(
			'zestcart_customer_registered',
			static function ( $user_id, $customer_id ) {
				self::dispatch( 'customer.registered', static fn() => array( 'customer' => zestcart()->customers->find( (int) $customer_id ) ) );
			},
			20,
			2
		);
		add_action( 'zestcart_subscription_activated', self::subscription_listener( 'subscription.activated' ), 20 );
		add_action( 'zestcart_subscription_renewed', self::subscription_listener( 'subscription.renewed' ), 20, 2 );
		add_action( 'zestcart_subscription_ended', self::subscription_listener( 'subscription.ended' ), 20, 2 );
	}

	/**
	 * A listener for an order action.
	 *
	 * @param string $topic Topic.
	 */
	public static function order_listener( string $topic ): callable {
		return static function ( $id, ...$extra ) use ( $topic ): void {
			self::dispatch( $topic, static fn() => self::order_payload( (int) $id, $topic, $extra ) );
		};
	}

	/**
	 * A listener for a stock action.
	 *
	 * @param string $topic Topic.
	 */
	public static function stock_listener( string $topic ): callable {
		return static function ( $product_id, $variant_id, $quantity = 0 ) use ( $topic ): void {
			self::dispatch(
				$topic,
				static fn() => array(
					'product_id' => (int) $product_id,
					'variant_id' => $variant_id ? (int) $variant_id : null,
					'quantity'   => (int) $quantity,
					'name'       => (string) ( zestcart()->products->find( (int) $product_id )['name'] ?? '' ),
				)
			);
		};
	}

	/**
	 * A listener for a subscription action.
	 *
	 * @param string $topic Topic.
	 */
	public static function subscription_listener( string $topic ): callable {
		return static function ( $id, $extra = null ) use ( $topic ): void {
			self::dispatch(
				$topic,
				static function () use ( $id, $extra, $topic ) {
					$data = array( 'subscription' => zestcart()->subscriptions->find( (int) $id ) );
					if ( 'subscription.renewed' === $topic ) {
						$data['order_id'] = (int) $extra;
					} elseif ( 'subscription.ended' === $topic ) {
						$data['status'] = (string) $extra;
					}
					return $data;
				}
			);
		};
	}

	/**
	 * Keeps the runner off once the plugin is deactivated.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	// ── Webhooks ───────────────────────────────────────────────────────

	/**
	 * Every webhook.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, static fn( $w ) => is_array( $w ) && ! empty( $w['id'] ) ) ) : array();
	}

	/**
	 * One webhook, or null.
	 *
	 * @param string $id Webhook ID.
	 * @return array<string, mixed>|null
	 */
	public static function find( string $id ): ?array {
		foreach ( self::all() as $w ) {
			if ( $w['id'] === $id ) {
				return $w;
			}
		}
		return null;
	}

	/**
	 * Stores the list.
	 *
	 * @param array<int, array<string, mixed>> $hooks Webhooks.
	 */
	private static function store( array $hooks ): void {
		update_option( self::OPTION, array_values( $hooks ), false );
	}

	/**
	 * A new signing secret.
	 */
	private static function new_secret(): string {
		return 'whsec_' . wp_generate_password( 32, false );
	}

	/**
	 * Validates and creates or updates a webhook. A new one gets an ID and a secret.
	 *
	 * @param array<string, mixed> $input name, url, topics, enabled.
	 * @param string|null          $id    Webhook to update.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save( array $input, ?string $id = null ) {
		$current = null !== $id ? self::find( $id ) : null;
		if ( null !== $id && ! $current ) {
			return new WP_Error( 'zestcart_not_found', __( 'Webhook not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$errors = array();
		$name   = mb_substr( trim( sanitize_text_field( (string) ( $input['name'] ?? ( $current['name'] ?? '' ) ) ) ), 0, 80 );
		$url    = trim( (string) ( $input['url'] ?? ( $current['url'] ?? '' ) ) );
		$topics = array_values( array_intersect( self::topics(), array_map( 'strval', (array) ( $input['topics'] ?? ( $current['topics'] ?? array() ) ) ) ) );
		if ( '' === $name ) {
			$errors['name'] = __( 'Give the webhook a name, for example Accounting.', 'zestcart' );
		}
		if ( ! self::valid_url( $url ) ) {
			$errors['url'] = __( 'Enter a public https:// address.', 'zestcart' );
		}
		if ( ! $topics ) {
			$errors['topics'] = __( 'Choose at least one event.', 'zestcart' );
		}
		if ( null === $id && count( self::all() ) >= self::MAX ) {
			/* translators: %d: most webhooks. */
			$errors['url'] = sprintf( __( 'A store can have at most %d webhooks.', 'zestcart' ), self::MAX );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_webhook',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		$enabled = array_key_exists( 'enabled', $input ) ? (bool) $input['enabled'] : (bool) ( $current['enabled'] ?? true );
		$hook    = array_merge(
			$current ?? array(
				'id'         => strtolower( wp_generate_password( 12, false ) ),
				'secret'     => self::new_secret(),
				'created_at' => gmdate( 'c' ),
				'failures'   => 0,
				'disabled'   => '',
			),
			array(
				'name'    => $name,
				'url'     => esc_url_raw( $url ),
				'topics'  => $topics,
				'enabled' => $enabled,
			)
		);
		// Turning it back on starts its failure count again.
		if ( $enabled && empty( $current['enabled'] ) ) {
			$hook['failures'] = 0;
			$hook['disabled'] = '';
		}
		$list = self::all();
		if ( $current ) {
			foreach ( $list as $i => $w ) {
				if ( $w['id'] === $id ) {
					$list[ $i ] = $hook;
				}
			}
		} else {
			$list[] = $hook;
		}
		self::store( $list );
		return $hook;
	}

	/**
	 * Whether a URL can receive webhooks: https (http only for local development), and not a
	 * private or local address unless the site allows it (see `http_request_host_is_external`).
	 *
	 * @param string $url URL.
	 */
	public static function valid_url( string $url ): bool {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$local  = 'local' === wp_get_environment_type() || 'development' === wp_get_environment_type();
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $local ) ) {
			return false;
		}
		return (bool) wp_http_validate_url( $url );
	}

	/**
	 * Deletes a webhook and its delivery log.
	 *
	 * @param string $id Webhook ID.
	 */
	public static function delete( string $id ): bool {
		if ( ! self::find( $id ) ) {
			return false;
		}
		self::store( array_filter( self::all(), static fn( $w ) => $w['id'] !== $id ) );
		global $wpdb;
		$wpdb->delete( self::table(), array( 'webhook_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/**
	 * Gives a webhook a new secret (the old one stops working at once).
	 *
	 * @param string $id Webhook ID.
	 * @return array<string, mixed>|null
	 */
	public static function roll_secret( string $id ): ?array {
		$list = self::all();
		foreach ( $list as $i => $w ) {
			if ( $w['id'] === $id ) {
				$list[ $i ]['secret'] = self::new_secret();
				self::store( $list );
				return $list[ $i ];
			}
		}
		return null;
	}

	/**
	 * Updates a webhook's failure count after a delivery ends, turning it off after too many.
	 *
	 * @param string $id Webhook ID.
	 * @param bool   $ok Whether the delivery got through.
	 */
	private static function count_result( string $id, bool $ok ): void {
		$list = self::all();
		foreach ( $list as $i => $w ) {
			if ( $w['id'] !== $id ) {
				continue;
			}
			$failures = $ok ? 0 : (int) ( $w['failures'] ?? 0 ) + 1;
			if ( (int) ( $w['failures'] ?? 0 ) === $failures ) {
				return; // Nothing changed: skip the write.
			}
			$list[ $i ]['failures'] = $failures;
			if ( $failures >= self::DISABLE_AFTER ) {
				$list[ $i ]['enabled']  = false;
				$list[ $i ]['disabled'] = 'failing';
			}
			self::store( $list );
		}
	}

	// ── Events ─────────────────────────────────────────────────────────

	/**
	 * An order payload: the order (redact() removes its private key) and what happened.
	 *
	 * @param int               $id    Order ID.
	 * @param string            $topic Topic.
	 * @param array<int, mixed> $extra The action's other arguments.
	 * @return array<string, mixed>
	 */
	private static function order_payload( int $id, string $topic, array $extra ): array {
		$order = zestcart()->orders->find( $id );
		if ( $order ) {
			unset( $order['order_key'] );
		}
		$data = array( 'order' => $order );
		if ( 'order.status_changed' === $topic ) {
			$data['from'] = (string) ( $extra[0] ?? '' );
			$data['to']   = (string) ( $extra[1] ?? '' );
		} elseif ( 'order.refunded' === $topic ) {
			$data['amount'] = (int) ( $extra[0] ?? 0 );
			$data['reason'] = (string) ( $extra[1] ?? '' );
		} elseif ( 'order.shipped' === $topic ) {
			$data['shipment'] = $extra[0] ?? null;
		}
		return $data;
	}

	/**
	 * Keys never sent in a webhook, at any depth: saved payment methods and gateway credentials,
	 * and the secret parts of links (order keys, cart and download tokens) that would let the
	 * receiver act as the customer.
	 */
	private const SECRET_KEYS = array(
		'payment_token',
		'token',
		'order_key',
		'recovery_token',
		'secret',
		'client_secret',
		'secret_key',
		'api_key',
		'access_token',
		'refresh_token',
		'password',
		'card_number',
		'cvc',
		'cvv',
		'payment_method_id',
		'customer_reference',
		'pay_url',
	);

	/**
	 * Removes payment credentials, tokens and internal fields (keys starting with "_", such as a
	 * subscription's saved card `_token`) from webhook data, at any depth.
	 *
	 * @param array<mixed> $data Event data.
	 * @return array<mixed>
	 */
	public static function redact( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && ( str_starts_with( $key, '_' ) || in_array( strtolower( $key ), self::SECRET_KEYS, true ) ) ) {
				unset( $data[ $key ] );
				continue;
			}
			if ( is_array( $value ) ) {
				$data[ $key ] = self::redact( $value );
			}
		}
		return $data;
	}

	/**
	 * Same as redact(), for a stored JSON payload (deliveries queued by an older version may hold them).
	 *
	 * @param string $json Event data, JSON.
	 */
	private static function redact_json( string $json ): string {
		$data = json_decode( $json, true );
		return is_array( $data ) ? (string) wp_json_encode( self::redact( $data ) ) : $json;
	}

	/**
	 * Queues an event for every enabled webhook that follows its topic. The payload is built
	 * once, only when someone listens.
	 *
	 * @param string   $topic Topic.
	 * @param callable $build Returns the event's data.
	 * @return int Deliveries queued.
	 */
	public static function dispatch( string $topic, callable $build ): int {
		$hooks = array_filter( self::all(), static fn( $w ) => ! empty( $w['enabled'] ) && in_array( $topic, (array) $w['topics'], true ) );
		if ( ! $hooks ) {
			return 0;
		}
		/**
		 * Filters a webhook event's data before it's queued.
		 *
		 * @param array  $data  Event data.
		 * @param string $topic Topic, e.g. order.paid.
		 */
		$data = (array) apply_filters( 'zestcart_webhook_payload', (array) $build(), $topic );
		// Never send payment credentials or secret links, whatever a filter added.
		$data = self::redact( $data );
		global $wpdb;
		$now = current_time( 'mysql', true );
		foreach ( $hooks as $w ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				self::table(),
				array(
					'webhook_id'      => $w['id'],
					'topic'           => $topic,
					'payload'         => (string) wp_json_encode( $data ),
					'status'          => 'pending',
					'attempts'        => 0,
					'next_attempt_at' => $now,
					'created_at'      => $now,
				)
			);
		}
		self::schedule( time() );
		return count( $hooks );
	}

	/**
	 * Makes sure the runner fires by $when.
	 *
	 * @param int $when Unix time.
	 */
	private static function schedule( int $when ): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next && $next <= $when ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
		wp_schedule_single_event( $when, self::HOOK );
	}

	// ── Sending ────────────────────────────────────────────────────────

	/**
	 * Cron: sends what's due (a batch at a time), then schedules the next run.
	 */
	public static function run(): void {
		global $wpdb;
		$t = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$due = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE status = 'pending' AND next_attempt_at <= %s ORDER BY id LIMIT 25", current_time( 'mysql', true ) ) );
		foreach ( $due as $id ) {
			self::deliver( (int) $id );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
		$next = $wpdb->get_var( "SELECT MIN(next_attempt_at) FROM {$t} WHERE status = 'pending'" );
		// phpcs:enable
		if ( $next ) {
			self::schedule( max( time() + 1, (int) strtotime( $next . ' UTC' ) ) );
		}
	}

	/**
	 * The signature header for a body.
	 *
	 * @param string $body   Request body.
	 * @param string $secret Webhook secret.
	 * @param int    $time   Unix time.
	 */
	public static function signature( string $body, string $secret, int $time ): string {
		return 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $body, $secret );
	}

	/**
	 * POSTs a request and reports what came back.
	 *
	 * @param array<string, mixed> $hook  Webhook.
	 * @param string               $topic Topic.
	 * @param int                  $id    Delivery ID (0 for a test).
	 * @param string               $data  Event data, JSON.
	 * @param string               $when  When the event happened (UTC, MySQL format).
	 * @return array{ok: bool, code: int, body: string, ms: int, error: string}
	 */
	private static function post( array $hook, string $topic, int $id, string $data, string $when ): array {
		$body  = '{"id":' . $id . ',"topic":' . wp_json_encode( $topic ) . ',"created_at":' . wp_json_encode( gmdate( 'c', (int) strtotime( $when . ' UTC' ) ) ) . ',"store":' . wp_json_encode( home_url( '/' ) ) . ',"data":' . $data . '}';
		$time  = time();
		$start = microtime( true );
		$res   = wp_safe_remote_post(
			(string) $hook['url'],
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'ZestCart/' . ( defined( 'ZESTCART_VERSION' ) ? ZESTCART_VERSION : '1' ) . ' (webhooks; ' . home_url( '/' ) . ')',
				'headers'     => array(
					'Content-Type'         => 'application/json',
					'X-ZestCart-Topic'     => $topic,
					'X-ZestCart-Delivery'  => (string) $id,
					'X-ZestCart-Webhook'   => (string) $hook['id'],
					'X-ZestCart-Signature' => self::signature( $body, (string) $hook['secret'], $time ),
				),
				'body'        => $body,
			)
		);
		$ms    = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( is_wp_error( $res ) ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'body'  => '',
				'ms'    => $ms,
				'error' => $res->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		return array(
			'ok'    => $code >= 200 && $code < 300,
			'code'  => $code,
			'body'  => mb_substr( (string) wp_remote_retrieve_body( $res ), 0, 1000 ),
			'ms'    => $ms,
			'error' => '',
		);
	}

	/**
	 * Sends one delivery and records the result; schedules a retry if it failed.
	 *
	 * @param int $id Delivery ID.
	 * @return array<string, mixed>|null The result, or null when the delivery or its webhook is gone.
	 */
	public static function deliver( int $id ): ?array {
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A );
		$hook = $row ? self::find( (string) $row['webhook_id'] ) : null;
		if ( ! $row || ! $hook ) {
			return null;
		}
		$attempt = (int) $row['attempts'] + 1;
		$r       = self::post( $hook, (string) $row['topic'], $id, self::redact_json( (string) $row['payload'] ), (string) $row['created_at'] );
		$retry   = ! $r['ok'] && ! empty( $hook['enabled'] ) && isset( self::RETRIES[ $attempt - 1 ] );
		$status  = $r['ok'] ? 'delivered' : ( $retry ? 'pending' : 'failed' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$t,
			array(
				'status'          => $status,
				'attempts'        => $attempt,
				'response_code'   => $r['code'],
				'response_body'   => '' !== $r['error'] ? $r['error'] : $r['body'],
				'duration_ms'     => $r['ms'],
				'next_attempt_at' => $retry ? gmdate( 'Y-m-d H:i:s', time() + self::RETRIES[ $attempt - 1 ] ) : $row['next_attempt_at'],
				'delivered_at'    => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
		if ( 'pending' !== $status ) {
			self::count_result( (string) $hook['id'], $r['ok'] );
		}
		return array_merge( $r, array( 'status' => $status ) );
	}

	/**
	 * Sends a "ping" right away to check the URL and the receiver's signature check.
	 *
	 * @param string $id Webhook ID.
	 * @return array{ok: bool, code: int, body: string, ms: int, error: string}|null
	 */
	public static function test( string $id ): ?array {
		$hook = self::find( $id );
		if ( ! $hook ) {
			return null;
		}
		return self::post( $hook, 'ping', 0, (string) wp_json_encode( array( 'message' => 'Hello from ZestCart. Your webhook works.' ) ), current_time( 'mysql', true ) );
	}

	/**
	 * Puts a delivery back in the queue (Resend in the log).
	 *
	 * @param int $id Delivery ID.
	 */
	public static function retry( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = (bool) $wpdb->update(
			self::table(),
			array(
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
		if ( $ok ) {
			self::schedule( time() );
		}
		return $ok;
	}

	/**
	 * A webhook's deliveries, newest first.
	 *
	 * @param string $id   Webhook ID.
	 * @param int    $page Page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function deliveries( string $id, int $page = 1 ): array {
		global $wpdb;
		$t   = self::table();
		$per = 20;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE webhook_id = %s", $id ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE webhook_id = %s ORDER BY id DESC LIMIT %d OFFSET %d", $id, $per, ( max( 1, $page ) - 1 ) * $per ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => array_map(
				static fn( $r ) => array(
					'id'            => (int) $r['id'],
					'topic'         => (string) $r['topic'],
					'status'        => (string) $r['status'],
					'attempts'      => (int) $r['attempts'],
					'response_code' => (int) $r['response_code'],
					'response'      => (string) $r['response_body'],
					'duration_ms'   => (int) $r['duration_ms'],
					'payload'       => json_decode( self::redact_json( (string) $r['payload'] ), true ),
					'created_at'    => \ZestCart\Support\Time::iso( $r['created_at'] ),
					'next_attempt'  => 'pending' === $r['status'] ? \ZestCart\Support\Time::iso( $r['next_attempt_at'] ) : null,
				),
				$rows ?: array() // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			),
			'total' => $total,
		);
	}

	/**
	 * Webhooks for the admin: each with its last delivery's result.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function for_admin(): array {
		global $wpdb;
		$t = self::table();
		return array_map(
			static function ( $w ) use ( $wpdb, $t ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$last      = $wpdb->get_row( $wpdb->prepare( "SELECT status, response_code, created_at FROM {$t} WHERE webhook_id = %s AND status <> 'pending' ORDER BY id DESC LIMIT 1", $w['id'] ), ARRAY_A );
				$w['last'] = $last ? array(
					'status' => (string) $last['status'],
					'code'   => (int) $last['response_code'],
					'at'     => \ZestCart\Support\Time::iso( $last['created_at'] ),
				) : null;
				return $w;
			},
			self::all()
		);
	}

	// ── REST ───────────────────────────────────────────────────────────

	/**
	 * /webhook-endpoints routes (not /webhooks: that is where payment providers call in). Store managers only.
	 */
	public static function register_routes(): void {
		$can  = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		$ns   = SettingsController::NAMESPACE;
		$gone = static fn() => new WP_Error( 'zestcart_not_found', __( 'Webhook not found.', 'zestcart' ), array( 'status' => 404 ) );
		$body = array(
			'name'    => array( 'type' => 'string' ),
			'url'     => array( 'type' => 'string' ),
			'topics'  => array(
				'type'  => 'array',
				'items' => array(
					'type' => 'string',
					'enum' => self::topics(),
				),
			),
			'enabled' => array( 'type' => 'boolean' ),
		);
		register_rest_route(
			$ns,
			'/webhook-endpoints',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => new WP_REST_Response( self::for_admin() ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => static function ( WP_REST_Request $r ) {
						$saved = self::save( (array) $r->get_json_params() );
						return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved, 201 );
					},
					'permission_callback' => $can,
					'args'                => $body,
				),
			)
		);
		register_rest_route(
			$ns,
			'/webhook-endpoints/(?P<id>[a-z0-9]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => static function ( WP_REST_Request $r ) {
						$saved = self::save( (array) $r->get_json_params(), (string) $r['id'] );
						return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved );
					},
					'permission_callback' => $can,
					'args'                => $body,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => static fn( WP_REST_Request $r ) => self::delete( (string) $r['id'] ) ? new WP_REST_Response( array( 'deleted' => true ) ) : $gone(),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			$ns,
			'/webhook-endpoints/(?P<id>[a-z0-9]+)/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static function ( WP_REST_Request $r ) use ( $gone ) {
					$res = self::test( (string) $r['id'] );
					return null === $res ? $gone() : new WP_REST_Response( $res );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/webhook-endpoints/(?P<id>[a-z0-9]+)/secret',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static function ( WP_REST_Request $r ) use ( $gone ) {
					$hook = self::roll_secret( (string) $r['id'] );
					return null === $hook ? $gone() : new WP_REST_Response( $hook );
				},
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/webhook-endpoints/(?P<id>[a-z0-9]+)/deliveries',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn( WP_REST_Request $r ) => self::find( (string) $r['id'] ) ? new WP_REST_Response( self::deliveries( (string) $r['id'], max( 1, (int) $r['page'] ) ) ) : $gone(),
				'permission_callback' => $can,
				'args'                => array( 'page' => array( 'type' => 'integer' ) ),
			)
		);
		register_rest_route(
			$ns,
			'/webhook-endpoints/deliveries/(?P<delivery>\d+)/retry',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static fn( WP_REST_Request $r ) => self::retry( (int) $r['delivery'] ) ? new WP_REST_Response( array( 'queued' => true ) ) : new WP_Error( 'zestcart_not_found', __( 'Delivery not found.', 'zestcart' ), array( 'status' => 404 ) ),
				'permission_callback' => $can,
			)
		);
	}
}
