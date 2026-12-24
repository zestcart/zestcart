<?php
/**
 * Flat rate shipping.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * A fixed cost per order, plus an optional cost per item.
 */
final class FlatRate extends MethodType {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'flat_rate';
	}

	/**
	 * Title.
	 */
	public function title(): string {
		return __( 'Flat rate', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'A fixed price per order, optionally plus a price per item.', 'zestcart' );
	}

	/**
	 * Fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		$fields = array(
			'cost'          => array(
				'type'     => 'money',
				'label'    => __( 'Cost per order', 'zestcart' ),
				'required' => true,
			),
			'cost_per_item' => array(
				'type'  => 'money',
				'label' => __( 'Extra cost per item', 'zestcart' ),
				'help'  => __( 'Optional. Added once for every unit in the cart.', 'zestcart' ),
			),
		);
		// One extra cost per shipping class (Settings → Shipping → Shipping classes).
		foreach ( ShippingClasses::all() as $c ) {
			$fields[ 'class_' . $c['slug'] ] = array(
				'type'  => 'money',
				/* translators: %s: shipping class name, e.g. Bulky. */
				'label' => sprintf( __( 'Extra per item: %s', 'zestcart' ), $c['name'] ),
				/* translators: %s: shipping class name. */
				'help'  => sprintf( __( 'Optional. Added for every unit of a product in the %s class.', 'zestcart' ), $c['name'] ),
			);
		}
		return $fields;
	}

	/**
	 * Rate.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param array<string, mixed> $package  Package.
	 * @return array{cost: int}
	 */
	public function rate( array $settings, array $package ): array {
		$cost = (int) ( $settings['cost'] ?? 0 ) + (int) ( $settings['cost_per_item'] ?? 0 ) * (int) $package['quantity'];
		foreach ( (array) ( $package['lines'] ?? array() ) as $line ) {
			$class = (string) ( $line['shipping_class'] ?? '' );
			if ( '' !== $class && ! empty( $line['needs_shipping'] ) ) {
				$cost += (int) ( $settings[ 'class_' . $class ] ?? 0 ) * (int) ( $line['quantity'] ?? 0 );
			}
		}
		return array( 'cost' => $cost );
	}
}
