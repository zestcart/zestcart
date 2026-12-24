<?php
/**
 * Email: Order complete.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, when you mark their order complete.
 */
final class OrderCompleted extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'order_completed';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Order complete', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when you mark their order complete.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Your {store_name} order #{order_number} is complete', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Your order is complete', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, your order is complete. Thanks for shopping with us.', 'zestcart' );
	}

	/**
	 * Extra content.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		$files = $t->downloads( zestcart()->downloads->for_order( (int) $order['id'] ) );
		return $files . $t->button( $this->order_url( $order ), __( 'View your order', 'zestcart' ) );
	}
}
