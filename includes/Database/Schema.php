<?php
/**
 * Table definitions.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Every ZestCart table, in dbDelta format.
 *
 * Conventions (see docs/architecture.md):
 * - Money is BIGINT in the currency's minor unit (cents, paise). Never floats.
 * - Percentages are BIGINT basis points (1250 = 12.50%).
 * - Timestamps are UTC DATETIME.
 * - Flexible, rarely-queried data is JSON in LONGTEXT; anything we filter or sort on gets a column and an index.
 *
 * dbDelta is strict about formatting: two spaces after PRIMARY KEY, one field per line, KEY not INDEX.
 *
 * Index lengths: with utf8mb4 (4 bytes a character), MySQL 5.6 and MariaDB 10.1 before large index
 * prefixes cap an index part at 767 bytes, so an indexed text column is at most varchar(191), or the
 * index uses a prefix such as name(191), as WordPress's own tables do. Every whole key (all its
 * parts together) is kept within 767 bytes too, so it fits every InnoDB and MyISAM set-up:
 * email_optouts has a numeric id as primary key and a prefixed unique key on (email, scope), and
 * the meta tables index meta_key(189) next to object_id. bin/check-schema.php, run by the release
 * build, checks this.
 */
final class Schema {

	/**
	 * Most bytes one index (each part, and all parts together) may use on the oldest supported
	 * MySQL set-ups.
	 */
	public const INDEX_PART_BYTES = 767;

	/**
	 * What every ZestCart table name starts with, after the site's table prefix.
	 */
	public const PREFIX = 'zestcart_';

	/**
	 * A ZestCart table's full name on this site, such as wp_zestcart_orders. Add-ons should use
	 * this instead of writing table names out.
	 *
	 * @param string $name Table name without the prefixes, such as "orders".
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . self::PREFIX . $name;
	}

	/**
	 * Column names a CREATE TABLE statement defines.
	 *
	 * @param string $sql CREATE TABLE statement from definitions().
	 * @return array<int, string>
	 */
	public static function columns( string $sql ): array {
		preg_match_all( '/^  ([a-z_]+) [a-z]/m', $sql, $m );
		return array_values( array_diff( $m[1], array( 'PRIMARY', 'UNIQUE', 'KEY' ) ) );
	}

	/**
	 * What is missing from the database: tables that don't exist and columns a table lacks.
	 *
	 * @return array<int, string> Problems, in words; empty when every table and column is there.
	 */
	public static function problems(): array {
		global $wpdb;
		$problems = array();
		$suppress = $wpdb->suppress_errors( true );
		foreach ( self::definitions( '' ) as $name => $sql ) {
			$table = $wpdb->prefix . $name;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				/* translators: %s: database table name. */
				$problems[] = sprintf( __( 'Table %s is missing.', 'zestcart' ), $table );
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$have    = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
			$missing = array_diff( self::columns( $sql ), $have );
			if ( $missing ) {
				/* translators: 1: database table name, 2: column names. */
				$problems[] = sprintf( __( 'Table %1$s is missing columns: %2$s.', 'zestcart' ), $table, implode( ', ', $missing ) );
			}
		}
		$wpdb->suppress_errors( $suppress );
		return $problems;
	}

	/**
	 * Unprefixed table names, in creation order.
	 *
	 * @return array<int, string>
	 */
	public static function table_names(): array {
		return array_keys( self::definitions( '' ) );
	}

