<?php
/**
 * Coupon storage.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Coupons;

use WP_Error;
use ZestCart\Support\Time;

defined( 'ABSPATH' ) || exit;

/**
 * Coupons in zestcart_coupons. Codes are stored uppercase and matched case-insensitively.
 *
 * Amounts: `percent` coupons store basis points (12.5% → 1250); `fixed_cart` and
 * `fixed_product` store minor units.
 */
final class CouponRepository {

	public const TYPES    = array( 'percent', 'fixed_cart', 'fixed_product' );
	public const STATUSES = array( 'active', 'disabled' );

	/**
	 * Table.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_coupons';
	}

	/**
	 * One coupon by ID.
	 *
	 * @param int $id ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * One coupon by code (any case).
	 *
	 * @param string $code Code.
	 * @return array<string, mixed>|null
	 */
	public function find_by_code( string $code ): ?array {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code = %s", self::normalise( $code ) ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Admin list, newest first.
	 *
	 * @param array<string, mixed> $args search, page, per_page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function list( array $args ): array {
		global $wpdb;
		$table    = self::table();
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset   = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
		$search   = trim( (string) ( $args['search'] ?? '' ) );
		$where    = '1=1';
		$params   = array();
		if ( '' !== $search ) {
			$where  = '( code LIKE %s OR description LIKE %s )';
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$params = array( $like, $like );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- WHERE built from fixed fragments.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) ) : $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
		// phpcs:enable
		return array(
			'items' => array_map( array( self::class, 'hydrate' ), $rows ?: array() ), // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			'total' => $total,
		);
	}

	/**
	 * Validates and saves.
	 *
	 * @param array<string, mixed> $input Raw input. `amount` is a percent (e.g. 12.5) for percent coupons, minor units otherwise.
	 * @param int|null             $id    Coupon to update.
	 * @return array<string, mixed>|WP_Error Saved coupon.
	 */
	public function save( array $input, ?int $id = null ) {
		global $wpdb;
		$errors = array();
		$code   = self::normalise( (string) ( $input['code'] ?? '' ) );
		if ( '' === $code ) {
			$errors['code'] = __( 'Enter a code customers will type.', 'zestcart' );
		} elseif ( ! preg_match( '/^[A-Z0-9_-]{3,50}$/', $code ) ) {
			$errors['code'] = __( 'Use 3–50 letters, numbers, dashes or underscores.', 'zestcart' );
		} else {
			$existing = $this->find_by_code( $code );
			if ( $existing && $existing['id'] !== $id ) {
				$errors['code'] = __( 'Another coupon already uses this code.', 'zestcart' );
			}
		}

		$type = (string) ( $input['type'] ?? 'percent' );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$errors['type'] = __( 'Choose a discount type.', 'zestcart' );
			$type           = 'percent';
		}

		$raw       = $input['amount'] ?? '';
		$amount    = 0;
		$free_only = ! empty( $input['free_shipping'] ) && is_numeric( $raw ) && 0.0 === (float) $raw;
		if ( $free_only ) {
			$amount = 0; // A free-delivery-only coupon.
		} elseif ( 'percent' === $type ) {
			if ( ! is_numeric( $raw ) || (float) $raw <= 0 || (float) $raw > 100 ) {
				$errors['amount'] = __( 'Enter a percentage from 0.01 to 100.', 'zestcart' );
			} else {
				$amount = (int) round( (float) $raw * 100 );
			}
		} elseif ( ! is_numeric( $raw ) || (int) $raw < 1 || (int) $raw != $raw ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
			$errors['amount'] = __( 'Enter an amount.', 'zestcart' );
		} else {
			$amount = (int) $raw;
		}

		$int_or_null = static function ( $v, string $field ) use ( &$errors ): ?int {
			if ( null === $v || '' === $v ) {
				return null;
			}
			if ( ! is_numeric( $v ) || (int) $v < 0 || (int) $v != $v ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
				$errors[ $field ] = __( 'Enter a whole number of 0 or more.', 'zestcart' );
				return null;
			}
			return (int) $v;
		};
		$date        = static function ( $v, string $field ) use ( &$errors ): ?string {
			if ( null === $v || '' === $v ) {
				return null;
			}
			$ts = strtotime( (string) $v );
			if ( false === $ts ) {
				$errors[ $field ] = __( 'Enter a valid date.', 'zestcart' );
				return null;
			}
			return gmdate( 'Y-m-d H:i:s', $ts );
		};

		$starts  = $date( $input['starts_at'] ?? null, 'starts_at' );
		$expires = $date( $input['expires_at'] ?? null, 'expires_at' );
		if ( $starts && $expires && $expires <= $starts ) {
			$errors['expires_at'] = __( 'The end must be after the start.', 'zestcart' );
		}
		$status = (string) ( $input['status'] ?? 'active' );

