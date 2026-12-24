<?php
/**
 * Shipping classes: groups of products that cost more (or less) to send, like "Bulky".
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Shipping;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Rest\SettingsController;

defined( 'ABSPATH' ) || exit;

/**
 * The list lives in one option: [{ slug, name }]. A product names its class by slug; Flat rate
 * methods add an extra cost per item of each class. Deleting a class leaves products pointing at
 * a slug no method charges for, which costs nothing extra.
 */
final class ShippingClasses {

	public const OPTION = 'zestcart_shipping_classes';

	/** Most classes. */
	public const MAX = 30;

	/**
	 * Every class, in the owner's order.
	 *
	 * @return array<int, array{slug: string, name: string}>
	 */
	public static function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, static fn( $c ) => is_array( $c ) && ! empty( $c['slug'] ) ) ) : array();
	}

	/**
	 * Whether a slug is a current class.
	 *
	 * @param string $slug Slug.
	 */
	public static function exists( string $slug ): bool {
		return in_array( $slug, array_column( self::all(), 'slug' ), true );
	}

	/**
	 * Validates and replaces the list. Existing slugs are kept when renaming.
	 *
	 * @param mixed $raw [{ slug?, name }].
	 * @return array<int, array{slug: string, name: string}>|WP_Error
	 */
	public static function save( $raw ) {
		$errors = array();
		$out    = array();
		$names  = array();
		$slugs  = array();
		foreach ( array_values( (array) $raw ) as $i => $c ) {
			$c    = (array) $c;
			$name = mb_substr( trim( sanitize_text_field( (string) ( $c['name'] ?? '' ) ) ), 0, 60 );
			if ( '' === $name ) {
				$errors[ "$i.name" ] = __( 'Give the class a name, for example Bulky.', 'zestcart' );
				continue;
			}
			if ( isset( $names[ mb_strtolower( $name ) ] ) ) {
				$errors[ "$i.name" ] = __( 'Each class needs a different name.', 'zestcart' );
				continue;
			}
			$slug = sanitize_key( (string) ( $c['slug'] ?? '' ) );
			if ( '' === $slug || isset( $slugs[ $slug ] ) ) {
				$base = sanitize_key( str_replace( '-', '_', sanitize_title( $name ) ) );
				$base = '' !== $base ? $base : 'class';
				$slug = $base;
				for ( $n = 2; isset( $slugs[ $slug ] ); $n++ ) {
					$slug = $base . '_' . $n;
				}
			}
			$names[ mb_strtolower( $name ) ] = true;
			$slugs[ $slug ]                  = true;
			$out[]                           = array(
				'slug' => $slug,
				'name' => $name,
			);
		}
		if ( count( $out ) > self::MAX ) {
			/* translators: %d: maximum number of shipping classes. */
			$errors['classes'] = sprintf( __( 'Use at most %d shipping classes.', 'zestcart' ), self::MAX );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_shipping_classes',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		update_option( self::OPTION, $out, false );
		return $out;
	}

	/**
	 * GET / PUT /shipping-classes.
	 */
	public static function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/shipping-classes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => new WP_REST_Response( self::all() ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => static function ( WP_REST_Request $r ) {
						$saved = self::save( $r['classes'] ?? array() );
						return is_wp_error( $saved ) ? $saved : new WP_REST_Response( $saved );
					},
					'permission_callback' => $can,
					'args'                => array(
						'classes' => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				),
			)
		);
	}
}
