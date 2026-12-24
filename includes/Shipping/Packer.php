<?php
/**
 * Packs cart or order items into parcels for courier rates and labels.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Turns items into parcels, each with a weight and outer size, in the store's units
 * (Settings → General). Three ways to pack:
 *
 * - `individual`: every unit ships in its own parcel, its own size.
 * - `boxes`: units go into the store's boxes, biggest first, into the first box they fit
 *   (turned any way), so long as the box's volume and weight limit allow. A unit that fits
 *   no box ships on its own.
 * - `weight`: units are grouped up to a maximum weight per parcel; size unknown.
 *
 * @since 0.1.7
 */
final class Packer {

	/** Fewest units of weight a parcel is given when products have no weight set. */
	public const MIN_WEIGHT = 0.01;

	/** Most units packed at once (a bigger cart still packs; the rest go by weight). */
	private const MAX_UNITS = 500;

	/**
	 * Reads boxes from a textarea: one per line, "Name, L x W x H, max weight[, empty weight]",
	 * inside sizes in the store's dimension unit, weights in its weight unit.
	 *
	 * @param string $text Textarea value.
	 * @return array<int, array{name: string, dimensions: array{0: float, 1: float, 2: float}, max_weight: float, box_weight: float}>
	 */
	public static function parse_boxes( string $text ): array {
		$boxes = array();
		foreach ( preg_split( '/\R/', $text ) ?: array() as $line ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$parts = array_map( 'trim', explode( ',', $line ) );
			if ( count( $parts ) < 2 || ! preg_match( '/^([\d.]+)\s*[x×*]\s*([\d.]+)\s*[x×*]\s*([\d.]+)$/iu', $parts[1], $m ) ) {
				continue;
			}
			$dims = array( (float) $m[1], (float) $m[2], (float) $m[3] );
			if ( min( $dims ) <= 0 ) {
				continue;
			}
			$boxes[] = array(
				'name'       => '' !== $parts[0] ? mb_substr( $parts[0], 0, 60 ) : __( 'Box', 'zestcart' ),
				'dimensions' => $dims,
				'max_weight' => isset( $parts[2] ) && is_numeric( $parts[2] ) ? max( 0.0, (float) $parts[2] ) : 0.0,
				'box_weight' => isset( $parts[3] ) && is_numeric( $parts[3] ) ? max( 0.0, (float) $parts[3] ) : 0.0,
			);
		}
		return $boxes;
	}

	/**
	 * Packs items.
	 *
	 * @param array<int, array<string, mixed>> $items      Each: quantity, unit_weight (or weight for the whole line), dimensions [l, w, h] of one unit, name, key.
	 * @param string                           $mode       individual, boxes or weight.
	 * @param array<int, array<string, mixed>> $boxes      For `boxes`: from parse_boxes().
	 * @param float                            $max_weight For `weight` (and as a cap for `individual`): most weight in one parcel; 0 means no limit.
	 * @return array<int, array{weight: float, dimensions: array{0: float, 1: float, 2: float}, box: string, items: array<int, array{key: string, name: string, quantity: int}>}>
	 */
	public static function pack( array $items, string $mode = 'individual', array $boxes = array(), float $max_weight = 0.0 ): array {
		$units = array();
		foreach ( $items as $i => $item ) {
			$qty = max( 0, (int) ( $item['quantity'] ?? 1 ) );
			if ( ! $qty || ( isset( $item['needs_shipping'] ) && ! $item['needs_shipping'] ) ) {
				continue;
			}
			$weight = isset( $item['unit_weight'] ) ? (float) $item['unit_weight'] : (float) ( $item['weight'] ?? 0 ) / $qty;
			$dims   = array_map( 'floatval', array_slice( array_pad( (array) ( $item['dimensions'] ?? array() ), 3, 0 ), 0, 3 ) );
			rsort( $dims );
			$take = min( $qty, self::MAX_UNITS - count( $units ) );
			for ( $n = 0; $n < $take; $n++ ) {
				$units[] = array(
					'key'    => (string) ( $item['key'] ?? $i ),
					'name'   => (string) ( $item['name'] ?? '' ),
					'weight' => max( 0.0, $weight ),
					'dims'   => $dims,
				);
			}
		}
		if ( ! $units ) {
			return array();
		}

		if ( 'boxes' === $mode && $boxes ) {
			return self::into_boxes( $units, $boxes );
		}
		if ( 'weight' === $mode ) {
			return self::by_weight( $units, $max_weight );
		}
		return array_map( static fn( $u ) => self::parcel( array( $u ), $u['dims'], '' ), $units );
	}

