<?php
/**
 * Email: payment request.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, with a link to pay for an order the team created.
 */
final class PaymentRequest extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'payment_request';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Payment request', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when you create an order for them to pay online, or send the payment link again.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Pay for your {store_name} order #{order_number}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Your order is ready', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, here are the details of your order. Pay {order_total} securely online with the button below.', 'zestcart' );
	}

	/**
	 * Pay button.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		return $t->button( \ZestCart\Frontend\PaymentReturn::pay_url( $order ), __( 'Pay now', 'zestcart' ) );
	}
}
