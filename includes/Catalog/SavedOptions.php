<?php
/**
 * Saved variant options: Size, Colour… set up once and reused on any variable product.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The saved list lives in one option. Products copy a saved option when it's added, so
 * changing the list later never changes a product's variants, prices or stock.
 *
 * Each saved option: { id: "size", name: "Size", values: ["S", "M", "L"] }.
 */
final class SavedOptions {

	public const OPTION = 'zestcart_saved_options';

	/** Most saved options. */
	public const MAX = 50;

	/** Most values in one saved option (a product can still use only some of them). */
	public const MAX_VALUES = 100;

	/**
	 * The saved options, in the owner's order.
	 *
	 * @return array<int, array{id: string, name: string, values: array<int, string>}>
	 */
	public function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_array' ) ) : array();
	}

	/**
	 * Validates and replaces the whole list.
	 *
	 * @param mixed $raw [{ id?, name, values }].
	 * @return array<int, array{id: string, name: string, values: array<int, string>}>|WP_Error
	 *         The saved list, or `zestcart_invalid_options` with data.fields ("0.name", "2.values").
	 */
	public function save( $raw ) {
		$errors = array();
		$out    = array();
		$names  = array();
		$ids    = array();
		foreach ( array_values( (array) $raw ) as $i => $opt ) {
			$opt  = (array) $opt;
			$name = mb_substr( trim( sanitize_text_field( (string) ( $opt['name'] ?? '' ) ) ), 0, 50 );
			if ( '' === $name ) {
				$errors[ "$i.name" ] = __( 'Name this option, for example Size or Colour.', 'zestcart' );
				continue;
			}
			if ( isset( $names[ mb_strtolower( $name ) ] ) ) {
				$errors[ "$i.name" ] = __( 'Each option needs a different name.', 'zestcart' );
				continue;
			}
			$values = array();
			foreach ( (array) ( $opt['values'] ?? array() ) as $value ) {
				$value = mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 100 );
				if ( '' !== $value && ! in_array( $value, $values, true ) ) {
					$values[] = $value;
				}
			}
			if ( array() === $values ) {
				$errors[ "$i.values" ] = __( 'Add at least one value.', 'zestcart' );
				continue;
			}
			if ( count( $values ) > self::MAX_VALUES ) {
				/* translators: %d: maximum number of values. */
				$errors[ "$i.values" ] = sprintf( __( 'Use at most %d values.', 'zestcart' ), self::MAX_VALUES );
				continue;
			}
			// Keep each option's id across saves; new ones get one from the name.
			$id = sanitize_key( (string) ( $opt['id'] ?? '' ) );
			if ( '' === $id || isset( $ids[ $id ] ) ) {
				$base = sanitize_key( sanitize_title( $name ) );
				$base = '' !== $base ? $base : 'option';
				$id   = $base;
				for ( $n = 2; isset( $ids[ $id ] ); $n++ ) {
					$id = $base . '-' . $n;
				}
			}
			$ids[ $id ]                      = true;
			$names[ mb_strtolower( $name ) ] = true;
			$out[]                           = array(
				'id'     => $id,
				'name'   => $name,
				'values' => $values,
			);
		}
		if ( count( $out ) > self::MAX ) {
			/* translators: %d: maximum number of saved options. */
			$errors['options'] = sprintf( __( 'Save at most %d options.', 'zestcart' ), self::MAX );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_options',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		update_option( self::OPTION, $out, false );

		/**
		 * Fires after the saved variant options change.
		 *
		 * @param array $options The saved list.
		 */
		do_action( 'zestcart_saved_options_updated', $out );
		return $out;
	}
}
