<?php
/**
 * How many of a product a shopper may buy in one order.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Minimum, maximum and "sold in multiples of" for a product or one of its variants.
 * A variant's own value wins; blank falls back to the product's.
 *
 * Allowed quantities are the multiples of `step` from `min` up to `max`. The cart and
 * checkout enforce them, and the storefront quantity box follows them.
 */
final class QuantityRules {

	/**
	 * The rules for a product, or for one of its variants.
	 *
	 * @param array<string, mixed>      $product Product.
	 * @param array<string, mixed>|null $variant Variant, for products with variants.
	 * @return array{min: int, max: int|null, step: int}
	 */
	public static function for( array $product, ?array $variant = null ): array {
		$pick = static function ( string $field ) use ( $product, $variant ): ?int {
			$value = $variant[ $field ] ?? null;
			if ( null === $value ) {
				$value = $product[ $field ] ?? null;
			}
			return null === $value ? null : (int) $value;
		};
		return self::normalise( $pick( 'quantity_min' ), $pick( 'quantity_max' ), $pick( 'quantity_step' ) );
	}

	/**
	 * Consistent rules from raw values: min is a multiple of step, max too (rounded down).
	 *
	 * @param int|null $min  Minimum, or null for none.
	 * @param int|null $max  Maximum per order, or null for none.
	 * @param int|null $step Sold in multiples of, or null for 1.
	 * @return array{min: int, max: int|null, step: int}
	 */
	public static function normalise( ?int $min, ?int $max, ?int $step ): array {
		$step = max( 1, (int) $step );
		$min  = (int) ( ceil( max( 1, (int) $min ) / $step ) * $step );
		if ( null !== $max ) {
			$max = max( $min, intdiv( max( 0, $max ), $step ) * $step );
		}
		return array(
			'min'  => $min,
			'max'  => $max,
			'step' => $step,
		);
	}

	/**
	 * Whether the product has any rule beyond "1 or more".
	 *
	 * @param array{min: int, max: int|null, step: int} $rules Rules.
	 */
	public static function any( array $rules ): bool {
		return $rules['min'] > 1 || null !== $rules['max'] || $rules['step'] > 1;
	}

	/**
	 * The largest quantity that can be bought: the rule's maximum or the stock, whichever is lower,
	 * as a multiple of the step. Null for no limit.
	 *
	 * @param array{min: int, max: int|null, step: int} $rules Rules.
	 * @param int|null                                  $stock Units in stock, or null when not limited.
	 */
	public static function ceiling( array $rules, ?int $stock ): ?int {
		$max = $rules['max'];
		if ( null !== $stock ) {
			$max = null === $max ? $stock : min( $max, $stock );
		}
		return null === $max ? null : intdiv( max( 0, $max ), $rules['step'] ) * $rules['step'];
	}

	/**
	 * Why a quantity isn't allowed, for the shopper; null when it is.
	 *
	 * @param int                                       $quantity Quantity.
	 * @param array{min: int, max: int|null, step: int} $rules    Rules.
	 * @param string                                    $name     Product name.
	 */
	public static function problem( int $quantity, array $rules, string $name ): ?string {
		if ( $rules['step'] > 1 && 0 !== $quantity % $rules['step'] ) {
			/* translators: 1: product name, 2: pack size, e.g. 12. */
			return sprintf( __( '%1$s is sold in packs of %2$d. Choose a multiple of %2$d.', 'zestcart' ), $name, $rules['step'] );
		}
		if ( $quantity < $rules['min'] ) {
			/* translators: 1: product name, 2: minimum quantity. */
			return sprintf( __( 'The minimum order for %1$s is %2$d.', 'zestcart' ), $name, $rules['min'] );
		}
		if ( null !== $rules['max'] && $quantity > $rules['max'] ) {
			/* translators: 1: maximum quantity, 2: product name. */
			return sprintf( __( 'You can buy at most %1$d of %2$s per order.', 'zestcart' ), $rules['max'], $name );
		}
		return null;
	}

	/**
	 * The nearest allowed quantity to the one asked for, within the ceiling; null when none fits
	 * (the stock is below the minimum).
	 *
	 * @param int                                       $quantity Quantity asked for.
	 * @param array{min: int, max: int|null, step: int} $rules    Rules.
	 * @param int|null                                  $ceiling  From ceiling().
	 */
	public static function fit( int $quantity, array $rules, ?int $ceiling ): ?int {
		$qty = (int) ( ceil( max( $quantity, $rules['min'] ) / $rules['step'] ) * $rules['step'] );
		if ( null !== $ceiling && $qty > $ceiling ) {
			$qty = $ceiling;
		}
		return $qty >= $rules['min'] ? $qty : null;
	}

	/**
	 * A short note for the product page, e.g. "Sold in packs of 12" or "Minimum 3, up to 10 per order".
	 *
	 * @param array{min: int, max: int|null, step: int} $rules Rules.
	 */
	public static function note( array $rules ): string {
		$parts = array();
		if ( $rules['step'] > 1 ) {
			/* translators: %d: pack size. */
			$parts[] = sprintf( __( 'Sold in packs of %d', 'zestcart' ), $rules['step'] );
		}
		if ( $rules['min'] > $rules['step'] ) {
			/* translators: %d: minimum quantity. */
			$parts[] = sprintf( __( 'Minimum %d', 'zestcart' ), $rules['min'] );
		}
		if ( null !== $rules['max'] ) {
			/* translators: %d: maximum quantity. */
			$parts[] = sprintf( __( 'Up to %d per order', 'zestcart' ), $rules['max'] );
		}
		return implode( ' · ', $parts );
	}
}
