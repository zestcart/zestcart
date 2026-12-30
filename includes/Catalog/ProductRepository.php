<?php
/**
 * Product storage.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use ZestCart\Support\Sql;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes products and their variants in the zestcart_ tables.
 *
 * All writes for one product run in a single transaction, so a product and
 * its variants are never half-saved.
 */
final class ProductRepository {

	private const OPTIONS_META = '_options';

	/**
	 * Columns that list() may sort by.
	 */
	private const ORDER_BY = array(
		'created_at' => 'p.created_at',
		'updated_at' => 'p.updated_at',
		'name'       => 'p.name',
		'price'      => 'p.price',
		'stock'      => 'stock_total',
		'rating'     => 'p.rating_average',
	);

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
	 * What one unit costs the store now (store currency, minor units), or null when no cost
	 * price is set. A variant without its own cost uses the product's.
	 *
	 * @param int      $product_id Product.
	 * @param int|null $variant_id Variant.
	 */
	public function unit_cost( int $product_id, ?int $variant_id ): ?int {
		global $wpdb;
		$products = self::table( 'products' );
		$variants = self::table( 'product_variants' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cost = $variant_id
			? $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(v.cost_price, p.cost_price) FROM {$variants} v JOIN {$products} p ON p.id = v.product_id WHERE v.id = %d AND v.product_id = %d", $variant_id, $product_id ) )
			: $wpdb->get_var( $wpdb->prepare( "SELECT cost_price FROM {$products} WHERE id = %d", $product_id ) );
		// phpcs:enable
		return null === $cost ? null : (int) $cost;
	}

	/**
	 * One product with variants, options and image URLs, or null.
	 *
	 * @param int $id Product ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$products = self::table( 'products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$products} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}

		$variants_table = self::table( 'product_variants' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$variants = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$variants_table} WHERE product_id = %d ORDER BY position, id", $id ), ARRAY_A );

		$product                 = $this->hydrate( $row );
		$product['variants']     = array_map( array( $this, 'hydrate_variant' ), $variants ?: array() ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$product['options']      = $this->get_meta( $id, self::OPTIONS_META, array() );
		$product['downloads']    = $this->downloads( $id );
		$product['subscription'] = \ZestCart\Subscriptions\Plan::from( $this->get_meta( $id, \ZestCart\Subscriptions\Plan::META, array() ) );
		$product['tabs']         = (array) $this->get_meta( $id, \ZestCart\Frontend\ProductPage::TABS_META, array() );
		$product['related_ids']  = array_map( 'intval', (array) $this->get_meta( $id, \ZestCart\Frontend\ProductPage::RELATED_META, array() ) );
		$product['related']      = $this->refs( $product['related_ids'] );
		$product['category_ids'] = zestcart()->categories->for_product( $id );
		$product['categories']   = self::category_refs( $product['category_ids'] );
		$product['tags']         = zestcart()->tags->for_product( $id );
		$product['brand']        = zestcart()->brands->ref( $product['brand_id'] );
		$product['image']        = self::image( $product['image_id'], 'medium' );
		$product['gallery']      = array_values( array_filter( array_map( static fn( $gid ) => self::image( $gid, 'thumbnail' ), $product['gallery_ids'] ) ) );
		return $product;
	}

	/**
	 * Download settings of a digital product (or one with variants delivered as downloads): files,
	 * per-purchase limit, expiry in days. A file with `variants` goes only to buyers of those options.
	 *
	 * @param int $id Product ID.
	 * @return array{files: array<int, array{id: string, name: string, size: int, variants?: string[]}>, limit: int|null, expiry_days: int|null}
	 */
	public function downloads( int $id ): array {
		$d = $this->get_meta( $id, Downloads::META, array() );
		return array(
			'files'       => is_array( $d['files'] ?? null ) ? $d['files'] : array(),
			'limit'       => isset( $d['limit'] ) ? (int) $d['limit'] : null,
			'expiry_days' => isset( $d['expiry_days'] ) ? (int) $d['expiry_days'] : null,
		);
	}

	/**
	 * One product by slug.
	 *
	 * @param string $slug Slug.
	 * @return array<string, mixed>|null
	 */
	public function find_by_slug( string $slug ): ?array {
		global $wpdb;
		$products = self::table( 'products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$products} WHERE slug = %s", $slug ) );
		return $id ? $this->find( $id ) : null;
	}

	/**
	 * The product that owns a SKU (its own, or one of its variants'), as its ID.
	 *
	 * @param string $sku SKU (exact).
	 * @return array{product_id: int, variant_id: int|null}|null
	 */
	public function find_by_sku( string $sku ): ?array {
		global $wpdb;
		$sku = trim( $sku );
		if ( '' === $sku ) {
			return null;
		}
		$products = self::table( 'products' );
		$variants = self::table( 'product_variants' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$products} WHERE sku = %s LIMIT 1", $sku ) );
		if ( $id ) {
			return array(
				'product_id' => $id,
				'variant_id' => null,
			);
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, product_id FROM {$variants} WHERE sku = %s LIMIT 1", $sku ), ARRAY_A );
		// phpcs:enable
		return $row ? array(
			'product_id' => (int) $row['product_id'],
			'variant_id' => (int) $row['id'],
		) : null;
	}

	/**
	 * Checks raw input without saving it (a dry run for imports). SKUs already used by
	 * other products are only caught by save_input().
	 *
	 * @param array<string, mixed> $input Raw product (see ProductValidator).
	 * @return array<string, mixed>|WP_Error Clean product, or `zestcart_invalid_product` with data.fields.
	 */
	public function validate_input( array $input ) {
		return ( new ProductValidator() )->validate( $input );
	}

	/**
	 * Validates raw input (the same shape the admin sends) and saves it. For add-ons
	 * that create or update products (imports, syncs).
	 *
	 * @param array<string, mixed> $input Raw product (see ProductValidator).
	 * @param int|null             $id    Product to update, or null to create.
	 * @return int|WP_Error Product ID, or `zestcart_invalid_product` with data.fields.
	 */
	public function save_input( array $input, ?int $id = null ) {
		$clean = $this->validate_input( $input );
		return is_wp_error( $clean ) ? $clean : $this->save( $clean, $id );
	}

	/**
	 * Paged product list for the admin table.
	 *
	 * @param array<string, mixed> $args search, status ('any' = not archived), type, category, tag, brand, visibility,
	 *                                   include / exclude (product IDs), page, per_page, orderby ('include' keeps the
	 *                                   include order), order.
	 * @return array{items: array<int, array<string, mixed>>, total: int, counts: array<string, int>}
	 */
	public function list( array $args ): array {
		global $wpdb;
		$products = self::table( 'products' );
		$variants = self::table( 'product_variants' );

		$where  = array( '1=1' );
		$params = array();

		$status = (string) ( $args['status'] ?? 'any' );
		if ( 'any' === $status ) {
			$where[] = "p.status <> 'archived'";
		} elseif ( in_array( $status, ProductValidator::STATUSES, true ) ) {
			$where[]  = 'p.status = %s';
			$params[] = $status;
		}

		$type = (string) ( $args['type'] ?? '' );
		if ( in_array( $type, ProductValidator::TYPES, true ) ) {
			$where[]  = 'p.type = %s';
			$params[] = $type;
		}

		// Visibility: the storefront lists only 'visible' products.
		if ( in_array( $args['visibility'] ?? '', array( 'visible', 'hidden' ), true ) ) {
			$where[]  = 'p.visibility = %s';
			$params[] = $args['visibility'];
		}

		// Tag (ID or slug).
		$tag = $args['tag'] ?? '';
		if ( '' !== (string) $tag && 0 !== $tag ) {
			$found    = is_numeric( $tag ) ? zestcart()->tags->find( (int) $tag ) : zestcart()->tags->find_by_slug( (string) $tag );
			$links    = self::table( 'product_tags' );
			$where[]  = "EXISTS (SELECT 1 FROM {$links} pt WHERE pt.product_id = p.id AND pt.tag_id = %d)";
			$params[] = $found ? (int) $found['id'] : 0;
		}

		// Brand (ID or slug).
		$brand = $args['brand'] ?? '';
		if ( '' !== (string) $brand && 0 !== $brand ) {
			$found    = is_numeric( $brand ) ? zestcart()->brands->find( (int) $brand ) : zestcart()->brands->find_by_slug( (string) $brand );
			$where[]  = 'p.brand_id = %d';
			$params[] = $found ? (int) $found['id'] : 0;
		}

		// Category (ID or slug), including its subcategories.
		$category = $args['category'] ?? '';
		if ( '' !== (string) $category && 0 !== $category ) {
			$cat     = is_numeric( $category ) ? zestcart()->categories->find( (int) $category ) : zestcart()->categories->find_by_slug( (string) $category );
			$ids     = $cat ? zestcart()->categories->descendants( (int) $cat['id'] ) : array( 0 );
			$links   = self::table( 'product_categories' );
			$where[] = "EXISTS (SELECT 1 FROM {$links} pc WHERE pc.product_id = p.id AND pc.category_id IN (" . Sql::marks( $ids ) . '))';
			$params  = array_merge( $params, Sql::values( $ids ) );
		}

		// Only these products (include), or all but these (exclude): lists of IDs.
		$include = array_values( array_filter( array_map( 'intval', (array) ( $args['include'] ?? array() ) ) ) );
		if ( array_key_exists( 'include', $args ) ) {
			$where[] = 'p.id IN (' . Sql::marks( $include ) . ')';
			$params  = array_merge( $params, Sql::values( $include ) );
		}
		$exclude = array_values( array_filter( array_map( 'intval', (array) ( $args['exclude'] ?? array() ) ) ) );
		if ( $exclude ) {
			$where[] = 'p.id NOT IN (' . Sql::marks( $exclude ) . ')';
			$params  = array_merge( $params, Sql::values( $exclude ) );
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			/**
			 * Filters extra product ids a search matches, such as products whose
			 * translated name contains the words.
			 *
			 * @param int[]  $ids    Product ids.
			 * @param string $search Search words.
			 */
			$also     = array_values( array_filter( array_map( 'intval', (array) apply_filters( 'zestcart_product_search_ids', array(), $search ) ) ) );
			$also_sql = $also ? ' OR p.id IN (' . Sql::marks( $also ) . ')' : '';
			$where[]  = "(p.name LIKE %s OR p.sku LIKE %s OR EXISTS (SELECT 1 FROM {$variants} sv WHERE sv.product_id = p.id AND sv.sku LIKE %s){$also_sql})";
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params   = $also ? array_merge( $params, Sql::values( $also ) ) : $params;
		}

		$order_by     = self::ORDER_BY[ (string) ( $args['orderby'] ?? 'created_at' ) ] ?? 'p.created_at';
		$order_params = array();
		if ( 'include' === ( $args['orderby'] ?? '' ) && $include ) {
			$order_by     = 'FIELD(p.id, ' . Sql::marks( $include ) . ')'; // The order the IDs were given in.
			$order_params = Sql::values( $include );
		}
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) || 'include' === ( $args['orderby'] ?? '' ) ? 'ASC' : 'DESC';
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where_sql = implode( ' AND ', $where );

		// Variant aggregates: count, price range, managed stock total.
		$sql = "SELECT p.*, v.variant_count, v.price_min, v.price_max, v.variant_stock,
				COALESCE(v.variant_stock, CASE WHEN p.manage_stock = 1 THEN p.stock_quantity END) AS stock_total
			FROM {$products} p
			LEFT JOIN (
				SELECT product_id, COUNT(*) AS variant_count, MIN(price) AS price_min, MAX(price) AS price_max,
					SUM(CASE WHEN manage_stock = 1 THEN stock_quantity END) AS variant_stock
				FROM {$variants} GROUP BY product_id
			) v ON v.product_id = p.id
			WHERE {$where_sql}
			ORDER BY {$order_by} {$order}, p.id {$order}
			LIMIT %d OFFSET %d";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and ORDER BY are whitelisted; values are prepared.
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, $order_params, array( $per_page, $offset ) ) ), ARRAY_A );
		$count = "SELECT COUNT(*) FROM {$products} p WHERE {$where_sql}";
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count, $params ) ) : $wpdb->get_var( $count ) );

		$count_rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$products} GROUP BY status", ARRAY_A );
		// Subscription plans for this page in one query (shown as "₹499 / month").
		$plans = array();
		if ( $rows ) {
			$meta  = self::table( 'product_meta' );
			$ids   = array_map( 'intval', array_column( $rows, 'id' ) );
			$marks = Sql::marks( $ids );
			$plans = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, meta_value FROM {$meta} WHERE meta_key = %s AND object_id IN ({$marks})", array_merge( array( \ZestCart\Subscriptions\Plan::META ), $ids ) ), OBJECT_K ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
		// phpcs:enable

		$counts = array_fill_keys( ProductValidator::STATUSES, 0 );
		foreach ( $count_rows ?: array() as $c ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$counts[ $c['status'] ] = (int) $c['n'];
		}
		$counts['any'] = $counts['draft'] + $counts['active'];

		$items   = array();
		$in_cats = zestcart()->categories->for_products( array_map( 'intval', array_column( $rows ?: array(), 'id' ) ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$tagged  = zestcart()->tags->for_products( array_map( 'intval', array_column( $rows ?: array(), 'id' ) ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		foreach ( $rows ?: array() as $row ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$item                  = $this->hydrate( $row );
			$item['category_ids']  = $in_cats[ (int) $row['id'] ] ?? array();
			$item['categories']    = self::category_refs( $item['category_ids'] );
			$item['tags']          = $tagged[ (int) $row['id'] ] ?? array();
			$item['brand']         = zestcart()->brands->ref( $item['brand_id'] );
			$item['subscription']  = isset( $plans[ $row['id'] ] ) ? \ZestCart\Subscriptions\Plan::from( json_decode( (string) $plans[ $row['id'] ]->meta_value, true ) ) : \ZestCart\Subscriptions\Plan::none();
			$item['variant_count'] = (int) ( $row['variant_count'] ?? 0 );
			$item['price_min']     = null === $row['price_min'] ? $item['price'] : (int) $row['price_min'];
			$item['price_max']     = null === $row['price_max'] ? $item['price'] : (int) $row['price_max'];
			$item['stock_total']   = null === $row['stock_total'] ? null : (int) $row['stock_total'];
			$item['image']         = self::image( $item['image_id'], 'thumbnail' );
			$items[]               = $item;
		}

		return array(
			'items'  => $items,
			'total'  => $total,
			'counts' => $counts,
		);
	}

	/**
	 * Creates or updates a product from validated data.
	 *
	 * @param array<string, mixed> $data Output of ProductValidator::validate().
	 * @param int|null             $id   Product to update, or null to create.
	 * @return int|WP_Error Product ID.
	 */
	public function save( array $data, ?int $id = null ) {
		global $wpdb;

		$sku_error = $this->check_skus( $data, $id );
		if ( $sku_error ) {
			return $sku_error;
		}

		// Brand: left out (null) keeps the product's own; a new name becomes a new brand.
		if ( isset( $data['brand'] ) ) {
			$brand = zestcart()->brands->resolve( $data['brand'] );
			if ( is_wp_error( $brand ) ) {
				return new WP_Error(
					'zestcart_invalid_product',
					__( 'Please fix the highlighted fields.', 'zestcart' ),
					array(
						'status' => 422,
						'fields' => array( 'brand' => $brand->get_error_message() ),
					)
				);
			}
			$data['brand_id'] = $brand ? $brand : null;
		}

		$now      = current_time( 'mysql', true );
		$variants = $data['variants'];
		$options  = $data['options'];

		$data['slug'] = $this->unique_slug( '' !== $data['slug'] ? $data['slug'] : sanitize_title( $data['name'] ), $id );
		$data         = $this->derive_stock( $data );

		$row                     = array_intersect_key(
			$data,
			array_flip(
				array(
					'type',
					'digital',
					'status',
					'visibility',
					'shipping_class',
					'brand_id',
					'name',
					'slug',
					'sku',
					'description',
					'short_description',
					'price',
					'compare_at_price',
					'cost_price',
					'manage_stock',
					'stock_quantity',
					'stock_status',
					'allow_backorders',
					'low_stock_threshold',
					'quantity_min',
					'quantity_max',
					'quantity_step',
					'order_limits_exempt',
					'weight',
					'length',
					'width',
					'height',
					'tax_class',
					'image_id',
					'external_url',
				)
			)
		);
		$row['manage_stock']     = (int) $row['manage_stock'];
		$row['digital']          = (int) ! empty( $row['digital'] );
		$row['allow_backorders'] = (int) $row['allow_backorders'];
		if ( array_key_exists( 'order_limits_exempt', $row ) ) {
			$row['order_limits_exempt'] = (int) $row['order_limits_exempt'];
		}
		$row['gallery_ids'] = wp_json_encode( $data['gallery_ids'] );
		$row['updated_at']  = $now;

		// Variable products list and sort by their lowest variant price.
		if ( 'variable' === $data['type'] ) {
			$prices       = array_filter( array_column( $variants, 'price' ), 'is_int' );
			$row['price'] = $prices ? min( $prices ) : null;
		}

		$products = self::table( 'products' );

		// Stock before the save, so the history can show what an edit changed.
		$stock_before = null === $id ? array() : StockLog::snapshot( $id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' );
		if ( null === $id ) {
			$row['created_at'] = $now;
			$ok                = false !== $wpdb->insert( $products, $row );
			$id                = $ok ? (int) $wpdb->insert_id : null;
		} else {
			$ok = false !== $wpdb->update( $products, $row, array( 'id' => $id ) );
		}

		$ok = $ok && null !== $id
			&& $this->sync_variants( $id, 'variable' === $data['type'] ? $variants : array(), $now )
			&& $this->set_meta( $id, self::OPTIONS_META, 'variable' === $data['type'] ? $options : array() )
			&& $this->set_meta( $id, Downloads::META, ( 'digital' === $data['type'] || ! empty( $data['digital'] ) ) && ! empty( $data['downloads']['files'] ) ? $data['downloads'] : array() )
			&& $this->set_meta( $id, \ZestCart\Subscriptions\Plan::META, ! empty( $data['subscription']['enabled'] ) ? $data['subscription'] : array() )
			// Left out of the input (null): keep the product's categories as they are.
			&& ( ! isset( $data['category_ids'] ) || zestcart()->categories->set_for_product( $id, (array) $data['category_ids'] ) )
			// The same for tags.
			&& ( ! isset( $data['tags'] ) || zestcart()->tags->set_for_product( $id, (array) $data['tags'] ) )
			// And for the product's own tabs and picked related products.
			&& ( ! isset( $data['tabs'] ) || $this->set_meta( $id, \ZestCart\Frontend\ProductPage::TABS_META, $data['tabs'] ) )
			&& ( ! isset( $data['related_ids'] ) || $this->set_meta( $id, \ZestCart\Frontend\ProductPage::RELATED_META, array_values( array_diff( $data['related_ids'], array( $id ) ) ) ) );

		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'zestcart_db_error', __( 'The product could not be saved. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
		StockLog::record_edit( $id, $stock_before );

		/**
		 * Fires after a product and its variants are saved.
		 *
		 * @param int   $id   Product ID.
		 * @param array $data Saved data.
		 */
		do_action( 'zestcart_product_saved', $id, $data );

		return $id;
	}

	/**
	 * Permanently deletes a product, its variants and meta.
	 * Past orders keep their own copy of name, SKU and price.
	 *
	 * @param int $id Product ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		/**
		 * Fires just before a product is deleted.
		 *
		 * @param int $id Product ID.
		 */
		do_action( 'zestcart_product_before_delete', $id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' );
		$deleted = $wpdb->delete( self::table( 'products' ), array( 'id' => $id ), array( '%d' ) );
		$wpdb->delete( self::table( 'product_variants' ), array( 'product_id' => $id ), array( '%d' ) );
		$wpdb->delete( self::table( 'product_meta' ), array( 'object_id' => $id ), array( '%d' ) );
		$wpdb->delete( self::table( 'product_categories' ), array( 'product_id' => $id ), array( '%d' ) );
		zestcart()->tags->remove_product( $id );
		if ( $deleted ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable

		if ( $deleted ) {
			StockLog::forget( $id );
			/**
			 * Fires after a product is deleted.
			 *
			 * @param int $id Product ID.
			 */
			do_action( 'zestcart_product_deleted', $id );
		}
		return (bool) $deleted;
	}

	/**
	 * Inserts, updates and removes variants to match $variants.
	 *
	 * @param int                              $product_id Product ID.
	 * @param array<int, array<string, mixed>> $variants   Clean variants (id 0 = new).
	 * @param string                           $now        UTC timestamp.
	 * @return bool False if any write failed (the caller rolls back).
	 */
	private function sync_variants( int $product_id, array $variants, string $now ): bool {
		global $wpdb;
		$table = self::table( 'product_variants' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE product_id = %d", $product_id ) ) );
		$kept     = array();

		foreach ( $variants as $position => $v ) {
			$row = array(
				'product_id'       => $product_id,
				'sku'              => $v['sku'],
				'attributes'       => wp_json_encode( $v['attributes'] ),
				'price'            => $v['price'],
				'compare_at_price' => $v['compare_at_price'],
				'cost_price'       => $v['cost_price'],
				'manage_stock'     => (int) $v['manage_stock'],
				'stock_quantity'   => $v['stock_quantity'],
				'stock_status'     => $this->variant_stock_status( $v ),
				'weight'           => $v['weight'],
				'image_id'         => $v['image_id'],
				'quantity_min'     => $v['quantity_min'] ?? null,
				'quantity_max'     => $v['quantity_max'] ?? null,
				'quantity_step'    => $v['quantity_step'] ?? null,
				'position'         => $position,
				'updated_at'       => $now,
			);

			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			if ( $v['id'] && in_array( $v['id'], $existing, true ) ) {
				if ( false === $wpdb->update( $table, $row, array( 'id' => $v['id'] ) ) ) {
					return false;
				}
				$kept[] = $v['id'];
			} else {
				$row['created_at'] = $now;
				if ( false === $wpdb->insert( $table, $row ) ) {
					return false;
				}
			}
			// phpcs:enable
		}

		foreach ( array_diff( $existing, $kept ) as $gone ) {
			if ( false === $wpdb->delete( $table, array( 'id' => $gone ), array( '%d' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
		}
		return true;
	}

	/**
	 * Stock status follows the quantity when stock is tracked.
	 *
	 * @param array<string, mixed> $data Clean product.
	 * @return array<string, mixed>
	 */
	private function derive_stock( array $data ): array {
		if ( 'variable' === $data['type'] ) {
			$statuses             = array_map( array( $this, 'variant_stock_status' ), $data['variants'] );
			$data['stock_status'] = in_array( 'in_stock', $statuses, true ) ? 'in_stock'
				: ( in_array( 'backorder', $statuses, true ) ? 'backorder' : 'out_of_stock' );
			return $data;
		}
		if ( $data['manage_stock'] ) {
			$data['stock_status'] = $data['stock_quantity'] > 0 ? 'in_stock' : ( $data['allow_backorders'] ? 'backorder' : 'out_of_stock' );
		}
		return $data;
	}

	/**
	 * Stock status for one variant.
	 *
	 * @param array<string, mixed> $v Variant.
	 */
	private function variant_stock_status( array $v ): string {
		if ( ! $v['manage_stock'] ) {
			return $v['stock_status'];
		}
		return $v['stock_quantity'] > 0 ? 'in_stock' : 'out_of_stock';
	}

	/**
	 * SKUs must be unique across all products and variants.
	 *
	 * @param array<string, mixed> $data Clean product.
	 * @param int|null             $id   Product being updated.
	 */
	private function check_skus( array $data, ?int $id ): ?WP_Error {
		global $wpdb;
		$wanted = array();
		if ( $data['sku'] ) {
			$wanted['sku'] = $data['sku'];
		}
		foreach ( $data['variants'] as $i => $v ) {
			if ( $v['sku'] ) {
				$wanted[ "variants.$i.sku" ] = $v['sku'];
			}
		}

		$errors = array();
		$counts = array_count_values( array_map( 'strtolower', $wanted ) );
		foreach ( $wanted as $field => $sku ) {
			if ( $counts[ strtolower( $sku ) ] > 1 ) {
				$errors[ $field ] = __( 'This SKU is used more than once on this product.', 'zestcart' );
			}
		}

		if ( $wanted ) {
			$products     = self::table( 'products' );
			$variants     = self::table( 'product_variants' );
			$placeholders = implode( ',', array_fill( 0, count( $wanted ), '%s' ) );
			$exclude      = (int) $id;
			// One %s per SKU, built above; table names are ours. Everything user-supplied is a prepared value.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$taken = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT LOWER(sku) FROM {$products} WHERE sku IN ({$placeholders}) AND id <> %d
					 UNION SELECT LOWER(sku) FROM {$variants} WHERE sku IN ({$placeholders}) AND product_id <> %d",
					array_merge( array_values( $wanted ), array( $exclude ), array_values( $wanted ), array( $exclude ) )
				)
			);
			// phpcs:enable
			foreach ( $wanted as $field => $sku ) {
				if ( in_array( strtolower( $sku ), $taken, true ) ) {
					$errors[ $field ] = __( 'Another product already uses this SKU.', 'zestcart' );
				}
			}
		}

		if ( ! $errors ) {
			return null;
		}
		return new WP_Error(
			'zestcart_invalid_product',
			__( 'Some fields need fixing.', 'zestcart' ),
			array(
				'status' => 422,
				'fields' => $errors,
			)
		);
	}

	/**
	 * Slug unique among products: "shirt", "shirt-2", …
	 *
	 * @param string   $slug Desired slug.
	 * @param int|null $id   Product being updated.
	 */
	private function unique_slug( string $slug, ?int $id ): string {
		global $wpdb;
		$base      = '' !== $slug ? mb_substr( $slug, 0, 180 ) : 'product';
		$candidate = $base;
		$products  = self::table( 'products' );
		for ( $n = 2; $n < 1000; $n++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$taken = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$products} WHERE slug = %s AND id <> %d LIMIT 1", $candidate, (int) $id ) );
			if ( ! $taken ) {
				return $candidate;
			}
			$candidate = $base . '-' . $n;
		}
		return $base . '-' . wp_generate_password( 6, false );
	}

	/**
	 * Casts a products row to typed values.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		$gallery = json_decode( (string) ( $row['gallery_ids'] ?? '[]' ), true );
		$product = array(
			'id'                  => (int) $row['id'],
			'type'                => $row['type'],
			// Delivered as files, with no shipping: digital products, and products with variants set to download.
			'digital'             => 'digital' === $row['type'] || ( 'variable' === $row['type'] && ! empty( $row['digital'] ) ),
			'status'              => $row['status'],
			// visible: in shop listings; hidden: only people with the link can find it.
			'visibility'          => 'hidden' === ( $row['visibility'] ?? '' ) ? 'hidden' : 'visible',
			'shipping_class'      => (string) ( $row['shipping_class'] ?? '' ),
			'brand_id'            => empty( $row['brand_id'] ) ? null : (int) $row['brand_id'],
			'name'                => $row['name'],
			'slug'                => $row['slug'],
			// Its page in the store (drafts open there as a preview for store managers).
			'url'                 => \ZestCart\Frontend\Storefront::product_url( (string) $row['slug'] ),
			'sku'                 => $row['sku'],
			'description'         => (string) $row['description'],
			'short_description'   => (string) $row['short_description'],
			'price'               => null === $row['price'] ? null : (int) $row['price'],
			'compare_at_price'    => null === $row['compare_at_price'] ? null : (int) $row['compare_at_price'],
			'cost_price'          => null === ( $row['cost_price'] ?? null ) ? null : (int) $row['cost_price'],
			'manage_stock'        => (bool) $row['manage_stock'],
			'stock_quantity'      => null === $row['stock_quantity'] ? null : (int) $row['stock_quantity'],
			'stock_status'        => $row['stock_status'],
			'allow_backorders'    => (bool) $row['allow_backorders'],
			'low_stock_threshold' => null === $row['low_stock_threshold'] ? null : (int) $row['low_stock_threshold'],
			// Quantity rules (null: none): see QuantityRules. Variants can override each one.
			'quantity_min'        => null === ( $row['quantity_min'] ?? null ) ? null : (int) $row['quantity_min'],
			'quantity_max'        => null === ( $row['quantity_max'] ?? null ) ? null : (int) $row['quantity_max'],
			'quantity_step'       => null === ( $row['quantity_step'] ?? null ) ? null : (int) $row['quantity_step'],
			// Left out of the store's minimum and maximum order amount and item count.
			'order_limits_exempt' => ! empty( $row['order_limits_exempt'] ),
			'weight'              => null === $row['weight'] ? null : (float) $row['weight'],
			'length'              => null === $row['length'] ? null : (float) $row['length'],
			'width'               => null === $row['width'] ? null : (float) $row['width'],
			'height'              => null === $row['height'] ? null : (float) $row['height'],
			'tax_class'           => $row['tax_class'],
			'image_id'            => null === $row['image_id'] ? null : (int) $row['image_id'],
			'gallery_ids'         => is_array( $gallery ) ? array_map( 'intval', $gallery ) : array(),
			'external_url'        => $row['external_url'],
			'rating_average'      => null === ( $row['rating_average'] ?? null ) ? null : (float) $row['rating_average'],
			'rating_count'        => (int) ( $row['rating_count'] ?? 0 ),
			'created_at'          => \ZestCart\Support\Time::iso( $row['created_at'] ),
			'updated_at'          => \ZestCart\Support\Time::iso( $row['updated_at'] ),
		);

		/**
		 * Filters a product's own fields as they are read, in the admin and the store alike.
		 * A translation plugin uses it to show the name and descriptions in the shopper's language.
		 * Change only text here: the result may be saved back by code that edits products.
		 *
		 * @param array<string, mixed> $product Product fields.
		 * @param array<string, mixed> $row     The database row.
		 */
		return (array) apply_filters( 'zestcart_product_data', $product, $row );
	}

	/**
	 * { id, name } of products, in the order given (missing ones left out).
	 *
	 * @param array<int, int> $ids Product IDs.
	 * @return array<int, array{id: int, name: string}>
	 */
	private function refs( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$products = self::table( 'products' );
		$marks    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name FROM {$products} WHERE id IN ({$marks})", $ids ), OBJECT_K );
		$out  = array();
		foreach ( $ids as $id ) {
			if ( isset( $rows[ $id ] ) ) {
				$out[] = array(
					'id'   => $id,
					'name' => (string) $rows[ $id ]->name,
				);
			}
		}
		return $out;
	}

	/**
	 * Id, name, slug and path ("Clothing › Shirts") for each category ID.
	 *
	 * @param int[] $ids Category IDs.
	 * @return array<int, array{id: int, name: string, slug: string, path: string}>
	 */
	private static function category_refs( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$cat = zestcart()->categories->find( $id );
			if ( $cat ) {
				$out[] = array(
					'id'   => $cat['id'],
					'name' => $cat['name'],
					'slug' => $cat['slug'],
					'path' => implode( ' › ', $cat['path'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Casts a variants row.
	 *
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	private function hydrate_variant( array $row ): array {
		$attrs = json_decode( (string) $row['attributes'], true );
		return array(
			'id'               => (int) $row['id'],
			'attributes'       => is_array( $attrs ) ? $attrs : array(),
			'sku'              => $row['sku'],
			'price'            => null === $row['price'] ? null : (int) $row['price'],
			'compare_at_price' => null === $row['compare_at_price'] ? null : (int) $row['compare_at_price'],
			'cost_price'       => null === ( $row['cost_price'] ?? null ) ? null : (int) $row['cost_price'],
			'manage_stock'     => (bool) $row['manage_stock'],
			'stock_quantity'   => null === $row['stock_quantity'] ? null : (int) $row['stock_quantity'],
			'stock_status'     => $row['stock_status'],
			'weight'           => null === $row['weight'] ? null : (float) $row['weight'],
			'image_id'         => null === $row['image_id'] ? null : (int) $row['image_id'],
			'quantity_min'     => null === ( $row['quantity_min'] ?? null ) ? null : (int) $row['quantity_min'],
			'quantity_max'     => null === ( $row['quantity_max'] ?? null ) ? null : (int) $row['quantity_max'],
			'quantity_step'    => null === ( $row['quantity_step'] ?? null ) ? null : (int) $row['quantity_step'],
		);
	}

	/**
	 * Image data for the admin, or null.
	 *
	 * @param int|null $id   Attachment ID.
	 * @param string   $size Image size.
	 * @return array{id: int, url: string, alt: string}|null
	 */
	public static function image( ?int $id, string $size ): ?array {
		if ( ! $id ) {
			return null;
		}
		$url = wp_get_attachment_image_url( $id, $size );
		if ( ! $url ) {
			return null;
		}
		return array(
			'id'  => $id,
			'url' => $url,
			'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		);
	}

	/**
	 * A product's add-on data (stored as JSON in zestcart_product_meta). Prefix keys with your
	 * add-on's slug.
	 *
	 * @param int    $id       Product ID.
	 * @param string $key      Meta key.
	 * @param mixed  $fallback Returned when there's none.
	 * @return mixed
	 */
	public function meta( int $id, string $key, $fallback = null ) {
		return $this->get_meta( $id, $key, $fallback );
	}

	/**
	 * Stores a product's add-on data; an empty value removes it.
	 *
	 * @param int    $id    Product ID.
	 * @param string $key   Meta key.
	 * @param mixed  $value Anything JSON can hold.
	 */
	public function update_meta( int $id, string $key, $value ): bool {
		return $this->set_meta( $id, $key, $value );
	}

	/**
	 * Reads a JSON meta value.
	 *
	 * @param int    $id       Product ID.
	 * @param string $key      Meta key.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	private function get_meta( int $id, string $key, $fallback ) {
		global $wpdb;
		$table = self::table( 'product_meta' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE object_id = %d AND meta_key = %s LIMIT 1", $id, $key ) );
		if ( null === $raw ) {
			return $fallback;
		}
		$value = json_decode( (string) $raw, true );
		return null === $value ? $fallback : $value;
	}

	/**
	 * Writes a JSON meta value (deletes it when empty).
	 *
	 * @param int    $id    Product ID.
	 * @param string $key   Meta key.
	 * @param mixed  $value Value.
	 * @return bool False if a write failed.
	 */
	private function set_meta( int $id, string $key, $value ): bool {
		global $wpdb;
		$table = self::table( 'product_meta' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$ok = false !== $wpdb->delete(
			$table,
			array(
				'object_id' => $id,
				'meta_key'  => $key,
			)
		);
		if ( $ok && ! empty( $value ) ) {
			$ok = false !== $wpdb->insert(
				$table,
				array(
					'object_id'  => $id,
					'meta_key'   => $key,
					'meta_value' => wp_json_encode( $value ),
				)
			);
		}
		// phpcs:enable
		return $ok;
	}
}
