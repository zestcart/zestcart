<?php
/**
 * Releases orders that were never paid.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Card and wallet payments create a Pending order (holding its stock) before
 * the shopper reaches the provider's page. Shoppers who wander off would
 * otherwise lock that stock forever, so every 15 minutes this cancels Pending
 * orders older than the store's hold time ("Hold stock for unpaid orders").
 */
final class UnpaidOrders {

	public const HOOK = 'zestcart_cancel_unpaid_orders';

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
		add_filter( 'cron_schedules', array( self::class, 'schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes is intentional.
		add_action( self::HOOK, array( $this, 'cron' ) );
		// Scheduling reads cron_schedules (translated labels), so wait for `init`.
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Schedules the cleanup if it isn't already.
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'zestcart_15min', self::HOOK );
		}
	}

	/**
	 * Adds a 15-minute cron interval.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function schedule( array $schedules ): array {
		$schedules['zestcart_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (ZestCart)', 'zestcart' ),
		);
		return $schedules;
	}

	/**
	 * Cron callback.
	 */
	public function cron(): void {
		$this->run();
	}

	/**
	 * Cancels overdue Pending orders.
	 *
	 * @return int Orders cancelled.
	 */
	public function run(): int {
		global $wpdb;
		$minutes = max( 10, (int) zestcart()->settings->get( 'hold_unpaid_minutes' ) );
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS );
		$table   = $wpdb->prefix . 'zestcart_orders';

		// Not renewal orders: their payment link stays open for the subscription's grace period, and
		// the subscription runner cancels them (and the subscription) when that runs out.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'pending' AND created_via NOT IN ('admin','renewal') AND created_at < %s ORDER BY id LIMIT 100", $table, $cutoff ) );

		foreach ( $ids as $id ) {
			/* translators: %d: minutes. */
			$this->orders->set_status( (int) $id, 'cancelled', sprintf( __( 'Not paid within %d minutes, so the items were released.', 'zestcart' ), $minutes ) );
		}

		// Bank transfers wait in On hold. Only when the store set a time limit, and never an order
		// that's on hold for another reason (a payment held for review).
		$days    = (int) zestcart()->settings->get( 'hold_bank_transfer_days' );
		$on_hold = array();
		if ( $days > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$on_hold = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'on-hold' AND payment_method = 'bank_transfer' AND paid_at IS NULL AND created_via <> 'admin' AND created_at < %s ORDER BY id LIMIT 100", $table, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
			foreach ( $on_hold as $id ) {
				/* translators: %d: days. */
				$this->orders->set_status( (int) $id, 'cancelled', sprintf( _n( 'The bank transfer didn’t arrive within %d day, so the items were released.', 'The bank transfer didn’t arrive within %d days, so the items were released.', $days, 'zestcart' ), $days ) );
			}
		}
		return count( $ids ) + count( $on_hold );
	}

	/**
	 * Removes the scheduled event (plugin deactivation).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
