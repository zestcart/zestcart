<?php
/**
 * Product tags: a flat list in zestcart_tags, linked to products through zestcart_product_tags.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use ZestCart\Support\Sql;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes tags. Available to add-ons as zestcart()->tags.
 *
 * Products take tags by name ("Summer", "Gift idea"): a name that doesn't exist yet becomes a
 * new tag, and names match whatever their case, so "summer" and "Summer" are one tag.
 */
final class TagRepository {

	/** Longest tag name. */
	public const MAX_NAME = 100;

	/** Most tags on one product. */
	public const MAX_PER_PRODUCT = 50;

	/**
	 * Every tag, loaded once per request.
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
	 * Tags keyed by ID, by name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function loaded(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}
		global $wpdb;
		$tags = self::table( 'tags' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( "SELECT id, name, slug, description FROM {$tags} ORDER BY name, id", ARRAY_A );
		/**
		 * Filters tag rows as they are loaded, before anything is built from them.
		 * A translation plugin uses it to show names and descriptions in the shopper's language;
		 * keep ids and slugs as they are, since lookups match on them.
		 *
		 * @param array<int, array<string, mixed>> $rows Rows.
		 * @param string                           $kind category, tag or brand.
		 */
		$rows = (array) apply_filters( 'zestcart_catalog_rows', $rows ?: array(), 'tag' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$out  = array();
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$out[ (int) $row['id'] ] = array(
				'id'          => (int) $row['id'],
				'name'        => (string) $row['name'],
				'slug'        => (string) $row['slug'],
				'description' => (string) $row['description'],
			);
		}
		$this->cache = $out;
		return $out;
	}

	/**
	 * Every tag, by name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		return array_values( $this->loaded() );
	}

	/**
	 * Every tag with product counts: `count` (not archived) and `active`. For the admin.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_with_counts(): array {
		global $wpdb;
		$links = self::table( 'product_tags' );
		$prods = self::table( 'products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows   = $wpdb->get_results( "SELECT l.tag_id, COUNT(*) AS n, SUM(p.status = 'active') AS active FROM {$links} l JOIN {$prods} p ON p.id = l.product_id AND p.status <> 'archived' GROUP BY l.tag_id", OBJECT_K );
		$counts = $rows ?: array(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$out    = array();
		foreach ( $this->loaded() as $id => $tag ) {
			$tag['count']  = isset( $counts[ $id ] ) ? (int) $counts[ $id ]->n : 0;
			$tag['active'] = isset( $counts[ $id ] ) ? (int) $counts[ $id ]->active : 0;
			$out[]         = $tag;
		}
		return $out;
	}

	/**
	 * One tag, or null.
	 *
	 * @param int $id Tag ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		return $this->loaded()[ $id ] ?? null;
	}

	/**
	 * A tag by slug, or null.
	 *
	 * @param string $slug Slug.
	 * @return array<string, mixed>|null
	 */
	public function find_by_slug( string $slug ): ?array {
		foreach ( $this->loaded() as $tag ) {
			if ( $tag['slug'] === $slug ) {
				return $tag;
			}
		}
		return null;
	}

	/**
	 * A tag by name, whatever its case, or null.
	 *
	 * @param string $name Name.
	 * @return array<string, mixed>|null
	 */
	public function find_by_name( string $name ): ?array {
		$key = self::key( $name );
		foreach ( $this->loaded() as $tag ) {
			if ( self::key( $tag['name'] ) === $key ) {
				return $tag;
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
	 * A clean tag name: plain text, single spaces, no commas (commas separate tags when typed).
	 *
	 * @param mixed $name Raw name.
	 */
	public static function clean_name( $name ): string {
		$name = sanitize_text_field( str_replace( ',', ' ', (string) $name ) );
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $name ) ), 0, self::MAX_NAME );
	}

	/**
	 * Clean, unique tag names from raw input: an array of names, or one comma-separated string.
	 *
	 * @param mixed $raw Names.
	 * @return string[]
	 */
	public static function clean_names( $raw ): array {
		$list = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		$out  = array();
		foreach ( $list as $name ) {
			if ( is_array( $name ) ) {
				$name = $name['name'] ?? ''; // Accept the shape the API returns: [{ id, name, slug }].
			}
			$name = self::clean_name( $name );
			if ( '' !== $name && ! isset( $out[ self::key( $name ) ] ) ) {
				$out[ self::key( $name ) ] = $name;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_PER_PRODUCT );
	}

	// ── Writing ────────────────────────────────────────────────────────

	/**
	 * Validates and saves a tag.
	 *
	 * @param array<string, mixed> $input name, slug, description.
	 * @param int|null             $id    Tag to update, or null to create.
	 * @return int|WP_Error Tag ID, or `zestcart_invalid_tag` with data.fields.
	 */
	public function save( array $input, ?int $id = null ) {
		global $wpdb;
		if ( null !== $id && ! $this->find( $id ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Tag not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$errors = array();
		$name   = self::clean_name( $input['name'] ?? '' );
		if ( '' === $name ) {
			$errors['name'] = __( 'Give the tag a name.', 'zestcart' );
		} else {
			$same = $this->find_by_name( $name );
			if ( $same && $same['id'] !== $id ) {
				$errors['name'] = __( 'There’s already a tag with this name. To combine them, use Merge.', 'zestcart' );
			}
		}
		$clean = array(
			'name'        => $name,
			'slug'        => sanitize_title( (string) ( $input['slug'] ?? '' ) ),
			'description' => wp_kses_post( (string) ( $input['description'] ?? '' ) ),
		);

		/**
		 * Filters tag validation errors.
		 *
		 * @param array<string, string> $errors Errors keyed by field.
		 * @param array                 $clean  Cleaned tag.
		 * @param array                 $input  Raw input.
		 */
		$errors = (array) apply_filters( 'zestcart_tag_validation_errors', $errors, $clean, $input );
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_tag',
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
			$ok                  = false !== $wpdb->insert( self::table( 'tags' ), $clean );
			$id                  = $ok ? (int) $wpdb->insert_id : null;
		} else {
			$ok = false !== $wpdb->update( self::table( 'tags' ), $clean, array( 'id' => $id ) );
		}
		// phpcs:enable
		$this->cache = null;
		if ( ! $ok || null === $id ) {
			return new WP_Error( 'zestcart_db_error', __( 'The tag could not be saved. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires after a tag is saved.
		 *
		 * @param int   $id   Tag ID.
		 * @param array $data Saved data.
		 */
		do_action( 'zestcart_tag_saved', $id, $clean );
		return $id;
	}

	/**
	 * Deletes a tag. Its products stay; they just lose the tag.
	 *
	 * @param int $id Tag ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		if ( ! $this->find( $id ) ) {
			return false;
		}
		/**
		 * Fires just before a tag is deleted.
		 *
		 * @param int $id Tag ID.
		 */
		do_action( 'zestcart_tag_before_delete', $id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table( 'product_tags' ), array( 'tag_id' => $id ), array( '%d' ) );
		$deleted = (bool) $wpdb->delete( self::table( 'tags' ), array( 'id' => $id ), array( '%d' ) );
		// phpcs:enable
		$this->cache = null;
		if ( $deleted ) {
			/**
			 * Fires after a tag is deleted.
			 *
			 * @param int $id Tag ID.
			 */
			do_action( 'zestcart_tag_deleted', $id );
		}
		return $deleted;
	}

	/**
	 * Merges tags into one: their products get that tag instead, and the merged tags are deleted.
	 *
	 * @param int[] $from IDs to merge away.
	 * @param int   $into ID to keep.
	 * @return true|WP_Error
	 */
	public function merge( array $from, int $into ) {
		global $wpdb;
		$from = array_values( array_diff( array_unique( array_map( 'intval', $from ) ), array( $into ) ) );
		if ( ! $this->find( $into ) || ! $from || array_filter( $from, fn( $id ) => ! $this->find( $id ) ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Tag not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$links = self::table( 'product_tags' );
		$tags  = self::table( 'tags' );
		$marks = Sql::marks( $from );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names and placeholders only (Sql::marks); every value is prepared.
		$wpdb->query( 'START TRANSACTION' );
		$ok = false !== $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$links} (product_id, tag_id) SELECT DISTINCT product_id, %d FROM {$links} WHERE tag_id IN ({$marks})", array_merge( array( $into ), $from ) ) );
		$ok = $ok && false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$links} WHERE tag_id IN ({$marks})", $from ) );
		$ok = $ok && false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$tags} WHERE id IN ({$marks})", $from ) );
		if ( $ok ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable
		$this->cache = null;
		if ( ! $ok ) {
			return new WP_Error( 'zestcart_db_error', __( 'The tags could not be merged. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}
		/**
		 * Fires after tags are merged.
		 *
		 * @param int[] $from Merged (now deleted) tag IDs.
		 * @param int   $into Tag that took their products.
		 */
		do_action( 'zestcart_tags_merged', $from, $into );
		return true;
	}

	/**
	 * A slug no other tag uses: "summer", "summer-2"…
	 *
	 * @param string   $slug Wanted slug.
	 * @param int|null $id   Tag being saved.
	 */
	private function unique_slug( string $slug, ?int $id ): string {
		$slug  = '' !== $slug ? mb_substr( $slug, 0, 180 ) : 'tag';
		$taken = array();
		foreach ( $this->loaded() as $tag ) {
			if ( $tag['id'] !== $id ) {
				$taken[ $tag['slug'] ] = true;
			}
		}
		$try = $slug;
		for ( $n = 2; isset( $taken[ $try ] ); $n++ ) {
			$try = $slug . '-' . $n;
		}
		return $try;
	}

	/**
	 * Tag IDs for names, creating the tags that don't exist yet.
	 *
	 * @param string[] $names Clean names (see clean_names()).
	 * @return int[]|WP_Error
	 */
	public function ids_for_names( array $names ) {
		$ids = array();
		foreach ( $names as $name ) {
			$tag = $this->find_by_name( $name );
			if ( $tag ) {
				$ids[] = (int) $tag['id'];
				continue;
			}
			$id = $this->save( array( 'name' => $name ) );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$ids[] = $id;
		}
		return array_values( array_unique( $ids ) );
	}

	// ── Products ───────────────────────────────────────────────────────

	/**
	 * Tags for several products in one query.
	 *
	 * @param int[] $product_ids Products.
	 * @return array<int, array<int, array{id: int, name: string, slug: string}>> Product ID => tags, by name.
	 */
	public function for_products( array $product_ids ): array {
		global $wpdb;
		$product_ids = array_values( array_filter( array_map( 'intval', $product_ids ) ) );
		$out         = array_fill_keys( $product_ids, array() );
		if ( ! $product_ids ) {
			return $out;
		}
		$links = self::table( 'product_tags' );
		$marks = Sql::marks( $product_ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholders only (Sql::marks); every value is prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT product_id, tag_id FROM {$links} WHERE product_id IN ({$marks})", $product_ids ), ARRAY_A );
		$all  = $this->loaded();
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$tag = $all[ (int) $row['tag_id'] ] ?? null;
			if ( $tag ) {
				$out[ (int) $row['product_id'] ][] = array(
					'id'   => $tag['id'],
					'name' => $tag['name'],
					'slug' => $tag['slug'],
				);
			}
		}
		foreach ( $out as &$tags ) {
			usort( $tags, static fn( $a, $b ) => strnatcasecmp( $a['name'], $b['name'] ) );
		}
		return $out;
	}

	/**
	 * A product's tags.
	 *
	 * @param int $product_id Product.
	 * @return array<int, array{id: int, name: string, slug: string}>
	 */
	public function for_product( int $product_id ): array {
		return $this->for_products( array( $product_id ) )[ $product_id ] ?? array();
	}

	/**
	 * Replaces a product's tags, by name. New names become new tags.
	 *
	 * @param int      $product_id Product.
	 * @param string[] $names      Tag names (cleaned again here).
	 */
	public function set_for_product( int $product_id, array $names ): bool {
		global $wpdb;
		$ids = $this->ids_for_names( self::clean_names( $names ) );
		if ( is_wp_error( $ids ) ) {
			return false;
		}
		$links = self::table( 'product_tags' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$ok = false !== $wpdb->delete( $links, array( 'product_id' => $product_id ), array( '%d' ) );
		foreach ( $ids as $id ) {
			$ok = $ok && false !== $wpdb->insert(
				$links,
				array(
					'product_id' => $product_id,
					'tag_id'     => $id,
				),
				array( '%d', '%d' )
			);
		}
		// phpcs:enable
		return $ok;
	}

	/**
	 * Removes a product from every tag (when the product is deleted).
	 *
	 * @param int $product_id Product.
	 */
	public function remove_product( int $product_id ): void {
		global $wpdb;
		$wpdb->delete( self::table( 'product_tags' ), array( 'product_id' => $product_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