	/**
	 * CREATE TABLE statements keyed by unprefixed table name.
	 *
	 * @param string $collate Charset/collation clause.
	 * @return array<string, string>
	 */
	public static function definitions( string $collate ): array {
		global $wpdb;
		$p = $wpdb->prefix;

		return array(
			'zestcart_products'                => "CREATE TABLE {$p}zestcart_products (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(20) NOT NULL DEFAULT 'simple',
  digital tinyint(1) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'draft',
  visibility varchar(10) NOT NULL DEFAULT 'visible',
  shipping_class varchar(100) NOT NULL DEFAULT '',
  brand_id bigint(20) unsigned DEFAULT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  slug varchar(191) NOT NULL DEFAULT '',
  sku varchar(100) DEFAULT NULL,
  description longtext,
  short_description text,
  price bigint(20) DEFAULT NULL,
  compare_at_price bigint(20) DEFAULT NULL,
  cost_price bigint(20) DEFAULT NULL,
  manage_stock tinyint(1) NOT NULL DEFAULT 0,
  stock_quantity int(11) DEFAULT NULL,
  stock_status varchar(20) NOT NULL DEFAULT 'in_stock',
  allow_backorders tinyint(1) NOT NULL DEFAULT 0,
  low_stock_threshold int(11) DEFAULT NULL,
  quantity_min int(11) DEFAULT NULL,
  quantity_max int(11) DEFAULT NULL,
  quantity_step int(11) DEFAULT NULL,
  order_limits_exempt tinyint(1) NOT NULL DEFAULT 0,
  weight decimal(10,3) DEFAULT NULL,
  length decimal(10,3) DEFAULT NULL,
  width decimal(10,3) DEFAULT NULL,
  height decimal(10,3) DEFAULT NULL,
  tax_class varchar(50) NOT NULL DEFAULT 'standard',
  image_id bigint(20) unsigned DEFAULT NULL,
  gallery_ids text,
  external_url varchar(2048) DEFAULT NULL,
  rating_average decimal(3,2) DEFAULT NULL,
  rating_count int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY sku (sku),
  KEY status_type (status,type),
  KEY stock_status (stock_status),
  KEY brand_id (brand_id),
  KEY created_at (created_at)
) $collate;",

			'zestcart_product_variants'        => "CREATE TABLE {$p}zestcart_product_variants (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  sku varchar(100) DEFAULT NULL,
  attributes longtext NOT NULL,
  price bigint(20) DEFAULT NULL,
  compare_at_price bigint(20) DEFAULT NULL,
  cost_price bigint(20) DEFAULT NULL,
  manage_stock tinyint(1) NOT NULL DEFAULT 0,
  stock_quantity int(11) DEFAULT NULL,
  stock_status varchar(20) NOT NULL DEFAULT 'in_stock',
  quantity_min int(11) DEFAULT NULL,
  quantity_max int(11) DEFAULT NULL,
  quantity_step int(11) DEFAULT NULL,
  weight decimal(10,3) DEFAULT NULL,
  image_id bigint(20) unsigned DEFAULT NULL,
  position int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY product_id (product_id,position),
  KEY sku (sku)
) $collate;",

