<?php
/**
 * Tax rates and calculation.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Tax;

use WP_Error;
use ZestCart\Support\Address;

defined( 'ABSPATH' ) || exit;

/**
 * Tax by location and tax class.
 *
 * Each rate row has a country (blank = any), optional state and postcode pattern,
 * a percentage, a class and a priority. For each priority the most specific
 * matching row applies (postcode > state > country > any); priorities stack.
 * That covers India's GST: CGST 9% (priority 1, state MH) + SGST 9% (priority 2,
 * state MH) inside Maharashtra, IGST 18% (priority 1, any state) elsewhere.
 *
 * Rates are stored as percent × 10,000 (18% → 180000) so 8.875% is exact.
 * With "Prices include tax" on, tax is extracted from prices; otherwise it's added.
 * Tax is rounded per line, half away from zero.
 */
final class TaxService {

	public const CLASSES = array( 'standard', 'reduced', 'zero' );

	/**
	 * Loaded rate rows.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $rows = null;

	/**
	 * Labels for tax classes.
	 *
	 * @return array<string, string>
	 */
	public static function class_labels(): array {
		return array(
			'standard' => __( 'Standard', 'zestcart' ),
			'reduced'  => __( 'Reduced rate', 'zestcart' ),
			'zero'     => __( 'Zero rate', 'zestcart' ),
		);
	}

	/**
	 * All rate rows, in order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function rows(): array {
		if ( null === $this->rows ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows       = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}zestcart_tax_rates ORDER BY position, id", ARRAY_A );
			$this->rows = array_map(
				static fn( array $r ): array => array(
					'id'                  => (int) $r['id'],
					'country'             => $r['country'],
					'state'               => $r['state'],
					'postcode'            => $r['postcode'],
					'rate'                => (int) $r['rate'],
					'name'                => $r['name'],
					'tax_class'           => $r['tax_class'],
					'priority'            => (int) $r['priority'],
					'compound'            => (bool) $r['compound'],
					'applies_to_shipping' => (bool) $r['applies_to_shipping'],
				),
				$rows ?: array() // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			);
		}
		return $this->rows;
	}

	/**
	 * Rates that apply to a destination and class: one per priority, most specific first.
	 *
	 * @param array{country: string, state: string, postcode: string, city: string} $destination Destination.
	 * @param string                                                                $tax_class   Tax class.
	 * @param bool                                                                  $shipping    Only rates that apply to shipping.
	 * @return array<int, array<string, mixed>>
	 */
	public function matching( array $destination, string $tax_class, bool $shipping = false ): array {
		if ( '' === $destination['country'] || 'zero' === $tax_class ) {
			return array();
		}
		$best = array();
		$rows = $this->rows();
		foreach ( array_merge( $rows, IndiaGst::rows( $rows ) ) as $row ) {
			if ( $row['tax_class'] !== $tax_class || ( $shipping && ! $row['applies_to_shipping'] ) ) {
				continue;
			}
			if ( '' !== $row['country'] && $row['country'] !== $destination['country'] ) {
				continue;
			}
			if ( ! Address::state_matches( (string) $row['state'], $destination['country'], $destination['state'] ) ) {
				continue;
			}
			if ( ! Address::postcode_matches( (string) $row['postcode'], $destination['postcode'] ) ) {
				continue;
			}
			$score = ( '' !== $row['postcode'] ? 4 : 0 ) + ( '' !== $row['state'] ? 2 : 0 ) + ( '' !== $row['country'] ? 1 : 0 );
			$p     = $row['priority'];
			if ( ! isset( $best[ $p ] ) || $score > $best[ $p ]['score'] ) {
				$best[ $p ] = $row + array( 'score' => $score );
			}
		}
		ksort( $best );
		return array_values( $best );
	}

