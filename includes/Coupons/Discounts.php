<?php
/**
 * Coupon rules and discount maths.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Coupons;

use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Checks whether a coupon can be used and works out the discount per line.
 *
 * - percent:       that percentage off each eligible line.
 * - fixed_cart:    one amount, spread across eligible lines in proportion to their value.
 * - fixed_product: that amount off each eligible unit.
 *
 * Coupons apply in the order they were added, each to what's left after the
 * previous ones, and never take a line below zero. Discounts come off before tax.
 */
final class Discounts {

	/**
	 * A coupon with its money amounts (fixed discounts, minimum spend) in another currency.
	 *
	 * @param array<string, mixed> $coupon   Coupon (amounts in the store currency).
	 * @param string               $currency ISO code.
	 * @return array<string, mixed>
	 */
	public static function in_currency( array $coupon, string $currency ): array {
		if ( \ZestCart\Support\Currencies::base() === $currency ) {
			return $coupon;
		}
		if ( 'percent' !== $coupon['type'] ) {
			$coupon['amount'] = \ZestCart\Support\Currencies::convert( (int) $coupon['amount'], $currency );
		}
		if ( null !== $coupon['minimum_spend'] ) {
			$coupon['minimum_spend'] = \ZestCart\Support\Currencies::convert( (int) $coupon['minimum_spend'], $currency );
		}
		return $coupon;
	}

	/**
	 * Why a coupon can't be used right now, or null if it can.
	 *
	 * @param array<string, mixed>             $coupon Coupon.
	 * @param array<int, array<string, mixed>> $lines  Cart lines (product_id, line_total).
	 * @param string                           $currency Currency.
	 */
	public static function problem( array $coupon, array $lines, string $currency ): ?string {
		switch ( $coupon['state'] ) {
			case 'disabled':
				return __( 'This coupon isn’t valid.', 'zestcart' );
			case 'expired':
				return __( 'This coupon has expired.', 'zestcart' );
			case 'scheduled':
				return __( 'This coupon isn’t active yet.', 'zestcart' );
			case 'used_up':
				return __( 'This coupon has been used up.', 'zestcart' );
		}
		if ( ! self::eligible( $coupon, $lines ) ) {
			return __( 'This coupon doesn’t apply to anything in your cart.', 'zestcart' );
		}
		$subtotal = (int) array_sum( array_column( $lines, 'line_total' ) );
		if ( null !== $coupon['minimum_spend'] && $subtotal < $coupon['minimum_spend'] ) {
			/* translators: %s: minimum amount. */
			return sprintf( __( 'Spend at least %s to use this coupon.', 'zestcart' ), Money::format( (int) $coupon['minimum_spend'], $currency ) );
		}
		return null;
	}

	/**
	 * Keys of lines the coupon applies to.
	 *
	 * @param array<string, mixed>             $coupon Coupon.
	 * @param array<int, array<string, mixed>> $lines  Lines.
	 * @return array<int, string>
	 */
	public static function eligible( array $coupon, array $lines ): array {
		$keys = array();
		foreach ( $lines as $line ) {
			$pid = (int) $line['product_id'];
			if ( $coupon['product_ids'] && ! in_array( $pid, $coupon['product_ids'], true ) ) {
				continue;
			}
			if ( in_array( $pid, $coupon['excluded_product_ids'], true ) ) {
				continue;
			}
			$keys[] = (string) $line['key'];
		}
		return $keys;
	}

	/**
	 * Applies coupons in order.
	 *
	 * @param array<int, array<string, mixed>> $coupons Coupons (already checked).
	 * @param array<int, array<string, mixed>> $lines   Lines with key, product_id, quantity, line_total.
	 * @return array{lines: array<string, int>, coupons: array<string, int>, free_shipping: bool}
	 *   lines: discount per line key; coupons: discount per code.
	 */
	public static function apply( array $coupons, array $lines ): array {
		$left   = array();
		$qty    = array();
		$result = array(
			'lines'         => array(),
			'coupons'       => array(),
			'free_shipping' => false,
		);
		foreach ( $lines as $line ) {
			$left[ $line['key'] ]            = (int) $line['line_total'];
			$qty[ $line['key'] ]             = (int) $line['quantity'];
			$result['lines'][ $line['key'] ] = 0;
		}

		foreach ( $coupons as $coupon ) {
			$keys  = array_values( array_filter( self::eligible( $coupon, $lines ), static fn( $k ) => $left[ $k ] > 0 ) );
			$taken = array_fill_keys( $keys, 0 );

			if ( 'percent' === $coupon['type'] ) {
				foreach ( $keys as $k ) {
					$taken[ $k ] = (int) round( $left[ $k ] * $coupon['amount'] / 10000 );
				}
			} elseif ( 'fixed_product' === $coupon['type'] ) {
				foreach ( $keys as $k ) {
					$taken[ $k ] = $coupon['amount'] * $qty[ $k ];
				}
			} elseif ( $keys ) {
				// Spread one amount across lines by value; the last line takes the rounding remainder.
				$base   = array_sum( array_intersect_key( $left, array_flip( $keys ) ) );
				$amount = min( (int) $coupon['amount'], $base );
				$given  = 0;
				foreach ( $keys as $i => $k ) {
					$share       = count( $keys ) - 1 === $i ? $amount - $given : (int) floor( $amount * $left[ $k ] / max( 1, $base ) );
					$taken[ $k ] = $share;
					$given      += $share;
				}
			}

			$total = 0;
			foreach ( $taken as $k => $amount ) {
				$amount                 = max( 0, min( $amount, $left[ $k ] ) );
				$left[ $k ]            -= $amount;
				$result['lines'][ $k ] += $amount;
				$total                 += $amount;
			}
			$result['coupons'][ $coupon['code'] ] = $total;
			$result['free_shipping']              = $result['free_shipping'] || $coupon['free_shipping'];
		}
		return $result;
	}
}