	/**
	 * First-fit decreasing into the store's boxes.
	 *
	 * @param array<int, array<string, mixed>> $units Units.
	 * @param array<int, array<string, mixed>> $boxes Boxes.
	 * @return array<int, array<string, mixed>>
	 */
	private static function into_boxes( array $units, array $boxes ): array {
		usort( $units, static fn( $a, $b ) => self::volume( $b['dims'] ) <=> self::volume( $a['dims'] ) ?: $b['weight'] <=> $a['weight'] ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		// Smallest box first, so each unit opens the smallest box it fits.
		usort( $boxes, static fn( $a, $b ) => self::volume( $a['dimensions'] ) <=> self::volume( $b['dimensions'] ) );
		foreach ( $boxes as $k => $box ) {
			$d = array_map( 'floatval', $box['dimensions'] );
			rsort( $d );
			$boxes[ $k ]['dimensions'] = $d;
		}

		$open = array(); // Each: box, units, volume left, weight.
		$out  = array();
		foreach ( $units as $u ) {
			$placed = false;
			foreach ( $open as $i => $o ) {
				if ( self::fits( $u, $o['box'], $o['left'], $o['weight'] ) ) {
					$open[ $i ]['units'][] = $u;
					$open[ $i ]['left']   -= self::volume( $u['dims'] );
					$open[ $i ]['weight'] += $u['weight'];
					$placed                = true;
					break;
				}
			}
			if ( $placed ) {
				continue;
			}
			foreach ( $boxes as $box ) {
				$volume = self::volume( $box['dimensions'] );
				if ( self::fits( $u, $box, $volume, (float) $box['box_weight'] ) ) {
					$open[] = array(
						'box'    => $box,
						'units'  => array( $u ),
						'left'   => $volume - self::volume( $u['dims'] ),
						'weight' => (float) $box['box_weight'] + $u['weight'],
					);
					$placed = true;
					break;
				}
			}
			if ( ! $placed ) {
				$out[] = self::parcel( array( $u ), $u['dims'], '' ); // Too big for every box: ships as it is.
			}
		}
		foreach ( $open as $o ) {
			$out[] = self::parcel( $o['units'], $o['box']['dimensions'], (string) $o['box']['name'], (float) $o['box']['box_weight'] );
		}
		return $out;
	}

	/**
	 * Whether a unit fits a box that has $left volume and already weighs $weight.
	 *
	 * @param array<string, mixed> $u      Unit (dims sorted, biggest first).
	 * @param array<string, mixed> $box    Box (dimensions sorted, biggest first).
	 * @param float                $left   Volume left.
	 * @param float                $weight Weight so far.
	 */
	private static function fits( array $u, array $box, float $left, float $weight ): bool {
		foreach ( array( 0, 1, 2 ) as $i ) {
			if ( $u['dims'][ $i ] > $box['dimensions'][ $i ] ) {
				return false;
			}
		}
		if ( self::volume( $u['dims'] ) > $left + 1e-9 ) {
			return false;
		}
		return ! ( $box['max_weight'] > 0 && $weight + $u['weight'] > $box['max_weight'] + 1e-9 );
	}

	/**
	 * Groups units up to a weight.
	 *
	 * @param array<int, array<string, mixed>> $units Units.
	 * @param float                            $max   Most weight per parcel (0: one parcel).
	 * @return array<int, array<string, mixed>>
	 */
	private static function by_weight( array $units, float $max ): array {
		usort( $units, static fn( $a, $b ) => $b['weight'] <=> $a['weight'] );
		$groups = array();
		foreach ( $units as $u ) {
			$placed = false;
			foreach ( $groups as $i => $g ) {
				if ( $max <= 0 || $g['weight'] + $u['weight'] <= $max + 1e-9 ) {
					$groups[ $i ]['units'][] = $u;
					$groups[ $i ]['weight'] += $u['weight'];
					$placed                  = true;
					break;
				}
			}
			if ( ! $placed ) {
				$groups[] = array(
					'units'  => array( $u ),
					'weight' => $u['weight'],
				);
			}
		}
		return array_map( static fn( $g ) => self::parcel( $g['units'], array( 0.0, 0.0, 0.0 ), '' ), $groups );
	}

	/**
	 * One parcel.
	 *
	 * @param array<int, array<string, mixed>> $units      Units in it.
	 * @param array<int, float>                $dims       Outer size.
	 * @param string                           $box        Box name ('' for none).
	 * @param float                            $box_weight Empty box weight.
	 * @return array<string, mixed>
	 */
	private static function parcel( array $units, array $dims, string $box, float $box_weight = 0.0 ): array {
		$items = array();
		foreach ( $units as $u ) {
			if ( ! isset( $items[ $u['key'] ] ) ) {
				$items[ $u['key'] ] = array(
					'key'      => $u['key'],
					'name'     => $u['name'],
					'quantity' => 0,
				);
			}
			++$items[ $u['key'] ]['quantity'];
		}
		return array(
			'weight'     => max( self::MIN_WEIGHT, round( $box_weight + array_sum( array_column( $units, 'weight' ) ), 3 ) ),
			'dimensions' => array( (float) $dims[0], (float) $dims[1], (float) $dims[2] ),
			'box'        => $box,
			'items'      => array_values( $items ),
		);
	}

	/**
	 * Volume.
	 *
	 * @param array<int, float> $d Size.
	 */
	private static function volume( array $d ): float {
		return (float) $d[0] * (float) $d[1] * (float) $d[2];
	}
}
