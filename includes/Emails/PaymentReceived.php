<?php
/**
 * Email: Payment received.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, when payment arrives for an order that was waiting for it (e.g. bank transfer).
 */
final class PaymentReceived extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'payment_received';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Payment received', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when payment arrives for an order that was waiting for it (e.g. bank transfer).', 'zestcart' );
	}

	/**
	 * Once per order.
	 */
	public function once(): bool {
		return true;
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'We’ve received your payment for order #{order_number}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Payment received', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, thank you. Your payment has arrived and we’re getting your order ready.', 'zestcart' );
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
