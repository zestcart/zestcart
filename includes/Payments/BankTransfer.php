<?php
/**
 * Built-in offline payment method.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Direct bank transfer: the order waits on hold until the money arrives.
 */
final class BankTransfer extends Gateway {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'bank_transfer';
	}

	/**
	 * Default title.
	 */
	protected function default_title(): string {
		return __( 'Bank transfer', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Pay directly into our bank account. Your order ships once the payment clears.', 'zestcart' );
	}

	/**
	 * Settings.
	 *
	 * @return array<string, array{type: string, label: string, help?: string, default?: mixed, required?: bool}>
	 */
	public function fields(): array {
		return array(
			'details' => array(
				'type'     => 'textarea',
				'label'    => __( 'Your bank details', 'zestcart' ),
				'default'  => '',
				'required' => true,
				'help'     => __( 'Account name, bank, account number and IFSC / SWIFT / IBAN. Shown after checkout with the order number as the payment reference.', 'zestcart' ),
			),
		);
	}

	/**
	 * Puts the order on hold and tells the shopper how to pay.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array{status: string, note: string, instructions?: string}
	 */
	public function process( array $order ): array {
		return array(
			'status'       => 'on-hold',
			'note'         => __( 'Awaiting bank transfer. Mark as paid once the money arrives.', 'zestcart' ),
			/* translators: 1: order number, 2: bank account details. */
			'instructions' => sprintf( __( "Use order number %1\$s as the payment reference.\n\n%2\$s", 'zestcart' ), $order['number'], trim( (string) $this->option( 'details' ) ) ),
		);
	}
}
