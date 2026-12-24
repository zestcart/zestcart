<?php
/**
 * Checkout offers ("order bumps"): one extra product offered at checkout, optionally at a
 * discount, when the cart matches a rule.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Cart;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZestCart\Plugin;
use ZestCart\Rest\SettingsController;

defined( 'ABSPATH' ) || exit;

/**
 * Offers live in one option, checked in order; checkout shows the first that matches.
 * Each offer: { id, enabled, product_id, discount (percent, 0–90), headline,
 * when: any | products | categories | min_subtotal, ids: [], amount (minor units) }.
 */
final class CheckoutOffers {

	public const OPTION = 'zestcart_checkout_offers';

	public const WHEN = array( 'any', 'products', 'categories', 'min_subtotal' );

	/** Most offers. */
	public const MAX = 20;

	/**
	 * Every offer, in order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( array_filter( $list, static fn( $o ) => is_array( $o ) && ! empty( $o['id'] ) ) ) : array();
	}

	/**
	 * One offer by ID, or null.
	 *
	 * @param string $id Offer ID.
	 * @return array<string, mixed>|null
	 */
	public static function find( string $id ): ?array {
		foreach ( self::all() as $o ) {
			if ( $o['id'] === $id ) {
				return $o;
			}
		}
		return null;
	}

	/**
	 * Validates and replaces the list.
	 *
	 * @param mixed $raw Offers.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function save( $raw ) {
		$errors = array();
		$out    = array();
		foreach ( array_values( (array) $raw ) as $i => $o ) {
			$o       = (array) $o;
			$product = absint( $o['product_id'] ?? 0 );
			$p       = $product ? zestcart()->products->find( $product ) : null;
			if ( ! $p ) {
				$errors[ "$i.product_id" ] = __( 'Choose the product to offer.', 'zestcart' );
			} elseif ( 'simple' !== $p['type'] && 'digital' !== $p['type'] ) {
				$errors[ "$i.product_id" ] = __( 'Choose a product without options (sizes, colours), so shoppers can add it in one click.', 'zestcart' );
			}
			$discount = (int) ( $o['discount'] ?? 0 );
			if ( $discount < 0 || $discount > 90 ) {
				$errors[ "$i.discount" ] = __( 'From 0% to 90%.', 'zestcart' );
			}
			$when = in_array( $o['when'] ?? '', self::WHEN, true ) ? $o['when'] : 'any';
			$ids  = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $o['ids'] ?? array() ) ) ) ) );
			if ( in_array( $when, array( 'products', 'categories' ), true ) && ! $ids ) {
				$errors[ "$i.ids" ] = 'products' === $when ? __( 'Choose at least one product.', 'zestcart' ) : __( 'Choose at least one category.', 'zestcart' );
			}
			$amount = 'min_subtotal' === $when ? (int) ( $o['amount'] ?? 0 ) : 0;
			if ( 'min_subtotal' === $when && $amount <= 0 ) {
				$errors[ "$i.amount" ] = __( 'Enter an amount.', 'zestcart' );
			}
			$id    = sanitize_key( (string) ( $o['id'] ?? '' ) );
			$out[] = array(
				'id'         => '' !== $id ? $id : strtolower( wp_generate_password( 8, false ) ),
				'enabled'    => ! array_key_exists( 'enabled', $o ) || ! empty( $o['enabled'] ),
				'product_id' => $product,
				'discount'   => max( 0, min( 90, $discount ) ),
				'headline'   => mb_substr( trim( sanitize_text_field( (string) ( $o['headline'] ?? '' ) ) ), 0, 100 ),
				'when'       => $when,
				'ids'        => in_array( $when, array( 'products', 'categories' ), true ) ? $ids : array(),
				'amount'     => $amount,
			);
		}
		if ( count( $out ) > self::MAX ) {
			/* translators: %d: maximum number of offers. */
			$errors['offers'] = sprintf( __( 'Use at most %d offers.', 'zestcart' ), self::MAX );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_offers',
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
	 * Whether an offer's condition holds for a cart.
	 *
	 * @param array<string, mixed> $offer       Offer.
	 * @param int[]                $product_ids Products in the cart (the offered one left out).
	 * @param int                  $subtotal    Cart subtotal in the store currency (minor units).
	 */
	public static function matches( array $offer, array $product_ids, int $subtotal ): bool {
		if ( empty( $offer['enabled'] ) || ! $product_ids ) {
			return false;
		}
		switch ( $offer['when'] ) {
			case 'products':
				return (bool) array_intersect( $product_ids, (array) $offer['ids'] );
			case 'categories':
				$in = array();
				foreach ( (array) $offer['ids'] as $cat ) {
					$in = array_merge( $in, zestcart()->categories->descendants( (int) $cat ) );
				}
				foreach ( zestcart()->categories->for_products( $product_ids ) as $cats ) {
					if ( array_intersect( $cats, $in ) ) {
						return true;
					}
				}
				return false;
			case 'min_subtotal':
				return $subtotal >= (int) $offer['amount'];
			default:
				return true;
		}
	}

	/**
	 * Offers with product names, for the admin's pickers.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function for_admin(): array {
		$name = static function ( int $id ): array {
			$p = zestcart()->products->find( $id );
			return array(
				'id'   => $id,
				'name' => $p ? (string) $p['name'] : '#' . $id,
			);
		};
		return array_map(
			static function ( $o ) use ( $name ) {
				$o['product'] = $o['product_id'] ? $name( (int) $o['product_id'] ) : null;
				$o['targets'] = 'products' === $o['when'] ? array_map( $name, (array) $o['ids'] ) : array();
				return $o;
			},
			self::all()
		);
	}

	/**
	 * GET / PUT /checkout-offers. Store managers only.
	 */
	public static function register_routes(): void {
		$can = static fn(): bool => current_user_can( Plugin::CAPABILITY );
		register_rest_route(
			SettingsController::NAMESPACE,
			'/checkout-offers',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => new WP_REST_Response( self::for_admin() ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => static function ( WP_REST_Request $r ) {
						$saved = self::save( $r['offers'] ?? array() );
						return is_wp_error( $saved ) ? $saved : new WP_REST_Response( self::for_admin() );
					},
					'permission_callback' => $can,
					'args'                => array(
						'offers' => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				),
			)
		);
	}
}
