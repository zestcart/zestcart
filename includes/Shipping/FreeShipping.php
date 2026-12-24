<?php
/**
 * Free shipping.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Free, optionally only above an order amount.
 */
final class FreeShipping extends MethodType {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'free_shipping';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Free shipping', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Free, for every order or only above an amount.', 'zestcart' );
	}

	/**
	 * Fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'min_amount' => array(
				'type'  => 'money',
				'label' => __( 'Free on orders of at least', 'zestcart' ),
				'help'  => __( 'Leave empty to make it free for every order. Uses the order subtotal after discounts.', 'zestcart' ),
			),
		);
	}

	/**
	 * Rate.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param array<string, mixed> $package  Package.
	 * @return array{cost: int, description?: string}|null
	 */
	public function rate( array $settings, array $package ): ?array {
		$min = $settings['min_amount'] ?? null;
		if ( null !== $min && '' !== $min && (int) $package['subtotal'] < (int) $min ) {
			return null;
		}
		return array( 'cost' => 0 );
	}
}