			'zestcart_stock_log'               => "CREATE TABLE {$p}zestcart_stock_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  variant_id bigint(20) unsigned DEFAULT NULL,
  quantity_change int(11) NOT NULL DEFAULT 0,
  quantity_after int(11) DEFAULT NULL,
  reason varchar(20) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned DEFAULT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  note varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY product_created (product_id,created_at),
  KEY created_at (created_at)
) $collate;",

			'zestcart_product_meta'            => "CREATE TABLE {$p}zestcart_product_meta (
  meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_id bigint(20) unsigned NOT NULL,
  meta_key varchar(191) NOT NULL,
  meta_value longtext,
  PRIMARY KEY  (meta_id),
  KEY object_key (object_id,meta_key(189)),
  KEY meta_key (meta_key)
) $collate;",

			'zestcart_categories'              => "CREATE TABLE {$p}zestcart_categories (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(200) NOT NULL DEFAULT '',
  slug varchar(191) NOT NULL DEFAULT '',
  description text,
  image_id bigint(20) unsigned DEFAULT NULL,
  position int(11) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY parent_position (parent_id,position)
) $collate;",

			'zestcart_product_categories'      => "CREATE TABLE {$p}zestcart_product_categories (
  product_id bigint(20) unsigned NOT NULL,
  category_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (product_id,category_id),
  KEY category_product (category_id,product_id)
) $collate;",

			'zestcart_webhook_deliveries'      => "CREATE TABLE {$p}zestcart_webhook_deliveries (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  webhook_id varchar(20) NOT NULL DEFAULT '',
  topic varchar(40) NOT NULL DEFAULT '',
  payload longtext,
  status varchar(10) NOT NULL DEFAULT 'pending',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  response_code smallint(5) unsigned NOT NULL DEFAULT 0,
  response_body text,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  next_attempt_at datetime NOT NULL,
  created_at datetime NOT NULL,
  delivered_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY due (status,next_attempt_at),
  KEY webhook (webhook_id,id),
  KEY created_at (created_at)
) $collate;",

			'zestcart_brands'                  => "CREATE TABLE {$p}zestcart_brands (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(200) NOT NULL DEFAULT '',
  slug varchar(191) NOT NULL DEFAULT '',
  description text,
  image_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY name (name(191))
) $collate;",

			'zestcart_tags'                    => "CREATE TABLE {$p}zestcart_tags (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(200) NOT NULL DEFAULT '',
  slug varchar(191) NOT NULL DEFAULT '',
  description text,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY slug (slug),
  KEY name (name(191))
) $collate;",

			'zestcart_product_tags'            => "CREATE TABLE {$p}zestcart_product_tags (
  product_id bigint(20) unsigned NOT NULL,
  tag_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (product_id,tag_id),
  KEY tag_product (tag_id,product_id)
) $collate;",

			'zestcart_reviews'                 => "CREATE TABLE {$p}zestcart_reviews (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  author_name varchar(100) NOT NULL DEFAULT '',
  author_email varchar(190) NOT NULL DEFAULT '',
  rating tinyint(1) unsigned NOT NULL,
  title varchar(150) NOT NULL DEFAULT '',
  body text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  verified tinyint(1) NOT NULL DEFAULT 0,
  reply text,
  replied_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY product_status (product_id,status,created_at),
  KEY status_created (status,created_at),
  KEY author_email (author_email),
  KEY user_id (user_id)
) $collate;",

			'zestcart_customers'               => "CREATE TABLE {$p}zestcart_customers (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned DEFAULT NULL,
  email varchar(190) NOT NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  billing_address longtext,
  shipping_address longtext,
  order_count int(11) NOT NULL DEFAULT 0,
  total_spent bigint(20) NOT NULL DEFAULT 0,
  last_order_at datetime DEFAULT NULL,
  marketing_opt_in tinyint(1) NOT NULL DEFAULT 0,
  claimed_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email),
  KEY user_id (user_id),
  KEY last_order_at (last_order_at),
  KEY claimed_at (claimed_at)
) $collate;",

			'zestcart_orders'                  => "CREATE TABLE {$p}zestcart_orders (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  number varchar(40) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  customer_id bigint(20) unsigned DEFAULT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  currency char(3) NOT NULL,
  subtotal bigint(20) NOT NULL DEFAULT 0,
  discount_total bigint(20) NOT NULL DEFAULT 0,
  shipping_total bigint(20) NOT NULL DEFAULT 0,
  tax_total bigint(20) NOT NULL DEFAULT 0,
  total bigint(20) NOT NULL DEFAULT 0,
  refunded_total bigint(20) NOT NULL DEFAULT 0,
  exchange_rate decimal(20,10) NOT NULL DEFAULT 1,
  prices_include_tax tinyint(1) NOT NULL DEFAULT 0,
  payment_method varchar(50) NOT NULL DEFAULT '',
  payment_reference varchar(190) NOT NULL DEFAULT '',
  shipping_method varchar(100) NOT NULL DEFAULT '',
  customer_note text,
  ip_address varchar(45) NOT NULL DEFAULT '',
  user_agent varchar(255) NOT NULL DEFAULT '',
  created_via varchar(20) NOT NULL DEFAULT 'checkout',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  paid_at datetime DEFAULT NULL,
  completed_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  KEY status_created (status,created_at),
  KEY customer_id (customer_id),
  KEY email (email),
  KEY created_at (created_at),
  KEY payment_reference (payment_reference)
) $collate;",

			'zestcart_order_items'             => "CREATE TABLE {$p}zestcart_order_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  type varchar(20) NOT NULL DEFAULT 'product',
  product_id bigint(20) unsigned DEFAULT NULL,
  variant_id bigint(20) unsigned DEFAULT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  sku varchar(100) DEFAULT NULL,
  quantity int(11) NOT NULL DEFAULT 1,
  unit_price bigint(20) NOT NULL DEFAULT 0,
  unit_cost bigint(20) DEFAULT NULL,
  subtotal bigint(20) NOT NULL DEFAULT 0,
  discount_total bigint(20) NOT NULL DEFAULT 0,
  tax_total bigint(20) NOT NULL DEFAULT 0,
  total bigint(20) NOT NULL DEFAULT 0,
  meta longtext,
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY product_id (product_id),
  KEY variant_id (variant_id)
) $collate;",

			'zestcart_order_addresses'         => "CREATE TABLE {$p}zestcart_order_addresses (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  type varchar(10) NOT NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  company varchar(150) NOT NULL DEFAULT '',
  line1 varchar(255) NOT NULL DEFAULT '',
  line2 varchar(255) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  state varchar(100) NOT NULL DEFAULT '',
  postcode varchar(20) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY order_type (order_id,type),
  KEY country_state (country,state),
  KEY postcode (postcode)
) $collate;",

			'zestcart_order_notes'             => "CREATE TABLE {$p}zestcart_order_notes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  author_id bigint(20) unsigned DEFAULT NULL,
  is_customer_note tinyint(1) NOT NULL DEFAULT 0,
  content text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY order_id (order_id,created_at)
) $collate;",

			'zestcart_order_meta'              => "CREATE TABLE {$p}zestcart_order_meta (
  meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_id bigint(20) unsigned NOT NULL,
  meta_key varchar(191) NOT NULL,
  meta_value longtext,
  PRIMARY KEY  (meta_id),
  KEY object_key (object_id,meta_key(189)),
  KEY meta_key (meta_key)
) $collate;",

			'zestcart_carts'                   => "CREATE TABLE {$p}zestcart_carts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  token char(32) NOT NULL,
  customer_id bigint(20) unsigned DEFAULT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  currency char(3) NOT NULL,
  items longtext NOT NULL,
  totals longtext,
  coupon_codes text,
  shipping_destination text,
  shipping_rate varchar(100) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  recovery_emails_sent tinyint(3) unsigned NOT NULL DEFAULT 0,
  recovery_token char(32) NOT NULL DEFAULT '',
  email_consent tinyint(1) NOT NULL DEFAULT 0,
  item_count int(11) NOT NULL DEFAULT 0,
  subtotal bigint(20) NOT NULL DEFAULT 0,
  last_reminder_at datetime DEFAULT NULL,
  recovered_at datetime DEFAULT NULL,
  order_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY customer_id (customer_id),
  KEY status_updated (status,updated_at),
  KEY expires_at (expires_at),
  KEY email (email),
  KEY recovery_token (recovery_token)
) $collate;",

			'zestcart_downloads'               => "CREATE TABLE {$p}zestcart_downloads (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  token char(32) NOT NULL,
  order_id bigint(20) unsigned NOT NULL,
  order_item_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL,
  file_id char(32) NOT NULL,
  file_name varchar(190) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  download_count int(11) NOT NULL DEFAULT 0,
  download_limit int(11) DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  last_download_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY order_id (order_id)
) $collate;",

			'zestcart_email_optouts'           => "CREATE TABLE {$p}zestcart_email_optouts (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(190) NOT NULL,
  scope varchar(30) NOT NULL DEFAULT 'cart_reminders',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email_scope (email(160),scope)
) $collate;",

			'zestcart_subscriptions'           => "CREATE TABLE {$p}zestcart_subscriptions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  status varchar(20) NOT NULL DEFAULT 'pending',
  customer_id bigint(20) unsigned DEFAULT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  currency char(3) NOT NULL,
  exchange_rate decimal(20,10) NOT NULL DEFAULT 1,
  product_id bigint(20) unsigned DEFAULT NULL,
  variant_id bigint(20) unsigned DEFAULT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  variant_label varchar(255) NOT NULL DEFAULT '',
  quantity int(11) NOT NULL DEFAULT 1,
  price bigint(20) NOT NULL DEFAULT 0,
  plan text,
  recurring longtext,
  payment_method varchar(50) NOT NULL DEFAULT '',
  parent_order_id bigint(20) unsigned DEFAULT NULL,
  renewal_order_id bigint(20) unsigned DEFAULT NULL,
  anchor_at datetime DEFAULT NULL,
  periods int(11) NOT NULL DEFAULT 0,
  payments int(11) NOT NULL DEFAULT 0,
  trial_end_at datetime DEFAULT NULL,
  next_payment_at datetime DEFAULT NULL,
  end_at datetime DEFAULT NULL,
  cancel_at_period_end tinyint(1) NOT NULL DEFAULT 0,
  paused_at datetime DEFAULT NULL,
  reminded_for datetime DEFAULT NULL,
  failed_attempts int(11) NOT NULL DEFAULT 0,
  payment_token longtext,
  retry_at datetime DEFAULT NULL,
  billing longtext,
  shipping longtext,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  cancelled_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status_next (status,next_payment_at),
  KEY customer_id (customer_id),
  KEY email (email),
  KEY parent_order_id (parent_order_id),
  KEY renewal_order_id (renewal_order_id)
) $collate;",

			'zestcart_subscription_notes'      => "CREATE TABLE {$p}zestcart_subscription_notes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subscription_id bigint(20) unsigned NOT NULL,
  note text NOT NULL,
  author varchar(100) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY subscription_id (subscription_id)
) $collate;",

			'zestcart_coupons'                 => "CREATE TABLE {$p}zestcart_coupons (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(50) NOT NULL,
  type varchar(20) NOT NULL DEFAULT 'percent',
  amount bigint(20) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'active',
  description text,
  minimum_spend bigint(20) DEFAULT NULL,
  usage_limit int(11) DEFAULT NULL,
  usage_limit_per_customer int(11) DEFAULT NULL,
  usage_count int(11) NOT NULL DEFAULT 0,
  free_shipping tinyint(1) NOT NULL DEFAULT 0,
  product_ids longtext,
  excluded_product_ids longtext,
  starts_at datetime DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code (code),
  KEY status_expires (status,expires_at)
) $collate;",

			'zestcart_tax_rates'               => "CREATE TABLE {$p}zestcart_tax_rates (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  country char(2) NOT NULL DEFAULT '',
  state varchar(100) NOT NULL DEFAULT '',
  postcode varchar(20) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  rate bigint(20) NOT NULL DEFAULT 0,
  name varchar(100) NOT NULL DEFAULT '',
  tax_class varchar(50) NOT NULL DEFAULT 'standard',
  priority int(11) NOT NULL DEFAULT 1,
  compound tinyint(1) NOT NULL DEFAULT 0,
  applies_to_shipping tinyint(1) NOT NULL DEFAULT 1,
  position int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY location (country,state),
  KEY tax_class (tax_class)
) $collate;",

			'zestcart_shipping_zones'          => "CREATE TABLE {$p}zestcart_shipping_zones (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(150) NOT NULL,
  position int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id)
) $collate;",

			'zestcart_shipping_zone_locations' => "CREATE TABLE {$p}zestcart_shipping_zone_locations (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  zone_id bigint(20) unsigned NOT NULL,
  type varchar(20) NOT NULL,
  code varchar(100) NOT NULL,
  PRIMARY KEY  (id),
  KEY zone_id (zone_id),
  KEY type_code (type,code)
) $collate;",

			'zestcart_shipping_methods'        => "CREATE TABLE {$p}zestcart_shipping_methods (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  zone_id bigint(20) unsigned NOT NULL,
  method varchar(50) NOT NULL,
  title varchar(150) NOT NULL DEFAULT '',
  enabled tinyint(1) NOT NULL DEFAULT 1,
  settings longtext,
  position int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY zone_id (zone_id,position)
) $collate;",
		);
	}
}
