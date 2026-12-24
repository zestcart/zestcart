<?php
/**
 * Built-in shipping method types.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Registry of shipping method types.
 */
final class MethodTypes {

	/**
	 * Types by ID.
	 *
	 * @var array<string, MethodType>|null
	 */
	private ?array $types = null;

	/**
	 * All types.
	 *
	 * @return array<string, MethodType>
	 */
	public function all(): array {
		if ( null === $this->types ) {
			/**
			 * Filters shipping method types. Add your MethodType instance.
			 *
			 * @param array<int, mixed> $types Types. Anything that isn't a MethodType is ignored.
			 */
			$list        = apply_filters( 'zestcart_shipping_method_types', array( new FlatRate(), new FreeShipping(), new LocalPickup() ) );
			$this->types = array();
			foreach ( $list as $type ) {
				if ( $type instanceof MethodType ) {
					$this->types[ $type->id() ] = $type;
				}
			}
		}
		return $this->types;
	}

	/**
	 * One type.
	 *
	 * @param string $id Type ID.
	 */
	public function get( string $id ): ?MethodType {
		return $this->all()[ $id ] ?? null;
	}
}