		$row = array(
			'code'                     => $code,
			'type'                     => $type,
			'amount'                   => $amount,
			'status'                   => in_array( $status, self::STATUSES, true ) ? $status : 'active',
			'description'              => mb_substr( sanitize_textarea_field( (string) ( $input['description'] ?? '' ) ), 0, 500 ),
			'minimum_spend'            => $int_or_null( $input['minimum_spend'] ?? null, 'minimum_spend' ),
			'usage_limit'              => $int_or_null( $input['usage_limit'] ?? null, 'usage_limit' ),
			'usage_limit_per_customer' => $int_or_null( $input['usage_limit_per_customer'] ?? null, 'usage_limit_per_customer' ),
			'free_shipping'            => empty( $input['free_shipping'] ) ? 0 : 1,
			'product_ids'              => wp_json_encode( array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['product_ids'] ?? array() ) ) ) ) ) ),
			'excluded_product_ids'     => wp_json_encode( array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['excluded_product_ids'] ?? array() ) ) ) ) ) ),
			'starts_at'                => $starts,
			'expires_at'               => $expires,
			'updated_at'               => current_time( 'mysql', true ),
		);

		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_coupon',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( null === $id ) {
			$row['created_at'] = $row['updated_at'];
			$ok                = false !== $wpdb->insert( self::table(), $row );
			$id                = (int) $wpdb->insert_id;
		} else {
			$ok = false !== $wpdb->update( self::table(), $row, array( 'id' => $id ) );
		}
		// phpcs:enable
		if ( ! $ok ) {
			return new WP_Error( 'zestcart_db_error', __( 'The coupon could not be saved.', 'zestcart' ), array( 'status' => 500 ) );
		}
		return (array) $this->find( $id );
	}

	/**
	 * Deletes a coupon. Past orders keep their record of the code and amount.
	 *
	 * @param int $id ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Takes one use, atomically: fails when the limit is already reached.
	 *
	 * @param int $id ID.
	 */
	public function reserve( int $id ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET usage_count = usage_count + 1 WHERE id = %d AND ( usage_limit IS NULL OR usage_count < usage_limit )", $id ) );
	}

	/**
	 * Gives one use back (cancelled or failed order).
	 *
	 * @param int $id ID.
	 */
	public function release( int $id ): void {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET usage_count = GREATEST( usage_count - 1, 0 ) WHERE id = %d", $id ) );
	}

	/**
	 * Orders by one customer that used a code (not counting cancelled, failed or refunded ones —
	 * those gave the use back). A signed-in customer is counted by account, whatever email they
	 * type. The email is compared without a "+tag" (jo+1@example.com is jo@example.com), so a new
	 * tag doesn't make a new customer.
	 *
	 * @param string $code        Code.
	 * @param string $email       Email typed at checkout.
	 * @param int    $customer_id The signed-in customer's record, or 0 for a guest.
	 */
	public function uses_by( string $code, string $email, int $customer_id = 0 ): int {
		global $wpdb;
		$p     = $wpdb->prefix;
		$plain = self::plain_email( $email );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table prefix only.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$p}zestcart_order_meta m JOIN {$p}zestcart_orders o ON o.id = m.object_id
				 WHERE m.meta_key = '_coupon' AND m.meta_value = %s AND o.status NOT IN ('cancelled','failed','refunded')
				   AND ( LOWER( CONCAT( SUBSTRING_INDEX( SUBSTRING_INDEX( o.email, '@', 1 ), '+', 1 ), '@', SUBSTRING_INDEX( o.email, '@', -1 ) ) ) = %s
				         OR ( %d > 0 AND o.customer_id = %d ) )",
				self::normalise( $code ),
				$plain,
				$customer_id,
				$customer_id
			)
		);
		// phpcs:enable
		return $count;
	}

	/**
	 * An email in lower case without its "+tag".
	 *
	 * @param string $email Email.
	 */
	public static function plain_email( string $email ): string {
		$email = strtolower( trim( $email ) );
		$at    = strrpos( $email, '@' );
		if ( false === $at ) {
			return $email;
		}
		$local = substr( $email, 0, $at );
		$plus  = strpos( $local, '+' );
		return ( false === $plus ? $local : substr( $local, 0, $plus ) ) . substr( $email, $at );
	}

	/**
	 * Uppercase, trimmed, no spaces.
	 *
	 * @param string $code Code.
	 */
	public static function normalise( string $code ): string {
		return strtoupper( (string) preg_replace( '/\s+/', '', sanitize_text_field( $code ) ) );
	}

	/**
	 * Casts a row and adds a human status.
	 *
	 * @param array<string, mixed> $r Row.
	 * @return array<string, mixed>
	 */
	public static function hydrate( array $r ): array {
		$ids  = json_decode( (string) $r['product_ids'], true );
		$excl = json_decode( (string) $r['excluded_product_ids'], true );
		$c    = array(
			'id'                       => (int) $r['id'],
			'code'                     => $r['code'],
			'type'                     => $r['type'],
			'amount'                   => (int) $r['amount'],
			'status'                   => $r['status'],
			'description'              => (string) $r['description'],
			'minimum_spend'            => null === $r['minimum_spend'] ? null : (int) $r['minimum_spend'],
			'usage_limit'              => null === $r['usage_limit'] ? null : (int) $r['usage_limit'],
			'usage_limit_per_customer' => null === $r['usage_limit_per_customer'] ? null : (int) $r['usage_limit_per_customer'],
			'usage_count'              => (int) $r['usage_count'],
			'free_shipping'            => (bool) $r['free_shipping'],
			'product_ids'              => is_array( $ids ) ? array_map( 'intval', $ids ) : array(),
			'excluded_product_ids'     => is_array( $excl ) ? array_map( 'intval', $excl ) : array(),
			'starts_at'                => Time::iso( $r['starts_at'] ),
			'expires_at'               => Time::iso( $r['expires_at'] ),
			'created_at'               => Time::iso( $r['created_at'] ),
		);
		$now  = time();
		if ( 'disabled' === $c['status'] ) {
			$c['state'] = 'disabled';
		} elseif ( $c['expires_at'] && strtotime( $c['expires_at'] ) <= $now ) {
			$c['state'] = 'expired';
		} elseif ( $c['starts_at'] && strtotime( $c['starts_at'] ) > $now ) {
			$c['state'] = 'scheduled';
		} elseif ( null !== $c['usage_limit'] && $c['usage_count'] >= $c['usage_limit'] ) {
			$c['state'] = 'used_up';
		} else {
			$c['state'] = 'active';
		}
		return $c;
	}
}