	/**
	 * Tax for a set of lines and shipping.
	 *
	 * @param array<int, array{key: string, amount: int, tax_class: string}>        $lines       Line amounts after discounts.
	 * @param int                                                                   $shipping    Shipping cost.
	 * @param array{country: string, state: string, postcode: string, city: string} $destination Destination.
	 * @param bool                                                                  $inclusive   Prices already include tax.
	 * @return array{lines: array<string, int>, shipping: int, total: int, breakdown: array<int, array{name: string, rate: float, amount: int}>}
	 */
	public function calculate( array $lines, int $shipping, array $destination, bool $inclusive ): array {
		$result    = array(
			'lines'     => array(),
			'shipping'  => 0,
			'total'     => 0,
			'breakdown' => array(),
		);
		$breakdown = array();

		$apply = function ( int $amount, array $rates ) use ( $inclusive, &$breakdown ): int {
			if ( ! $rates || $amount <= 0 ) {
				return 0;
			}
			$taxes = array();
			if ( $inclusive ) {
				// Extract: tax_i = amount × r_i / (1 + Σr). Compound rates are treated as simple when extracting.
				$sum = array_sum( array_map( static fn( $r ) => $r['rate'] / 1000000, $rates ) );
				foreach ( $rates as $r ) {
					$taxes[] = array( $r, (int) round( $amount * ( $r['rate'] / 1000000 ) / ( 1 + $sum ) ) );
				}
			} else {
				$simple = 0;
				foreach ( $rates as $r ) {
					if ( ! $r['compound'] ) {
						$t       = (int) round( $amount * $r['rate'] / 1000000 );
						$simple += $t;
						$taxes[] = array( $r, $t );
					}
				}
				foreach ( $rates as $r ) {
					if ( $r['compound'] ) {
						$taxes[] = array( $r, (int) round( ( $amount + $simple ) * $r['rate'] / 1000000 ) );
					}
				}
			}
			$total = 0;
			foreach ( $taxes as list( $r, $t ) ) {
				$key = $r['id'];
				if ( ! isset( $breakdown[ $key ] ) ) {
					$breakdown[ $key ] = array(
						'name'   => '' !== $r['name'] ? $r['name'] : __( 'Tax', 'zestcart' ),
						'rate'   => $r['rate'] / 10000,
						'amount' => 0,
					);
				}
				$breakdown[ $key ]['amount'] += $t;
				$total                       += $t;
			}
			return $total;
		};

		foreach ( $lines as $line ) {
			$tax                             = $apply( (int) $line['amount'], $this->matching( $destination, (string) $line['tax_class'] ) );
			$result['lines'][ $line['key'] ] = $tax;
			$result['total']                += $tax;
		}
		$result['shipping']  = $apply( $shipping, $this->matching( $destination, 'standard', true ) );
		$result['total']    += $result['shipping'];
		$result['breakdown'] = array_values( array_filter( $breakdown, static fn( $b ) => $b['amount'] > 0 ) );
		return $result;
	}

	/**
	 * Replaces all rates (admin save).
	 *
	 * @param array<int, mixed> $input Rows: country, state, postcode, rate (percent, e.g. 18 or 8.875), name, tax_class, priority, compound, applies_to_shipping.
	 * @return true|WP_Error
	 */
	public function save( array $input ) {
		$rows   = array();
		$errors = array();
		foreach ( array_values( $input ) as $i => $r ) {
			$r       = (array) $r;
			$country = strtoupper( trim( (string) ( $r['country'] ?? '' ) ) );
			if ( '' !== $country && ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
				$errors[ "$i.country" ] = __( 'Use a two-letter country code, or leave empty for any.', 'zestcart' );
			}
			$percent = $r['rate'] ?? '';
			if ( ! is_numeric( $percent ) || (float) $percent < 0 || (float) $percent > 100 ) {
				$errors[ "$i.rate" ] = __( 'Enter a percentage from 0 to 100.', 'zestcart' );
			}
			$class = (string) ( $r['tax_class'] ?? 'standard' );
			if ( ! in_array( $class, self::CLASSES, true ) ) {
				$errors[ "$i.tax_class" ] = __( 'Choose a tax class.', 'zestcart' );
			}
			$rows[] = array(
				'country'             => $country,
				'state'               => '' !== $country ? Address::state_code( $country, (string) ( $r['state'] ?? '' ) ) : '',
				'postcode'            => mb_substr( strtoupper( trim( sanitize_text_field( (string) ( $r['postcode'] ?? '' ) ) ) ), 0, 20 ),
				'city'                => '',
				'rate'                => (int) round( (float) $percent * 10000 ),
				'name'                => mb_substr( trim( sanitize_text_field( (string) ( $r['name'] ?? '' ) ) ), 0, 100 ),
				'tax_class'           => $class,
				'priority'            => max( 1, min( 9, (int) ( $r['priority'] ?? 1 ) ) ),
				'compound'            => empty( $r['compound'] ) ? 0 : 1,
				'applies_to_shipping' => empty( $r['applies_to_shipping'] ) ? 0 : 1,
				'position'            => $i,
			);
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_tax',
				__( 'Some tax rates need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		global $wpdb;
		$table = $wpdb->prefix . 'zestcart_tax_rates';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = true;
		foreach ( $rows as $row ) {
			$ok = $ok && false !== $wpdb->insert( $table, $row );
		}
		$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal.
		// phpcs:enable
		$this->rows = null;
		return $ok ? true : new WP_Error( 'zestcart_db_error', __( 'Tax rates could not be saved.', 'zestcart' ), array( 'status' => 500 ) );
	}
}
