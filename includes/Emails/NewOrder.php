<?php
/**
 * Email: New order.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To you, when an order is paid or awaiting bank transfer.
 */
final class NewOrder extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'new_order';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'New order', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To you, when an order is paid or awaiting bank transfer.', 'zestcart' );
	}

	/**
	 * Goes to the store team.
	 */
	public function to_admin(): bool {
		return true;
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
		return __( 'New order #{order_number} · {order_total}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'New order #{order_number}', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( '{customer_first_name} just placed an order.', 'zestcart' );
	}

	/**
	 * Extra content.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		$html = '';
		if ( '' !== trim( (string) $order['customer_note'] ) ) {
			$html .= $t->callout( __( 'Note from the customer', 'zestcart' ), (string) $order['customer_note'] );
		}
		$name  = trim( (string) ( $order['billing']['first_name'] ?? '' ) . ' ' . (string) ( $order['billing']['last_name'] ?? '' ) );
		$html .= $t->paragraph(
			/* translators: 1: customer name, 2: email. */
			sprintf( __( 'Customer: %1$s · %2$s', 'zestcart' ), '' !== $name ? $name : '—', (string) $order['email'] )
		);
		$gateway = zestcart()->gateways->get( (string) $order['payment_method'] );
		/* translators: %s: payment method. */
		$html .= $t->paragraph( sprintf( __( 'Payment: %s', 'zestcart' ), $gateway ? $gateway->title() : (string) $order['payment_method'] ) );
		return $html . $t->button( $this->admin_url( $order ), __( 'View order', 'zestcart' ) );
	}
}
