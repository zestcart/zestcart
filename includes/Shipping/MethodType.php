<?php
/**
 * Shipping method type contract.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * A kind of shipping method (Flat rate, Free shipping…). Store owners add
 * instances of it to zones, each with its own settings. Like payment gateways,
 * a type declares its fields and ZestCart draws the settings UI, so courier
 * add-ons (live rates) need no admin code. Register more with the
 * `zestcart_shipping_method_types` filter.
 */
abstract class MethodType {

	/**
	 * Stable ID stored on method rows, e.g. "flat_rate".
	 */
	abstract public function id(): string;

	/**
	 * Name in the admin.
	 */
	abstract public function title(): string;

	/**
	 * One line explaining it, shown when adding a method.
	 */
	abstract public function description(): string;

	/**
	 * Settings fields (same field types as payment gateways; `money` holds minor units).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	abstract public function fields(): array;

	/**
	 * Price for a package, or null when this method can't be offered.
	 *
	 * @param array<string, mixed> $settings Saved settings for this method instance.
	 * @param array<string, mixed> $package  { lines, subtotal (minor units), quantity, weight, destination }.
	 * @return array{cost: int, description?: string}|null
	 */
	abstract public function rate( array $settings, array $package ): ?array;

	/**
	 * Every option this method offers for a package. A courier offers several services
	 * (Ground, Express…): return one entry each, with a `service` code and a `label`.
	 * By default it's the single price from rate().
	 *
	 * @since 0.1.7
	 * @param array<string, mixed> $settings Saved settings for this method instance.
	 * @param array<string, mixed> $package  See rate(); also `origin` (the store's address).
	 * @return array<int, array<string, mixed>> Each: cost (int, minor units), and optionally service, label, description.
	 */
	public function rates( array $settings, array $package ): array {
		$rate = $this->rate( $settings, $package );
		return null === $rate ? array() : array( $rate );
	}

	/**
	 * Definition for the admin UI.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$fields = array();
		foreach ( $this->fields() as $key => $field ) {
			$fields[] = array_merge(
				array(
					'key'      => $key,
					'help'     => '',
					'required' => false,
				),
				$field
			);
		}
		return array(
			'id'          => $this->id(),
			'title'       => $this->title(),
			'description' => $this->description(),
			'fields'      => $fields,
		);
	}
}
