<?php
/**
 * Slide-out cart settings.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Frontend;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The mini cart opens a drawer instead of the cart page: lines, quantities, a free-delivery
 * bar, one suggested product ("order bump"), and Checkout. Rendering lives in Blocks.
 */
final class CartDrawer {

	public const OPTION = 'zestcart_cart_drawer';

	/**
	 * Settings with defaults.
	 *
	 * @return array{enabled: bool, open_on_add: bool, free_bar: bool, bump_product_id: int, bump_text: string}
	 */
	public static function settings(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'enabled'         => ! array_key_exists( 'enabled', $s ) || (bool) $s['enabled'],
			'open_on_add'     => ! array_key_exists( 'open_on_add', $s ) || (bool) $s['open_on_add'],
			'free_bar'        => ! array_key_exists( 'free_bar', $s ) || (bool) $s['free_bar'],
			'bump_product_id' => (int) ( $s['bump_product_id'] ?? 0 ),
			'bump_text'       => (string) ( $s['bump_text'] ?? __( 'You might also like', 'zestcart' ) ),
		);
	}

	/**
	 * Saves settings.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function save( array $input ) {
		$bump = (int) ( $input['bump_product_id'] ?? 0 );
		if ( $bump ) {
			$p = zestcart()->products->find( $bump );
			if ( ! $p || 'variable' === $p['type'] || 'external' === $p['type'] ) {
				return new WP_Error(
					'zestcart_invalid_drawer',
					__( 'Some fields need fixing.', 'zestcart' ),
					array(
						'status' => 422,
						'fields' => array( 'bump_product_id' => __( 'Choose a product without options (sizes, colours), so shoppers can add it in one click.', 'zestcart' ) ),
					)
				);
			}
		}
		update_option(
			self::OPTION,
			array(
				'enabled'         => ! empty( $input['enabled'] ),
				'open_on_add'     => ! empty( $input['open_on_add'] ),
				'free_bar'        => ! empty( $input['free_bar'] ),
				'bump_product_id' => $bump,
				'bump_text'       => mb_substr( sanitize_text_field( (string) ( $input['bump_text'] ?? '' ) ), 0, 80 ),
			),
			false
		);
		return self::settings();
	}
}
