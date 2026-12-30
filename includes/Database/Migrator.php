<?php
/**
 * Versioned schema migrations.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Brings the database up to the current schema version.
 *
 * - Version 1 creates every table from Schema via dbDelta (idempotent).
 * - Later versions append a numbered method to self::steps(); never edit a shipped step.
 * - The stored version only moves forward after a step succeeds, so a failed step reruns next request.
 * - A step that creates tables checks afterwards that every table and column exists. If any is
 *   missing the step fails: the version is not recorded, the reason is saved, and administrators
 *   see it in a notice with a button to try again.
 */
final class Migrator {

	public const OPTION = 'zestcart_db_version';

	/**
	 * Target schema version. Bump when adding a step.
	 */
	public const VERSION = 31;

	/**
	 * Option holding the last failure: { message, at, version }.
	 */
	public const ERROR = 'zestcart_db_error';

	/**
	 * After a failure, wait this long before trying again on its own (an administrator can retry sooner).
	 */
	private const RETRY_AFTER = 10 * MINUTE_IN_SECONDS;

	/**
	 * Lock key so two concurrent requests never run the same migration.
	 */
	private const LOCK = 'zestcart_migrating';

	/**
	 * Ordered migration steps: version => callable.
	 *
	 * @return array<int, callable(): void>
	 */
	private static function steps(): array {
		return array(
			1  => array( self::class, 'create_tables' ),
			2  => array( self::class, 'move_payment_settings' ),
			3  => array( self::class, 'create_store_pages' ),
			// dbDelta adds the new zestcart_carts columns (shipping_destination, shipping_rate).
			4  => array( self::class, 'create_tables' ),
			// Customer accounts: the Customer role and the My account page.
			5  => array( self::class, 'add_accounts' ),
			// Digital downloads: zestcart_downloads.
			6  => array( self::class, 'create_tables' ),
			// Abandoned carts: recovery columns on zestcart_carts, zestcart_email_optouts.
			7  => array( self::class, 'create_tables' ),
			// Multi-currency: zestcart_orders.exchange_rate.
			8  => array( self::class, 'create_tables' ),
			// Subscriptions: zestcart_subscriptions, zestcart_subscription_notes.
			9  => array( self::class, 'create_tables' ),
			// Saved cards for automatic renewals: zestcart_subscriptions.payment_token, retry_at.
			10 => array( self::class, 'create_tables' ),
			// Product categories: zestcart_categories, zestcart_product_categories.
			11 => array( self::class, 'add_categories' ),
			// Product reviews: zestcart_reviews, zestcart_products.rating_average / rating_count.
			12 => array( self::class, 'create_tables' ),
			// Product tags: zestcart_tags, zestcart_product_tags, and /product-tag/ links.
			13 => array( self::class, 'add_categories' ),
			// Store roles: Shop manager and Shop staff, and the orders-only capability.
			14 => array( \ZestCart\Installer::class, 'add_roles' ),
			// Hidden products: zestcart_products.visibility.
			15 => array( self::class, 'create_tables' ),
			// Shipping classes: zestcart_products.shipping_class.
			16 => array( self::class, 'create_tables' ),
			// Cost prices and profit: zestcart_products / zestcart_product_variants.cost_price, zestcart_order_items.unit_cost.
			17 => array( self::class, 'create_tables' ),
			// Stock history: zestcart_stock_log.
			18 => array( self::class, 'create_tables' ),
			// Brands: zestcart_brands, zestcart_products.brand_id, and /brand/ links.
			19 => array( self::class, 'add_categories' ),
			// Webhooks: zestcart_webhook_deliveries.
			20 => array( self::class, 'create_tables' ),
			// Digital products with variants: zestcart_products.digital.
			21 => array( self::class, 'create_tables' ),
			// Account email confirmation: zestcart_customers.claimed_at. A guest customer record is no
			// longer readable through /store/account just because a WordPress user registered with
			// the same address.
			22 => array( self::class, 'create_tables' ),
			// Existing accounts keep their history: a record made after its account was registered
			// was made for that account, so it counts as confirmed.
			23 => array( self::class, 'confirm_own_records' ),
			// Store links read zestcart_product / zestcart_category / zestcart_tag / zestcart_brand.
			24 => array( self::class, 'refresh_links' ),
			// Slugs fit a utf8mb4 index on every MySQL: zestcart_products / zestcart_categories / zestcart_tags / zestcart_brands.slug varchar(191).
			25 => array( self::class, 'shorten_slugs' ),
			// Cart reminder links are signed: reminders sent before now keep their unsigned links.
			26 => array( self::class, 'sign_cart_links' ),
			// Quantity rules: zestcart_products / zestcart_product_variants.quantity_min, quantity_max, quantity_step,
			// and zestcart_products.order_limits_exempt.
			27 => array( self::class, 'create_tables' ),
			// 0.1.15 moved files into uploads/zestcart here; since 0.1.20 files are never moved (a no-op).
			28 => array( \ZestCart\Support\Storage::class, 'migrate_legacy' ),
			// Tables are named zestcart_… (they were zc_… before 0.1.16). migrate() renames them
			// before any other step runs; this records it.
			29 => array( self::class, 'rename_tables' ),
			// Every index fits 767 bytes in utf8mb4: email_optouts gets a numeric id as primary key,
			// the meta tables index meta_key(189). migrate() runs this before any other step too.
			30 => array( self::class, 'shrink_keys' ),
			// URL bases another plugin (WooCommerce, a page) doesn't own; existing stores keep theirs
			// unless something else uses them.
			31 => array( \ZestCart\Frontend\Storefront::class, 'choose_bases' ),
		);
	}

