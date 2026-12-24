<?php
/**
 * Local pickup.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Customer collects the order.
 */
final class LocalPickup extends MethodType {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'local_pickup';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Local pickup', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'The customer collects the order from you.', 'zestcart' );
	}

	/**
	 * Fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'cost'    => array(
				'type'  => 'money',
				'label' => __( 'Cost', 'zestcart' ),
				'help'  => __( 'Usually free. Leave empty for free.', 'zestcart' ),
			),
			'address' => array(
				'type'  => 'textarea',
				'label' => __( 'Pickup address and hours', 'zestcart' ),
				'help'  => __( 'Shown at checkout under this option.', 'zestcart' ),
			),
		);
	}

	/**
	 * Rate.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param array<string, mixed> $package  Package.
	 * @return array{cost: int, description: string}
	 */
	public function rate( array $settings, array $package ): array {
		return array(
			'cost'        => (int) ( $settings['cost'] ?? 0 ),
			'description' => trim( (string) ( $settings['address'] ?? '' ) ),
		);
	}
}
