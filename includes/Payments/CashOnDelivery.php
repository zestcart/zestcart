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
 * Cash on delivery: the order is confirmed now and paid when it arrives.
 */
final class CashOnDelivery extends Gateway {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'cod';
	}

	/**
	 * Default title.
	 */
	protected function default_title(): string {
		return __( 'Cash on delivery', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Pay when your order arrives.', 'zestcart' );
	}

	/**
	 * Settings.
	 *
	 * @return array<string, array{type: string, label: string, help?: string, default?: mixed}>
	 */
	public function fields(): array {
		return array(
			'instructions' => array(
				'type'    => 'textarea',
				'label'   => __( 'Message on the confirmation page', 'zestcart' ),
				'default' => '',
				'help'    => __( 'For example: Please have the exact amount ready.', 'zestcart' ),
			),
		);
	}

	/**
	 * Confirms the order for fulfilment; payment is collected on delivery.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array{status: string, note: string, instructions?: string}
	 */
	public function process( array $order ): array {
		$instructions = trim( (string) $this->option( 'instructions' ) );
		return array(
			'status'       => 'processing',
			'note'         => __( 'Cash on delivery: collect payment when the order is delivered.', 'zestcart' ),
			'instructions' => '' !== $instructions ? $instructions : __( 'Please have the exact amount ready when your order arrives.', 'zestcart' ),
		);
	}
}
