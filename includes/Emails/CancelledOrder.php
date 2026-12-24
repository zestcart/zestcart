<?php
/**
 * Email: Cancelled order.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To you, when a paid or confirmed order is cancelled.
 */
final class CancelledOrder extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'cancelled_order';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Cancelled order', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To you, when a paid or confirmed order is cancelled.', 'zestcart' );
	}

	/**
	 * Goes to the store team.
	 */
	public function to_admin(): bool {
		return true;
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Order #{order_number} was cancelled', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Order #{order_number} was cancelled', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'This order was cancelled. Any stock it held is back on sale.', 'zestcart' );
	}

	/**
	 * Extra content.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		return $t->button( $this->admin_url( $order ), __( 'View order', 'zestcart' ) );
	}
}
