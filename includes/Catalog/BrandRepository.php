<?php
/**
 * Brands: who makes a product ("Patagonia", "Lodge"). Each product has at most one.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Brands live in zestcart_brands; a product points at its brand through zestcart_products.brand_id.
 * Available to add-ons as zestcart()->brands. Names match whatever their case.
 */
final class BrandRepository {

	/** Longest brand name. */
	public const MAX_NAME = 100;

	/**
	 * Every brand, loaded once per request.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $cache = null;

	/**
	 * Prefixed table name.
	 *
	 * @param string $name Name without the prefixes, such as "products".
	 */
	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_' . $name;
	}

	/**
	 * Brands keyed by ID, by name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function loaded(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}
		global $wpdb;
		$brands = self::table( 'brands' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( "SELECT id, name, slug, description, image_id FROM {$brands} ORDER BY name, id", ARRAY_A );
		/**
		 * Filters brand rows as they are loaded, before anything is built from them.
		 * A translation plugin uses it to show names and descriptions in the shopper's language;
		 * keep ids and slugs as they are, since lookups match on them.
		 *
		 * @param array<int, array<string, mixed>> $rows Rows.
		 * @param string                           $kind category, tag or brand.
		 */
		$rows = (array) apply_filters( 'zestcart_catalog_rows', $rows ?: array(), 'brand' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$out  = array();
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$out[ (int) $row['id'] ] = array(
				'id'          => (int) $row['id'],
				'name'        => (string) $row['name'],
				'slug'        => (string) $row['slug'],
				'description' => (string) $row['description'],
				'image_id'    => null === $row['image_id'] ? null : (int) $row['image_id'],
			);
		}
		$this->cache = $out;
		return $out;
	}

	/**
	 * Every brand, by name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		return array_values( $this->loaded() );
	}

	/**
	 * Every brand with its logo and product counts (`count`: not archived; `active`). For the admin.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_with_counts(): array {
		global $wpdb;
		$prods = self::table( 'products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows   = $wpdb->get_results( "SELECT brand_id, COUNT(*) AS n, SUM(status = 'active') AS active FROM {$prods} WHERE brand_id IS NOT NULL AND status <> 'archived' GROUP BY brand_id", OBJECT_K );
		$counts = $rows ?: array(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$out    = array();
		foreach ( $this->loaded() as $id => $brand ) {
			$brand['count']  = isset( $counts[ $id ] ) ? (int) $counts[ $id ]->n : 0;
			$brand['active'] = isset( $counts[ $id ] ) ? (int) $counts[ $id ]->active : 0;
			$brand['image']  = self::image( $brand['image_id'] );
			$out[]           = $brand;
		}
		return $out;
	}

	/**
	 * A logo's URL and alt text, or null.
	 *
	 * @param int|null $id   Attachment.
	 * @param string   $size Image size.
	 * @return array{id: int, url: string, alt: string}|null
	 */
	public static function image( ?int $id, string $size = 'medium' ): ?array {
		if ( ! $id ) {
			return null;
		}
		$src = wp_get_attachment_image_src( $id, $size );
		if ( ! $src ) {
			return null;
		}
		return array(
			'id'  => $id,
			'url' => (string) $src[0],
			'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * One brand, or null.
	 *
	 * @param int $id Brand ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		return $this->loaded()[ $id ] ?? null;
	}

	/**
	 * A brand by slug, or null.
	 *
	 * @param string $slug Slug.
	 * @return array<string, mixed>|null
	 */
	public function find_by_slug( string $slug ): ?array {
		foreach ( $this->loaded() as $brand ) {
			if ( $brand['slug'] === $slug ) {
				return $brand;
			}
		}
		return null;
	}

	/**
	 * A brand by name, whatever its case, or null.
	 *
	 * @param string $name Name.
	 * @return array<string, mixed>|null
	 */
	public function find_by_name( string $name ): ?array {
		$key = self::key( $name );
		foreach ( $this->loaded() as $brand ) {
			if ( self::key( $brand['name'] ) === $key ) {
				return $brand;
			}
		}
		return null;
	}

	/**
	 * How two names are compared: trimmed, single spaces, lower case.
	 *
	 * @param string $name Name.
	 */
	private static function key( string $name ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $name ) ) );
	}

	/**
	 * A clean brand name: plain text, single spaces.
	 *
	 * @param mixed $name Raw name.
	 */
	public static function clean_name( $name ): string {
		$name = sanitize_text_field( (string) $name );
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $name ) ), 0, self::MAX_NAME );
	}

	/**
	 * The {id, name, slug} a product carries, or null.
	 *
	 * @param int|null $id Brand ID.
	 * @return array{id: int, name: string, slug: string}|null
	 */
	public function ref( ?int $id ): ?array {
		$brand = $id ? $this->find( $id ) : null;
		return $brand ? array(
			'id'   => $brand['id'],
			'name' => $brand['name'],
			'slug' => $brand['slug'],
		) : null;
	}

	/**
	 * A brand ID from what a product input says: an ID, a name (made into a new brand when
	 * it doesn't exist yet), or { id } / { name }. 0 means no brand.
	 *
	 * @param mixed $raw Brand.
	 * @return int|WP_Error
	 */
	public function resolve( $raw ) {
		if ( is_array( $raw ) ) {
			$raw = ! empty( $raw['id'] ) ? $raw['id'] : ( $raw['name'] ?? '' );
		}
		if ( null === $raw || '' === $raw || 0 === $raw || '0' === $raw ) {
			return 0;
		}
		if ( is_int( $raw ) || ctype_digit( (string) $raw ) ) {
			return $this->find( (int) $raw ) ? (int) $raw : new WP_Error( 'zestcart_invalid_brand', __( 'That brand no longer exists.', 'zestcart' ) );
		}
		$name = self::clean_name( $raw );
		if ( '' === $name ) {
			return 0;
		}
		$found = $this->find_by_name( $name );
		return $found ? (int) $found['id'] : $this->save( array( 'name' => $name ) );
	}

	// ── Writing ────────────────────────────────────────────────────────

	/**
	 * Validates and saves a brand.
	 *
	 * @param array<string, mixed> $input name, slug, description, image_id.
	 * @param int|null             $id    Brand to update, or null to create.
	 * @return int|WP_Error Brand ID, or `zestcart_invalid_brand` with data.fields.
	 */
	public function save( array $input, ?int $id = null ) {
		global $wpdb;
		if ( null !== $id && ! $this->find( $id ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Brand not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$errors = array();
		$name   = self::clean_name( $input['name'] ?? '' );
		if ( '' === $name ) {
			$errors['name'] = __( 'Give the brand a name.', 'zestcart' );
		} else {
			$same = $this->find_by_name( $name );
			if ( $same && $same['id'] !== $id ) {
				$errors['name'] = __( 'There’s already a brand with this name.', 'zestcart' );
			}
		}
		$image = absint( $input['image_id'] ?? 0 );
		$clean = array(
			'name'        => $name,
			'slug'        => sanitize_title( (string) ( $input['slug'] ?? '' ) ),
			'description' => wp_kses_post( (string) ( $input['description'] ?? '' ) ),
			'image_id'    => $image && wp_attachment_is_image( $image ) ? $image : null,
		);

		/**
		 * Filters brand validation errors.
		 *
		 * @param array<string, string> $errors Errors keyed by field.
		 * @param array                 $clean  Cleaned brand.
		 * @param array                 $input  Raw input.
		 */
		$errors = (array) apply_filters( 'zestcart_brand_validation_errors', $errors, $clean, $input );
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_brand',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		$now                 = current_time( 'mysql', true );
		$clean['slug']       = $this->unique_slug( '' !== $clean['slug'] ? $clean['slug'] : sanitize_title( $name ), $id );
		$clean['updated_at'] = $now;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( null === $id ) {
			$clean['created_at'] = $now;
			$ok                  = false !== $wpdb->insert( self::table( 'brands' ), $clean );
			$id                  = $ok ? (int) $wpdb->insert_id : null;
		} else {
			$ok = false !== $wpdb->update( self::table( 'brands' ), $clean, array( 'id' => $id ) );
		}
		// phpcs:enable
		$this->cache = null;
		if ( ! $ok || null === $id ) {
			return new WP_Error( 'zestcart_db_error', __( 'The brand could not be saved. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires after a brand is saved.
		 *
		 * @param int   $id   Brand ID.
		 * @param array $data Saved data.
		 */
		do_action( 'zestcart_brand_saved', $id, $clean );
		return $id;
	}

	/**
	 * Deletes a brand. Its products stay, without a brand.
	 *
	 * @param int $id Brand ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		if ( ! $this->find( $id ) ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table( 'products' ), array( 'brand_id' => null ), array( 'brand_id' => $id ) );
		$deleted = (bool) $wpdb->delete( self::table( 'brands' ), array( 'id' => $id ), array( '%d' ) );
		// phpcs:enable
		$this->cache = null;
		if ( $deleted ) {
			/**
			 * Fires after a brand is deleted.
			 *
			 * @param int $id Brand ID.
			 */
			do_action( 'zestcart_brand_deleted', $id );
		}
		return $deleted;
	}

	/**
	 * A slug no other brand uses: "lodge", "lodge-2"…
	 *
	 * @param string   $slug Wanted slug.
	 * @param int|null $id   Brand being saved.
	 */
	private function unique_slug( string $slug, ?int $id ): string {
		$slug  = '' !== $slug ? mb_substr( $slug, 0, 180 ) : 'brand';
		$taken = array();
		foreach ( $this->loaded() as $brand ) {
			if ( $brand['id'] !== $id ) {
				$taken[ $brand['slug'] ] = true;
			}
		}
		$try = $slug;
		for ( $n = 2; isset( $taken[ $try ] ); $n++ ) {
			$try = $slug . '-' . $n;
		}
		return $try;
	}
}
