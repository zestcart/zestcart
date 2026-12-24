<?php
/**
 * Email: Order confirmation.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, when their order is paid or awaiting bank transfer.
 */
final class OrderConfirmation extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'order_confirmation';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Order confirmation', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when their order is paid or awaiting bank transfer.', 'zestcart' );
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
		return __( 'Your {store_name} order #{order_number}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Thanks for your order', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, we’ve received your order and we’ll let you know when it’s on its way.', 'zestcart' );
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
		$html  = '';
		if ( 'on-hold' === $order['status'] && '' !== (string) ( $order['payment_instructions'] ?? '' ) ) {
			$html .= $t->callout( __( 'How to pay', 'zestcart' ), (string) $order['payment_instructions'] );
		}
		return $files . $html . $t->button( $this->order_url( $order ), __( 'View your order', 'zestcart' ) );
	}
}