	/**
	 * Installed schema version.
	 */
	public static function installed_version(): int {
		return (int) get_option( self::OPTION, 0 );
	}

	/**
	 * Whether the installed schema is behind the code.
	 */
	public static function needs_migration(): bool {
		return self::installed_version() < self::VERSION;
	}

	/**
	 * The last failure, or null.
	 *
	 * @return array{message: string, at: int, version: int}|null
	 */
	public static function last_error(): ?array {
		$error = get_option( self::ERROR );
		if ( ! is_array( $error ) || empty( $error['message'] ) ) {
			return null;
		}
		return array(
			'message' => (string) $error['message'],
			'at'      => (int) ( $error['at'] ?? 0 ),
			'version' => (int) ( $error['version'] ?? 0 ),
		);
	}

	/**
	 * Whether to try the pending steps on this request: always, unless the last attempt failed
	 * a few minutes ago (an administrator's Try again button skips the wait).
	 */
	public static function should_run(): bool {
		if ( ! self::needs_migration() ) {
			return false;
		}
		$error = self::last_error();
		return null === $error || $error['at'] < time() - self::RETRY_AFTER;
	}

	/**
	 * Admin notice while the database isn't set up (shown to people who can activate plugins).
	 */
	public static function notice(): void {
		$error = self::last_error();
		if ( null === $error || ! self::needs_migration() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$retry = wp_nonce_url( admin_url( 'admin-post.php?action=zestcart_db_retry' ), 'zestcart_db_retry' );
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p><code>%3$s</code></p><p><a class="button button-primary" href="%4$s">%5$s</a></p></div>',
			esc_html__( 'ZestCart couldn’t set up its database tables.', 'zestcart' ),
			esc_html__( 'The store won’t work properly until they exist. This is usually a database permission or storage problem: your host can check that the database user may CREATE and ALTER tables. Then try again.', 'zestcart' ),
			esc_html( $error['message'] ),
			esc_url( $retry ),
			esc_html__( 'Try again', 'zestcart' )
		);
	}

