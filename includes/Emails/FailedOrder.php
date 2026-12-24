<?php
/**
 * Email: Failed payment.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To you, when a customer’s payment is declined.
 */
final class FailedOrder extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'failed_order';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Failed payment', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To you, when a customer’s payment is declined.', 'zestcart' );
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
		return __( 'Payment failed for order #{order_number}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Payment failed for order #{order_number}', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'The customer’s payment didn’t go through. They kept their cart and can try again.', 'zestcart' );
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
