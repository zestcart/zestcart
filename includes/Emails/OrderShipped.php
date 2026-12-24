<?php
/**
 * Email: Order shipped.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, when you add a shipment with a tracking number.
 */
final class OrderShipped extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'order_shipped';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Order shipped', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when you add a tracking number to their order.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Your {store_name} order #{order_number} is on its way', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Your order is on its way', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, good news: your order has been shipped.', 'zestcart' );
	}

	/**
	 * Carrier, tracking number and a Track button.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details: shipment.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		$s = (array) ( $args['shipment'] ?? array() );
		if ( ! $s ) {
			// Preview and test emails.
			$s = array(
				'carrier_name' => 'Delhivery',
				'number'       => 'ZC123456789IN',
				'url'          => 'https://www.delhivery.com/track-v2/package/ZC123456789IN',
			);
		}
		/* translators: 1: carrier, 2: tracking number. */
		$out = $t->callout( __( 'Tracking', 'zestcart' ), sprintf( __( '%1$s · %2$s', 'zestcart' ), (string) ( $s['carrier_name'] ?? '' ), (string) ( $s['number'] ?? '' ) ) );
		if ( '' !== (string) ( $s['url'] ?? '' ) ) {
			$out .= $t->button( (string) $s['url'], __( 'Track your parcel', 'zestcart' ) );
		}
		return $out . $t->order_table( $order );
	}
}