	/**
	 * Try again button (admin-post.php?action=zestcart_db_retry): runs the pending steps now.
	 */
	public static function retry(): void {
		check_admin_referer( 'zestcart_db_retry' );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'zestcart' ), '', array( 'response' => 403 ) );
		}
		delete_option( self::ERROR );
		self::migrate();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Runs every pending step in order.
	 *
	 * Prints nothing: database errors are collected, not shown, so activation never produces
	 * "unexpected output". A step that fails stops the run and is recorded (see last_error()).
	 *
	 * @return bool True when the schema is current afterwards.
	 */
	public static function migrate(): bool {
		if ( ! self::needs_migration() ) {
			return true;
		}

		// add_option() is atomic on the unique option_name: only one request wins the lock.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			$started = (int) get_option( self::LOCK );
			if ( $started > time() - 5 * MINUTE_IN_SECONDS ) {
				return false;
			}
			// Stale lock from a crashed request: take it over.
			update_option( self::LOCK, time(), false );
		}

		$failed = null;
		try {
			// Rename the tables of an older version first, so every step below finds them.
			if ( self::installed_version() > 0 && self::installed_version() < 29 ) {
				try {
					self::rename_tables();
				} catch ( \Throwable $e ) {
					$failed = array(
						'message' => $e->getMessage(),
						'at'      => time(),
						'version' => 29,
					);
				}
			}
			// Shrink the keys of an older version before any step runs dbDelta with the new ones.
			if ( ! $failed && self::installed_version() > 0 && self::installed_version() < 30 ) {
				try {
					self::shrink_keys();
				} catch ( \Throwable $e ) {
					$failed = array(
						'message' => $e->getMessage(),
						'at'      => time(),
						'version' => 30,
					);
				}
			}
			foreach ( $failed ? array() : self::steps() as $version => $step ) {
				if ( $version <= self::installed_version() ) {
					continue;
				}
				try {
					call_user_func( $step );
				} catch ( \Throwable $e ) {
					$failed = array(
						'message' => $e->getMessage(),
						'at'      => time(),
						'version' => $version,
					);
					break;
				}
				update_option( self::OPTION, $version, true );
			}
		} finally {
			delete_option( self::LOCK );
		}

		if ( $failed ) {
			update_option( self::ERROR, $failed, false );
			return false;
		}
		delete_option( self::ERROR );
		// Re-read: the steps above changed the stored version.
		return (int) get_option( self::OPTION, 0 ) >= self::VERSION;
	}

	/**
	 * Steps 1, 4, 6…: creates or updates every table, then checks they are all there.
	 *
	 * @throws \RuntimeException When a table or column is missing afterwards.
	 */
	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Collect errors instead of printing them (WP_DEBUG shows database errors by default).
		$suppress = $wpdb->suppress_errors( true );
		$errors   = array();
		// Every query dbDelta runs resets $wpdb->last_error, so note each error as it happens.
		$note = static function ( $query ) use ( &$errors ) {
			global $wpdb;
			// dbDelta first asks about each table, which fails for one that doesn't exist yet: not a problem.
			if ( '' !== (string) $wpdb->last_error && false === stripos( (string) $wpdb->last_error, 'doesn\'t exist' ) ) {
				$errors[] = (string) $wpdb->last_error;
			}
			return $query;
		};
		$wpdb->flush(); // Forget errors from before.
		add_filter( 'query', $note );
		foreach ( Schema::definitions( $wpdb->get_charset_collate() ) as $sql ) {
			dbDelta( $sql );
		}
		$note( '' ); // The last query's error.
		remove_filter( 'query', $note );
		$wpdb->suppress_errors( $suppress );

		$problems = Schema::problems();
		if ( $problems ) {
			throw new \RuntimeException( implode( ' ', array_merge( $problems, array_unique( $errors ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught in migrate() and stored; escaped where it's shown (notice()).
		}
	}

	/**
	 * Step 29: renames the tables of versions before 0.1.16 (named {prefix}zc_ followed by the table) to
	 * {prefix}zestcart_orders. A table is renamed only when the new name is still free, so this
	 * can run more than once.
	 *
	 * @throws \RuntimeException When a table can't be renamed.
	 */
	public static function rename_tables(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$failed   = array();
		foreach ( Schema::table_names() as $name ) {
			$new = $wpdb->prefix . $name;
			$old = $wpdb->prefix . 'zc_' . substr( $name, strlen( Schema::PREFIX ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- renaming the plugin's own tables, once.
			$has_old = $old === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) );
			$has_new = $new === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new ) ) );
			if ( $has_old && ! $has_new && false === $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) ) ) {
				$failed[] = $old . ': ' . $wpdb->last_error;
			}
			// phpcs:enable
		}
		$wpdb->suppress_errors( $suppress );
		if ( $failed ) {
			throw new \RuntimeException( 'Some tables could not be renamed. ' . implode( ' ', $failed ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- stored, escaped where shown.
		}
	}

	/**
	 * Step 30: makes the keys of tables created before 0.1.20 fit 767 bytes in utf8mb4, as
	 * Schema::definitions() now defines them. Each change is made only when the table still has
	 * the old key, so this can run more than once.
	 *
	 * @throws \RuntimeException When a table can't be changed.
	 */
	public static function shrink_keys(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$failed   = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- changing the plugin's own tables, once.
		foreach ( array( 'zestcart_product_meta', 'zestcart_order_meta' ) as $name ) {
			$table = $wpdb->prefix . $name;
			$part  = $wpdb->get_row( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'object_key' AND Column_name = 'meta_key'", $table ), ARRAY_A );
			if ( is_array( $part ) && 189 !== (int) $part['Sub_part'] && false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX object_key, ADD KEY object_key (object_id,meta_key(189))', $table ) ) ) {
				$failed[] = $table . ': ' . $wpdb->last_error;
			}
		}
		$table = $wpdb->prefix . 'zestcart_email_optouts';
		$cols  = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
		if ( $cols && ! in_array( 'id', $cols, true ) && false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP PRIMARY KEY, ADD COLUMN id bigint(20) unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST, ADD UNIQUE KEY email_scope (email(160),scope)', $table ) ) ) {
			$failed[] = $table . ': ' . $wpdb->last_error;
		}
		// phpcs:enable
		$wpdb->suppress_errors( $suppress );
		if ( $failed ) {
			throw new \RuntimeException( 'Some table keys could not be changed. ' . implode( ' ', $failed ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- stored, escaped where shown.
		}
	}

	/**
	 * Step 26: notes when cart reminder links started carrying a signature, so links in reminders
	 * sent before (no zc_sig) keep working for those carts only.
	 */
	public static function sign_cart_links(): void {
		add_option( 'zestcart_cart_links_signed_at', current_time( 'mysql', true ), '', false );
	}

	/**
	 * Step 25: slug columns become varchar(191) so their unique index fits utf8mb4 on MySQL 5.6.
	 *
	 * Slugs have been at most 180 characters plus a short "-2" suffix, so this changes nothing in
	 * practice; a longer one from an older version is cut and made unique with its ID first, so
	 * shrinking the column can't fail.
	 */
	public static function shorten_slugs(): void {
		global $wpdb;
		foreach ( array( 'zestcart_products', 'zestcart_categories', 'zestcart_tags', 'zestcart_brands' ) as $name ) {
			$table = $wpdb->prefix . $name;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET slug = CONCAT( LEFT( slug, 170 ), '-', id ) WHERE CHAR_LENGTH( slug ) > 191", $table ) );
		}
		self::create_tables();
		update_option( 'zestcart_flush_rewrite', 1, true );
	}

	/**
	 * Steps 11, 13 and 19: new tables, and new store links (/product-category/, /product-tag/, /brand/).
	 */
	public static function add_categories(): void {
		self::create_tables();
		update_option( 'zestcart_flush_rewrite', 1 );
	}

	/**
	 * Step 24: rebuilds rewrite rules for the renamed store query vars.
	 */
	public static function refresh_links(): void {
		update_option( 'zestcart_flush_rewrite', 1, true );
	}

	/**
	 * Step 23: marks as confirmed the customer records that were created for their account.
	 *
	 * Step 22 added `claimed_at` empty for everyone, which would hide every existing customer's
	 * orders until they clicked a confirmation email they never asked for. A record created at or
	 * after its WordPress account was registered had no earlier guest history to take over, so it
	 * is the account's own. A record older than the account (a guest's orders, later matched by
	 * email) stays unconfirmed until its owner proves the address.
	 */
	public static function confirm_own_records(): void {
		global $wpdb;
		$customers = $wpdb->prefix . 'zestcart_customers';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$wpdb->query( "UPDATE {$customers} c INNER JOIN {$wpdb->users} u ON u.ID = c.user_id SET c.claimed_at = c.created_at WHERE c.claimed_at IS NULL AND c.created_at >= u.user_registered" );
	}

	/**
	 * Step 2: payment settings moved from store settings to each gateway's own settings.
	 */
	public static function move_payment_settings(): void {
		$settings = get_option( 'zestcart_settings', array() );
		if ( ! is_array( $settings ) ) {
			return;
		}
		if ( array_key_exists( 'cod_enabled', $settings ) || array_key_exists( 'cod_instructions', $settings ) ) {
			add_option(
				'zestcart_gateway_cod',
				array(
					'enabled'      => (bool) ( $settings['cod_enabled'] ?? true ),
					'instructions' => (string) ( $settings['cod_instructions'] ?? '' ),
				),
				'',
				false
			);
		} else {
			// New stores start with cash on delivery on, as before.
			add_option( 'zestcart_gateway_cod', array( 'enabled' => true ), '', false );
		}
		if ( array_key_exists( 'bank_transfer_enabled', $settings ) || array_key_exists( 'bank_transfer_details', $settings ) ) {
			add_option(
				'zestcart_gateway_bank_transfer',
				array(
					'enabled' => (bool) ( $settings['bank_transfer_enabled'] ?? false ),
					'details' => (string) ( $settings['bank_transfer_details'] ?? '' ),
				),
				'',
				false
			);
		}
		unset( $settings['cod_enabled'], $settings['cod_instructions'], $settings['bank_transfer_enabled'], $settings['bank_transfer_details'] );
		update_option( 'zestcart_settings', $settings, true );
	}

	/**
	 * Step 3: Shop, Cart and Checkout pages, and the /product/ URLs.
	 */
	public static function create_store_pages(): void {
		\ZestCart\Frontend\Pages::ensure();
		update_option( 'zestcart_flush_rewrite', 1, true );
	}

	/**
	 * Step 5: Customer role + My account page.
	 */
	public static function add_accounts(): void {
		\ZestCart\Customers\Accounts::add_role();
		self::create_store_pages();
	}
}
