<?php
/**
 * Email: Note to customer.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, when you add an order note marked “Send to customer”.
 */
final class CustomerNote extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'customer_note';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Note to customer', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when you add an order note marked “Send to customer”.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'A note about your {store_name} order #{order_number}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'A note about your order', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, we’ve added a note to your order:', 'zestcart' );
	}

	/**
	 * Extra content.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		return $t->callout( __( 'Note', 'zestcart' ), (string) ( $args['note'] ?? '' ) ) . $t->button( $this->order_url( $order ), __( 'View your order', 'zestcart' ) );
	}
}
