<?php
/**
 * Product categories: a tree in zestcart_categories, linked to products through zestcart_product_categories.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use ZestCart\Support\Sql;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes categories. Available to add-ons as zestcart()->categories.
 */
final class CategoryRepository {

	/** Deepest nesting allowed (a top-level category is depth 0). */
	public const MAX_DEPTH = 4;

	/**
	 * Every category, loaded once per request.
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
	 * Every category in tree order (each parent followed by its children, by position then
	 * name), with depth and path (names from the top).
	 *
	 * @return array<int, array<string, mixed>> Keyed by position in the tree, not by ID.
	 */
	public function all(): array {
		return array_values( $this->ordered() );
	}

	/**
	 * Every category with product counts that include its subcategories (each product
	 * once): `count` (not archived) and `active`. For the admin; the storefront doesn't need it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_with_counts(): array {
		global $wpdb;
		$links = self::table( 'product_categories' );
		$prods = self::table( 'products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( "SELECT l.category_id, l.product_id, p.status FROM {$links} l JOIN {$prods} p ON p.id = l.product_id AND p.status <> 'archived'", ARRAY_A );
		$in   = array();
		foreach ( $rows ?: array() as $r ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$in[ (int) $r['category_id'] ][ (int) $r['product_id'] ] = 'active' === $r['status'];
		}
		$out = array();
		foreach ( $this->ordered() as $id => $cat ) {
			$products = array();
			foreach ( $this->descendants( $id ) as $d ) {
				$products += $in[ $d ] ?? array();
			}
			$cat['count']  = count( $products );
			$cat['active'] = count( array_filter( $products ) );
			$out[]         = $cat;
		}
		return $out;
	}

	/**
	 * IDs of categories that have at least one active product, directly or in a
	 * subcategory. The storefront hides the rest from its category links.
	 *
	 * @return array<int, true> ID => true.
	 */
	public function with_products(): array {
		global $wpdb;
		$links = self::table( 'product_categories' );
		$prods = self::table( 'products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$ids = $wpdb->get_col( "SELECT DISTINCT l.category_id FROM {$links} l JOIN {$prods} p ON p.id = l.product_id AND p.status = 'active' AND p.visibility = 'visible'" );
		$out = array();
		foreach ( $ids as $id ) {
			foreach ( $this->ancestors( (int) $id ) as $cat ) {
				$out[ (int) $cat['id'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * Categories keyed by ID, in tree order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function ordered(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}
		global $wpdb;
		$cats = self::table( 'categories' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( "SELECT * FROM {$cats} ORDER BY position, name, id", ARRAY_A );
		/**
		 * Filters category rows as they are loaded, before anything is built from them.
		 * A translation plugin uses it to show names and descriptions in the shopper's language;
		 * keep ids and slugs as they are, since lookups match on them.
		 *
		 * @param array<int, array<string, mixed>> $rows Rows.
		 * @param string                           $kind category, tag or brand.
		 */
		$rows = (array) apply_filters( 'zestcart_catalog_rows', $rows ?: array(), 'category' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found

		// A category whose parent is gone (deleted outside ZestCart) shows at the top level.
		$exists   = array_flip( array_map( 'intval', array_column( $rows ?: array(), 'id' ) ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$children = array();
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$parent                = isset( $exists[ (int) $row['parent_id'] ] ) && (int) $row['parent_id'] !== (int) $row['id'] ? (int) $row['parent_id'] : 0;
			$row['parent_id']      = $parent;
			$children[ $parent ][] = $row;
		}
		$out  = array();
		$walk = function ( int $under, int $depth, array $path ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $under ] ?? array() as $row ) {
				$id = (int) $row['id'];
				if ( isset( $out[ $id ] ) ) {
					continue; // A loop written outside ZestCart: show each category once.
				}
				$out[ $id ] = array(
					'id'          => $id,
					'parent_id'   => (int) $row['parent_id'],
					'name'        => (string) $row['name'],
					'slug'        => (string) $row['slug'],
					'description' => (string) $row['description'],
					'image_id'    => null === $row['image_id'] ? null : (int) $row['image_id'],
					'position'    => (int) $row['position'],
					'depth'       => $depth,
					'path'        => array_merge( $path, array( (string) $row['name'] ) ),
				);
				$walk( $id, $depth + 1, $out[ $id ]['path'] );
			}
		};
		$walk( 0, 0, array() );

		$this->cache = $out;
		return $out;
	}

	/**
	 * One category, or null.
	 *
	 * @param int $id Category ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		$cat = $this->ordered()[ $id ] ?? null;
		if ( $cat ) {
			$cat['image'] = ProductRepository::image( $cat['image_id'], 'medium' );
		}
		return $cat;
	}

	/**
	 * A category by slug, or null.
	 *
	 * @param string $slug Slug.
	 * @return array<string, mixed>|null
	 */
	public function find_by_slug( string $slug ): ?array {
		foreach ( $this->ordered() as $cat ) {
			if ( $cat['slug'] === $slug ) {
				return $this->find( $cat['id'] );
			}
		}
		return null;
	}

	/**
	 * Direct children of a category (0 = top level), in order.
	 *
	 * @param int $id Parent ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function children( int $id ): array {
		return array_values( array_filter( $this->ordered(), static fn( $c ) => $c['parent_id'] === $id ) );
	}

	/**
	 * A category's ID and every ID below it.
	 *
	 * @param int $id Category ID.
	 * @return int[]
	 */
	public function descendants( int $id ): array {
		$all = $this->ordered();
		if ( ! isset( $all[ $id ] ) ) {
			return array();
		}
		$ids   = array( $id );
		$found = true;
		while ( $found ) {
			$found = false;
			foreach ( $all as $cat ) {
				if ( in_array( $cat['parent_id'], $ids, true ) && ! in_array( $cat['id'], $ids, true ) ) {
					$ids[] = $cat['id'];
					$found = true;
				}
			}
		}
		return $ids;
	}

	/**
	 * The categories from the top down to this one.
	 *
	 * @param int $id Category ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function ancestors( int $id ): array {
		$all   = $this->ordered();
		$chain = array();
		$seen  = array();
		while ( isset( $all[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			array_unshift( $chain, $all[ $id ] );
			$id = $all[ $id ]['parent_id'];
		}
		return $chain;
	}

	// ── Writing ────────────────────────────────────────────────────────

	/**
	 * Checks raw input. Returns the clean category or `zestcart_invalid_category` with data.fields.
	 *
	 * @param array<string, mixed> $input name, slug, parent_id, description, image_id, position.
	 * @param int|null             $id    Category being edited.
	 * @return array<string, mixed>|WP_Error
	 */
	public function validate( array $input, ?int $id = null ) {
		$errors = array();
		$name   = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
		if ( '' === $name ) {
			$errors['name'] = __( 'Give the category a name.', 'zestcart' );
		}
		$parent = absint( $input['parent_id'] ?? 0 );
		if ( $parent ) {
			$all = $this->ordered();
			if ( ! isset( $all[ $parent ] ) ) {
				$errors['parent_id'] = __( 'That parent category no longer exists.', 'zestcart' );
			} elseif ( null !== $id && in_array( $parent, $this->descendants( $id ), true ) ) {
				$errors['parent_id'] = __( 'A category can’t sit inside itself or one of its own subcategories.', 'zestcart' );
			} elseif ( $all[ $parent ]['depth'] + 1 + $this->height( $id ) > self::MAX_DEPTH ) {
				/* translators: %d: number of levels. */
				$errors['parent_id'] = sprintf( __( 'Categories can be nested at most %d levels deep.', 'zestcart' ), self::MAX_DEPTH + 1 );
			}
		}
		$image = absint( $input['image_id'] ?? 0 );
		$clean = array(
			'name'        => mb_substr( $name, 0, 200 ),
			'slug'        => sanitize_title( (string) ( $input['slug'] ?? '' ) ),
			'parent_id'   => $parent,
			'description' => wp_kses_post( (string) ( $input['description'] ?? '' ) ),
			'image_id'    => $image && wp_attachment_is_image( $image ) ? $image : null,
			'position'    => isset( $input['position'] ) ? (int) $input['position'] : null,
		);

		/**
		 * Filters category validation errors.
		 *
		 * @param array<string, string> $errors Errors keyed by field.
		 * @param array                 $clean  Cleaned category.
		 * @param array                 $input  Raw input.
		 */
		$errors = (array) apply_filters( 'zestcart_category_validation_errors', $errors, $clean, $input );
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_category',
				__( 'Please fix the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		return $clean;
	}

	/**
	 * Levels below a category (0 when it has no children, or for a new one).
	 *
	 * @param int|null $id Category ID.
	 */
	private function height( ?int $id ): int {
		if ( null === $id ) {
			return 0;
		}
		$all  = $this->ordered();
		$base = $all[ $id ]['depth'] ?? 0;
		$max  = 0;
		foreach ( $this->descendants( $id ) as $d ) {
			$max = max( $max, ( $all[ $d ]['depth'] ?? 0 ) - $base );
		}
		return $max;
	}

	/**
	 * Validates and saves a category.
	 *
	 * @param array<string, mixed> $input Raw input (see validate()).
	 * @param int|null             $id    Category to update, or null to create.
	 * @return int|WP_Error Category ID.
	 */
	public function save( array $input, ?int $id = null ) {
		global $wpdb;
		if ( null !== $id && ! isset( $this->ordered()[ $id ] ) ) {
			return new WP_Error( 'zestcart_not_found', __( 'Category not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$clean = $this->validate( $input, $id );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$now                 = current_time( 'mysql', true );
		$clean['slug']       = $this->unique_slug( '' !== $clean['slug'] ? $clean['slug'] : sanitize_title( $clean['name'] ), $id );
		$clean['updated_at'] = $now;
		if ( null === $clean['position'] ) {
			if ( null === $id || $this->ordered()[ $id ]['parent_id'] !== $clean['parent_id'] ) {
				// New, or moved to another parent: last among its new siblings.
				$siblings          = $this->children( $clean['parent_id'] );
				$clean['position'] = $siblings ? max( array_column( $siblings, 'position' ) ) + 1 : 0;
			} else {
				unset( $clean['position'] );
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( null === $id ) {
			$clean['created_at'] = $now;
			$ok                  = false !== $wpdb->insert( self::table( 'categories' ), $clean );
			$id                  = $ok ? (int) $wpdb->insert_id : null;
		} else {
			$ok = false !== $wpdb->update( self::table( 'categories' ), $clean, array( 'id' => $id ) );
		}
		// phpcs:enable
		$this->cache = null;
		if ( ! $ok || null === $id ) {
			return new WP_Error( 'zestcart_db_error', __( 'The category could not be saved. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}

		/**
		 * Fires after a category is saved.
		 *
		 * @param int   $id   Category ID.
		 * @param array $data Saved data.
		 */
		do_action( 'zestcart_category_saved', $id, $clean );
		return $id;
	}

	/**
	 * Deletes a category. Its subcategories move up to its parent; its products stay
	 * (they just leave this category).
	 *
	 * @param int $id Category ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$cat = $this->ordered()[ $id ] ?? null;
		if ( ! $cat ) {
			return false;
		}
		/**
		 * Fires just before a category is deleted.
		 *
		 * @param int $id Category ID.
		 */
		do_action( 'zestcart_category_before_delete', $id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->update( self::table( 'categories' ), array( 'parent_id' => $cat['parent_id'] ), array( 'parent_id' => $id ), array( '%d' ), array( '%d' ) );
		$wpdb->delete( self::table( 'product_categories' ), array( 'category_id' => $id ), array( '%d' ) );
		$deleted = (bool) $wpdb->delete( self::table( 'categories' ), array( 'id' => $id ), array( '%d' ) );
		if ( $deleted ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable
		$this->cache = null;
		if ( $deleted ) {
			/**
			 * Fires after a category is deleted.
			 *
			 * @param int $id Category ID.
			 */
			do_action( 'zestcart_category_deleted', $id );
		}
		return $deleted;
	}

	/**
	 * Saves a new arrangement (drag and drop): each item's parent and position.
	 *
	 * @param array<int, array<string, mixed>> $items Every category being moved: id, parent_id, position.
	 * @return true|WP_Error
	 */
	public function reorder( array $items ) {
		global $wpdb;
		$all     = $this->ordered();
		$parents = array_map( static fn( $c ) => $c['parent_id'], $all );
		$pos     = array();
		foreach ( $items as $item ) {
			$id     = absint( $item['id'] ?? 0 );
			$parent = absint( $item['parent_id'] ?? 0 );
			if ( ! isset( $all[ $id ] ) || ( $parent && ! isset( $all[ $parent ] ) ) ) {
				return new WP_Error( 'zestcart_invalid_order', __( 'A category in the new order no longer exists. Reload and try again.', 'zestcart' ), array( 'status' => 422 ) );
			}
			$parents[ $id ] = $parent;
			$pos[ $id ]     = (int) ( $item['position'] ?? 0 );
		}
		// The new tree must have no loops and respect the depth limit.
		foreach ( array_keys( $parents ) as $id ) {
			$depth = 0;
			$at    = $id;
			while ( $parents[ $at ] ?? 0 ) {
				$at = $parents[ $at ];
				if ( ++$depth > self::MAX_DEPTH || $at === $id ) {
					return new WP_Error( 'zestcart_invalid_order', __( 'That would nest categories too deeply or inside themselves.', 'zestcart' ), array( 'status' => 422 ) );
				}
			}
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		foreach ( $pos as $id => $position ) {
			$wpdb->update(
				self::table( 'categories' ),
				array(
					'parent_id' => $parents[ $id ],
					'position'  => $position,
				),
				array( 'id' => $id )
			);
		}
		// phpcs:enable
		$this->cache = null;
		return true;
	}

	/**
	 * A slug no other category uses: "shoes", "shoes-2"…
	 *
	 * @param string   $slug Wanted slug.
	 * @param int|null $id   Category being saved.
	 */
	private function unique_slug( string $slug, ?int $id ): string {
		$slug  = '' !== $slug ? mb_substr( $slug, 0, 180 ) : 'category';
		$taken = array();
		foreach ( $this->ordered() as $cat ) {
			if ( $cat['id'] !== $id ) {
				$taken[ $cat['slug'] ] = true;
			}
		}
		$try = $slug;
		for ( $n = 2; isset( $taken[ $try ] ); $n++ ) {
			$try = $slug . '-' . $n;
		}
		return $try;
	}

	// ── Products ───────────────────────────────────────────────────────

	/**
	 * Category IDs for several products in one query.
	 *
	 * @param int[] $product_ids Products.
	 * @return array<int, int[]> Product ID => category IDs (tree order).
	 */
	public function for_products( array $product_ids ): array {
		global $wpdb;
		$product_ids = array_values( array_filter( array_map( 'intval', $product_ids ) ) );
		$out         = array_fill_keys( $product_ids, array() );
		if ( ! $product_ids ) {
			return $out;
		}
		$links = self::table( 'product_categories' );
		$marks = Sql::marks( $product_ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholders only (Sql::marks); every value is prepared.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT product_id, category_id FROM {$links} WHERE product_id IN ({$marks})", $product_ids ), ARRAY_A );
		$order = array_flip( array_keys( $this->ordered() ) );
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			if ( isset( $order[ (int) $row['category_id'] ] ) ) {
				$out[ (int) $row['product_id'] ][] = (int) $row['category_id'];
			}
		}
		foreach ( $out as &$ids ) {
			usort( $ids, static fn( $a, $b ) => $order[ $a ] <=> $order[ $b ] );
		}
		return $out;
	}

	/**
	 * A product's category IDs.
	 *
	 * @param int $product_id Product.
	 * @return int[]
	 */
	public function for_product( int $product_id ): array {
		return $this->for_products( array( $product_id ) )[ $product_id ] ?? array();
	}

	/**
	 * Replaces a product's categories. Unknown IDs are ignored.
	 *
	 * @param int   $product_id   Product.
	 * @param int[] $category_ids Categories.
	 */
	public function set_for_product( int $product_id, array $category_ids ): bool {
		global $wpdb;
		$all   = $this->ordered();
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', $category_ids ), static fn( $id ) => isset( $all[ $id ] ) ) ) );
		$links = self::table( 'product_categories' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$ok = false !== $wpdb->delete( $links, array( 'product_id' => $product_id ), array( '%d' ) );
		foreach ( $ids as $id ) {
			$ok = $ok && false !== $wpdb->insert(
				$links,
				array(
					'product_id'  => $product_id,
					'category_id' => $id,
				),
				array( '%d', '%d' )
			);
		}
		// phpcs:enable
		$this->cache = null;
		return $ok;
	}

	/**
	 * Clean category IDs for a product: existing ones only, in tree order.
	 *
	 * @param mixed $raw IDs.
	 * @return int[]
	 */
	public function clean_ids( $raw ): array {
		$all = $this->ordered();
		$ids = array_unique( array_filter( array_map( 'absint', (array) $raw ), static fn( $id ) => isset( $all[ $id ] ) ) );
		return array_values( array_intersect( array_keys( $all ), $ids ) );
	}
}
