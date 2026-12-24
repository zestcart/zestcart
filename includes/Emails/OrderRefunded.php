<?php
/**
 * Email: Refund.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, after any full or partial refund.
 */
final class OrderRefunded extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'order_refunded';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Refund', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, after any full or partial refund.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Refund for your {store_name} order #{order_number}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Your refund is on its way', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, we’ve issued a refund for your order.', 'zestcart' );
	}

	/**
	 * Extra content.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		$amount = \ZestCart\Support\Money::format( (int) ( $args['amount'] ?? $order['refunded_total'] ), (string) $order['currency'] );
		$text   = $amount;
		if ( '' !== trim( (string) ( $args['reason'] ?? '' ) ) ) {
			/* translators: %s: refund reason. */
			$text .= "\n" . sprintf( __( 'Reason: %s', 'zestcart' ), (string) $args['reason'] );
		}
		$text .= "\n" . __( 'How long it takes to reach you depends on how you paid.', 'zestcart' );
		return $t->callout( __( 'Refunded', 'zestcart' ), $text );
	}
}
