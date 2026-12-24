<?php
/**
 * Order statuses and allowed moves.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Order lifecycle.
 *
 * Pending orders become processing (paid), on-hold (awaiting payment), failed or cancelled.
 * On-hold becomes processing or cancelled. Processing becomes completed, on-hold, cancelled or refunded.
 * Completed can only be refunded. Failed can be reopened as pending. Cancelled and refunded are final.
 */
final class OrderStatus {

	/**
	 * Labels by status.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'pending'    => __( 'Pending payment', 'zestcart' ),
			'on-hold'    => __( 'On hold', 'zestcart' ),
			'processing' => __( 'Processing', 'zestcart' ),
			'completed'  => __( 'Completed', 'zestcart' ),
			'cancelled'  => __( 'Cancelled', 'zestcart' ),
			'refunded'   => __( 'Refunded', 'zestcart' ),
			'failed'     => __( 'Failed', 'zestcart' ),
		);
	}

	/**
	 * Where each status may move next.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function transitions(): array {
		return array(
			'pending'    => array( 'processing', 'on-hold', 'cancelled', 'failed' ),
			'on-hold'    => array( 'processing', 'cancelled' ),
			'processing' => array( 'completed', 'on-hold', 'cancelled', 'refunded' ),
			'completed'  => array( 'refunded' ),
			'failed'     => array( 'pending', 'cancelled' ),
			'cancelled'  => array(),
			'refunded'   => array(),
		);
	}

	/**
	 * Whether a move is allowed.
	 *
	 * @param string $from Current status.
	 * @param string $to   Target status.
	 */
	public static function can( string $from, string $to ): bool {
		return in_array( $to, self::transitions()[ $from ] ?? array(), true );
	}

	/**
	 * Statuses that hand stock back.
	 *
	 * @return array<int, string>
	 */
	public static function releases_stock(): array {
		return array( 'cancelled', 'refunded', 'failed' );
	}

	/**
	 * Statuses that count towards a customer's spend and the dashboard's sales.
	 *
	 * @return array<int, string>
	 */
	public static function counted(): array {
		return array( 'processing', 'completed', 'on-hold' );
	}
}
