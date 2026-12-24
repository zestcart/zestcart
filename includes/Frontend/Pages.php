<?php
/**
 * Store pages.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Shop, Cart and Checkout are ordinary WordPress pages holding a ZestCart block,
 * so owners can move, rename and design them with the site editor like any page.
 */
final class Pages {

	public const OPTION = 'zestcart_pages';

	/**
	 * Page definitions: key => [title, slug, block].
	 *
	 * @return array<string, array{title: string, slug: string, content: string}>
	 */
	public static function definitions(): array {
		return array(
			'shop'     => array(
				'title'   => __( 'Shop', 'zestcart' ),
				'slug'    => 'shop',
				'content' => '<!-- wp:zestcart/product-grid {"align":"wide"} /-->',
			),
			'cart'     => array(
				'title'   => __( 'Cart', 'zestcart' ),
				'slug'    => 'cart',
				'content' => '<!-- wp:zestcart/cart {"align":"wide"} /-->',
			),
			'checkout' => array(
				'title'   => __( 'Checkout', 'zestcart' ),
				'slug'    => 'checkout',
				'content' => '<!-- wp:zestcart/checkout {"align":"wide"} /-->',
			),
			'account'  => array(
				'title'   => __( 'My account', 'zestcart' ),
				'slug'    => 'my-account',
				'content' => '<!-- wp:zestcart/account {"align":"wide"} /-->',
			),
		);
	}

	/**
	 * Creates any missing store page. Existing pages are never touched.
	 */
	public static function ensure(): void {
		$pages = get_option( self::OPTION, array() );
		$pages = is_array( $pages ) ? $pages : array();

		foreach ( self::definitions() as $key => $def ) {
			$id = (int) ( $pages[ $key ] ?? 0 );
			if ( $id && 'page' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
				continue;
			}
			// Reuse a page that already holds the block (e.g. after a reinstall) instead of duplicating it.
			$existing = self::find_with_block( $def['content'] );
			if ( $existing ) {
				$pages[ $key ] = $existing;
				continue;
			}
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $def['title'],
					'post_name'    => $def['slug'],
					'post_content' => $def['content'],
				),
				true
			);
			if ( ! is_wp_error( $id ) ) {
				$pages[ $key ] = $id;
			}
		}
		update_option( self::OPTION, $pages, true );
	}

	/**
	 * Oldest published page whose content contains a block.
	 *
	 * @param string $block_markup Block comment, e.g. <!-- wp:zestcart/cart /-->.
	 */
	private static function find_with_block( string $block_markup ): int {
		global $wpdb;
		$name = preg_match( '/wp:([a-z0-9\/-]+)/', $block_markup, $m ) ? $m[1] : '';
		if ( '' === $name ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID ASC LIMIT 1", '%' . $wpdb->esc_like( '<!-- wp:' . $name ) . '%' ) );
	}

	/**
	 * Page ID for a store page.
	 *
	 * @param string $key shop, cart or checkout.
	 */
	public static function id( string $key ): int {
		$pages = get_option( self::OPTION, array() );
		return is_array( $pages ) ? (int) ( $pages[ $key ] ?? 0 ) : 0;
	}

	/**
	 * Permalink for a store page (home page if it's missing).
	 *
	 * @param string $key shop, cart or checkout.
	 */
	public static function url( string $key ): string {
		$id  = self::id( $key );
		$url = $id ? get_permalink( $id ) : false;
		return $url ? $url : home_url( '/' );
	}
}
