<?php
/**
 * Storefront routing and page head.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Frontend;

use ZestCart\Catalog\ProductRepository;
use ZestCart\Support\Json;
use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * - /product/{slug}/ renders the Product block inside the active theme
 *   (block themes: the theme's own header and footer template parts).
 * - Title, meta description, canonical and Product structured data for product pages.
 * - Cart and checkout pages are never cached.
 */
final class Storefront {

	public const QUERY_VAR = 'zestcart_product';

	public const CATEGORY_VAR = 'zestcart_category';

	public const TAG_VAR = 'zestcart_tag';

	public const BRAND_VAR = 'zestcart_brand';

	/**
	 * Query arguments that carry a secret (an order key or a token) in the address.
	 */
	public const PRIVATE_LINK_ARGS = array( 'order-received', 'pay', 'zestcart_order_received', 'zc_order_received', 'zestcart_order', 'zc_order', 'zestcart_invoice', 'zc_invoice', 'zestcart_recover', 'zc_recover', 'zestcart_cart_optout', 'zc_cart_optout', 'zestcart_download', 'zc_download', 'zestcart_claim', 'zestcart_email_change' );

	/**
	 * Products.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * The product for the current request, once resolved.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $current = null;

	/**
	 * The category for the current request, once resolved.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $category = null;

	/**
	 * The tag for the current request, once resolved.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $tag = null;

	/**
	 * The brand for the current request, once resolved.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $brand = null;

	/**
	 * Constructor.
	 *
	 * @param ProductRepository $products Products.
	 */
	public function __construct( ProductRepository $products ) {
		$this->products = $products;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'init', array( self::class, 'rewrite' ) );
		add_action( 'init', array( self::class, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_filter( 'posts_pre_query', array( $this, 'skip_main_query' ), 10, 2 );
		add_action( 'template_redirect', array( $this, 'resolve' ), 5 );
		add_filter( 'template_include', array( $this, 'template' ), 99 );
		add_action( 'template_redirect', array( $this, 'maybe_title' ), 6 ); // After resolve().
		add_action( 'template_redirect', array( $this, 'maybe_retitle' ) );
		add_filter( 'wp_robots', array( $this, 'robots' ) );
		add_action( 'send_headers', array( self::class, 'private_link_headers' ) );
		add_action( 'wp_head', array( $this, 'head' ), 1 );
		add_filter( 'zestcart_order_received_url', array( $this, 'order_received_url' ), 5, 2 );
		add_filter( 'zestcart_cart_url', static fn(): string => Pages::url( 'cart' ), 5 );
	}

	/**
	 * Registers /product/{slug}/.
	 */
	public static function rewrite(): void {
		add_rewrite_rule( '^product/([^/]+)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );
		// /product-category/clothing/ and nested /product-category/clothing/t-shirts/ (the last part is the slug).
		add_rewrite_rule( '^product-category/(?:[^/]+/)*([^/]+)/?$', 'index.php?' . self::CATEGORY_VAR . '=$matches[1]', 'top' );
		add_rewrite_rule( '^product-tag/([^/]+)/?$', 'index.php?' . self::TAG_VAR . '=$matches[1]', 'top' );
		add_rewrite_rule( '^brand/([^/]+)/?$', 'index.php?' . self::BRAND_VAR . '=$matches[1]', 'top' );
	}

	/**
	 * Flushes rewrite rules once after install or update (never on every request).
	 */
	public static function maybe_flush(): void {
		if ( get_option( 'zestcart_flush_rewrite' ) ) {
			flush_rewrite_rules( false );
			delete_option( 'zestcart_flush_rewrite' );
		}
	}

	/**
	 * Lets a translation plugin swap the slug for the shopper's language.
	 *
	 * @param string $url  URL.
	 * @param string $kind product, category, tag or brand.
	 * @param string $slug The record's own slug.
	 */
	private static function filter_url( string $url, string $kind, string $slug ): string {
		/**
		 * Filters the public URL of a product, category, tag or brand.
		 *
		 * @param string $url  URL.
		 * @param string $kind product, category, tag or brand.
		 * @param string $slug The record's own slug.
		 */
		return (string) apply_filters( 'zestcart_storefront_url', $url, $kind, $slug );
	}

	/**
	 * Public product URL.
	 *
	 * @param string $slug Product slug.
	 */
	public static function product_url( string $slug ): string {
		$url = get_option( 'permalink_structure' )
			? home_url( user_trailingslashit( 'product/' . rawurlencode( $slug ) ) )
			: add_query_arg( self::QUERY_VAR, rawurlencode( $slug ), home_url( '/' ) );
		return self::filter_url( $url, 'product', $slug );
	}

	/**
	 * Public category URL.
	 *
	 * @param string $slug Category slug.
	 */
	public static function category_url( string $slug ): string {
		$url = get_option( 'permalink_structure' )
			? home_url( user_trailingslashit( 'product-category/' . rawurlencode( $slug ) ) )
			: add_query_arg( self::CATEGORY_VAR, rawurlencode( $slug ), home_url( '/' ) );
		return self::filter_url( $url, 'category', $slug );
	}

	/**
	 * Public tag URL.
	 *
	 * @param string $slug Tag slug.
	 */
	public static function tag_url( string $slug ): string {
		$url = get_option( 'permalink_structure' )
			? home_url( user_trailingslashit( 'product-tag/' . rawurlencode( $slug ) ) )
			: add_query_arg( self::TAG_VAR, rawurlencode( $slug ), home_url( '/' ) );
		return self::filter_url( $url, 'tag', $slug );
	}

	/**
	 * Public brand URL.
	 *
	 * @param string $slug Brand slug.
	 */
	public static function brand_url( string $slug ): string {
		$url = get_option( 'permalink_structure' )
			? home_url( user_trailingslashit( 'brand/' . rawurlencode( $slug ) ) )
			: add_query_arg( self::BRAND_VAR, rawurlencode( $slug ), home_url( '/' ) );
		return self::filter_url( $url, 'brand', $slug );
	}

	/**
	 * The brand being viewed, if this is a brand page.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current_brand(): ?array {
		return self::$brand;
	}

	/**
	 * The tag being viewed, if this is a tag page.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current_tag(): ?array {
		return self::$tag;
	}

	/**
	 * The category being viewed, if this is a category page.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current_category(): ?array {
		return self::$category;
	}

	/**
	 * The product being viewed, if this is a product page.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current_product(): ?array {
		return self::$current;
	}

	/**
	 * Adds the query var.
	 *
	 * @param array<int, string> $vars Vars.
	 * @return array<int, string>
	 */
	public function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		$vars[] = self::CATEGORY_VAR;
		$vars[] = self::TAG_VAR;
		$vars[] = self::BRAND_VAR;
		return $vars;
	}

	/**
	 * Product pages don't need WordPress's posts query; skip it.
	 *
	 * @param array<mixed>|null $posts Posts or null.
	 * @param \WP_Query         $query Query.
	 * @return array<mixed>|null
	 */
	public function skip_main_query( $posts, \WP_Query $query ) {
		if ( $query->is_main_query() && ( '' !== (string) $query->get( self::QUERY_VAR ) || '' !== (string) $query->get( self::CATEGORY_VAR ) || '' !== (string) $query->get( self::TAG_VAR ) || '' !== (string) $query->get( self::BRAND_VAR ) ) ) {
			return array();
		}
		return $posts;
	}

	/**
	 * Loads the product or makes the request a 404.
	 */
	public function resolve(): void {
		$category = (string) get_query_var( self::CATEGORY_VAR );
		if ( '' !== $category ) {
			$this->resolve_category( $category );
			return;
		}
		$tag = (string) get_query_var( self::TAG_VAR );
		if ( '' !== $tag ) {
			$this->resolve_tag( $tag );
			return;
		}
		$brand = (string) get_query_var( self::BRAND_VAR );
		if ( '' !== $brand ) {
			$this->resolve_brand( $brand );
			return;
		}
		$slug = (string) get_query_var( self::QUERY_VAR );
		if ( '' === $slug ) {
			return;
		}
		$product = $this->products->find_by_slug( sanitize_title( $slug ) );
		$preview = $product && 'draft' === $product['status'] && current_user_can( \ZestCart\Plugin::CAPABILITY );
		if ( ! $product || ( 'active' !== $product['status'] && ! $preview ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		self::$current = $product;

		global $wp_query;
		$wp_query->is_home       = false;
		$wp_query->is_404        = false;
		$wp_query->is_page       = false;
		$wp_query->is_front_page = false;
		status_header( 200 );
		if ( $preview ) {
			nocache_headers();
		}
	}

	/**
	 * Loads the category or makes the request a 404.
	 *
	 * @param string $slug Category slug.
	 */
	private function resolve_category( string $slug ): void {
		global $wp_query;
		$cat = zestcart()->categories->find_by_slug( sanitize_title( $slug ) );
		if ( ! $cat ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		self::$category          = $cat;
		$wp_query->is_home       = false;
		$wp_query->is_404        = false;
		$wp_query->is_page       = false;
		$wp_query->is_front_page = false;
		$wp_query->is_archive    = true;
		status_header( 200 );
	}

	/**
	 * Loads the tag or makes the request a 404.
	 *
	 * @param string $slug Tag slug.
	 */
	private function resolve_tag( string $slug ): void {
		global $wp_query;
		$tag = zestcart()->tags->find_by_slug( sanitize_title( $slug ) );
		if ( ! $tag ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		self::$tag               = $tag;
		$wp_query->is_home       = false;
		$wp_query->is_404        = false;
		$wp_query->is_page       = false;
		$wp_query->is_front_page = false;
		$wp_query->is_archive    = true;
		status_header( 200 );
	}

	/**
	 * Loads the brand or makes the request a 404.
	 *
	 * @param string $slug Brand slug.
	 */
	private function resolve_brand( string $slug ): void {
		global $wp_query;
		$brand = zestcart()->brands->find_by_slug( sanitize_title( $slug ) );
		if ( ! $brand ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		self::$brand             = $brand;
		$wp_query->is_home       = false;
		$wp_query->is_404        = false;
		$wp_query->is_page       = false;
		$wp_query->is_front_page = false;
		$wp_query->is_archive    = true;
		status_header( 200 );
	}

	/**
	 * Renders product pages through the theme.
	 *
	 * @param string $template Template file.
	 */
	public function template( string $template ): string {
		if ( null !== self::$category || null !== self::$tag || null !== self::$brand ) {
			// Tag and brand pages use the category page's template: the Category block shows them.
			return $this->category_template();
		}
		if ( null === self::$current ) {
			if ( self::is_personal_page() ) {
				self::do_not_cache(); // Cart, checkout and account show the visitor's own cart and details.
			}
			return $template;
		}

		if ( wp_is_block_theme() ) {
			// Use a theme or site-editor template named "single-zestcart-product" if there is one.
			$custom = get_block_template( get_stylesheet() . '//single-zestcart-product' );
			// WordPress's block template canvas renders whatever these core globals hold.
			global $_wp_current_template_content, $_wp_current_template_id;
			$_wp_current_template_id      = $custom ? $custom->id : 'zestcart//single-product'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$_wp_current_template_content = $custom ? $custom->content // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
				: '<!-- wp:template-part {"slug":"header","area":"header","tagName":"header"} /-->'
				. '<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|50","bottom":"var:preset|spacing|50"}}},"layout":{"type":"constrained","wideSize":"1200px"}} -->'
				. '<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50)"><!-- wp:zestcart/product {"align":"wide"} /--></main>'
				. '<!-- /wp:group -->'
				. '<!-- wp:template-part {"slug":"footer","area":"footer","tagName":"footer"} /-->';
			return ABSPATH . WPINC . '/template-canvas.php';
		}
		return \ZestCart\Support\Templates::locate( 'classic-product.php' );
	}

	/**
	 * Category pages: the theme's header and footer around the Category block.
	 */
	private function category_template(): string {
		if ( wp_is_block_theme() ) {
			$custom = get_block_template( get_stylesheet() . '//zestcart-category' );
			global $_wp_current_template_content, $_wp_current_template_id;
			$_wp_current_template_id      = $custom ? $custom->id : 'zestcart//category'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$_wp_current_template_content = $custom ? $custom->content // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
				: '<!-- wp:template-part {"slug":"header","area":"header","tagName":"header"} /-->'
				. '<!-- wp:group {"tagName":"main","style":{"spacing":{"padding":{"top":"var:preset|spacing|50","bottom":"var:preset|spacing|50"}}},"layout":{"type":"constrained","wideSize":"1200px"}} -->'
				. '<main class="wp-block-group" style="padding-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50)"><!-- wp:zestcart/category {"align":"wide"} /--></main>'
				. '<!-- /wp:group -->'
				. '<!-- wp:template-part {"slug":"footer","area":"footer","tagName":"footer"} /-->';
			return ABSPATH . WPINC . '/template-canvas.php';
		}
		return \ZestCart\Support\Templates::locate( 'classic-category.php' );
	}

	/**
	 * Document title on store pages.
	 */
	public function title(): string {
		// WordPress prints this filter's value as it is, so escape it here.
		return esc_html( $this->store_title() );
	}

	/**
	 * Sets the document title on product, category, tag and brand pages only.
	 */
	public function maybe_title(): void {
		if ( '' !== $this->store_title() ) {
			add_filter( 'pre_get_document_title', array( $this, 'title' ) );
		}
	}

	/**
	 * Unescaped document title for store pages, or '' for other pages.
	 */
	private function store_title(): string {
		if ( self::$current ) {
			return self::$current['name'] . ' – ' . get_bloginfo( 'name' );
		}
		if ( self::$category ) {
			$page = self::page();
			/* translators: 1: category name, 2: page number. */
			$name = $page > 1 ? sprintf( __( '%1$s – Page %2$d', 'zestcart' ), self::$category['name'], $page ) : self::$category['name'];
			return $name . ' – ' . get_bloginfo( 'name' );
		}
		if ( self::$tag || self::$brand ) {
			$term = self::$tag ? self::$tag : self::$brand;
			$page = self::page();
			/* translators: 1: tag or brand name, 2: page number. */
			$name = $page > 1 ? sprintf( __( '%1$s – Page %2$d', 'zestcart' ), $term['name'], $page ) : $term['name'];
			return $name . ' – ' . get_bloginfo( 'name' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['order-received'] ) && is_page( Pages::id( 'checkout' ) ) ) {
			return __( 'Order received', 'zestcart' ) . ' – ' . get_bloginfo( 'name' );
		}
		return '';
	}

	/**
	 * Cart and checkout are personal pages: keep them out of search results.
	 *
	 * @param array<string, bool|string> $robots Robots directives.
	 * @return array<string, bool|string>
	 */
	public function robots( array $robots ): array {
		// Hidden products are for people with the link: keep them out of search results.
		if ( self::$current && 'hidden' === ( self::$current['visibility'] ?? 'visible' ) ) {
			$robots['noindex'] = true;
		}
		$personal = array_filter( array( Pages::id( 'cart' ), Pages::id( 'checkout' ) ) );
		if ( $personal && is_page( $personal ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/**
	 * On the Checkout page's confirmation and pay-for-order views, retitles that page.
	 *
	 * The title filter is added only for those two requests, so every other title on the site is
	 * left to WordPress.
	 */
	public function maybe_retitle(): void {
		if ( is_admin() || '' === $this->checkout_view() ) {
			return;
		}
		add_filter( 'the_title', array( $this, 'received_title' ), 10, 2 );
	}

	/**
	 * Tells WordPress, the browser and page-cache plugins (WP Super Cache, W3 Total Cache,
	 * LiteSpeed, WP Rocket and others read DONOTCACHEPAGE) not to keep a copy of this page: it holds
	 * the visitor's own cart, checkout or account. Called by those blocks as they render, and early
	 * for pages known to hold them, so the headers go out in time on classic themes too.
	 */
	public static function do_not_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page-cache plugins read.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Whether this request shows a page with the visitor's own cart, checkout or account: the store's
	 * Cart, Checkout or My account page, or any page with those blocks or shortcodes on it.
	 */
	public static function is_personal_page(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$id = (int) get_queried_object_id();
		if ( in_array( $id, array_filter( array( Pages::id( 'cart' ), Pages::id( 'checkout' ), Pages::id( 'account' ) ) ), true ) ) {
			return true;
		}
		$content = (string) get_post_field( 'post_content', $id );
		foreach ( array( 'cart', 'checkout', 'account' ) as $block ) {
			if ( has_block( 'zestcart/' . $block, $content ) ) {
				return true;
			}
		}
		foreach ( array( 'zestcart_cart', 'zestcart_checkout', 'zestcart_my_account' ) as $code ) {
			if ( has_shortcode( $content, $code ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pages opened from a link with an order key or token in it: don't send that address to other
	 * sites (analytics, payment scripts, images) as the referrer, and don't let it be cached.
	 */
	public static function private_link_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		foreach ( self::PRIVATE_LINK_ARGS as $arg ) {
			if ( isset( $_GET[ $arg ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides which headers to send.
				header( 'Referrer-Policy: same-origin' );
				nocache_headers();
				return;
			}
		}
	}

	/**
	 * Which special view of the Checkout page this request shows: received, pay or ''.
	 */
	private function checkout_view(): string {
		$checkout = Pages::id( 'checkout' );
		if ( $checkout <= 0 || ! is_page( $checkout ) ) {
			return '';
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only picks a page title; the order key is checked where the order is shown.
		if ( isset( $_GET['order-received'] ) ) {
			return 'received';
		}
		if ( isset( $_GET['pay'] ) ) {
			return 'pay';
		}
		// phpcs:enable
		return '';
	}

	/**
	 * The Checkout page reads "Order received" (or "Pay for order") on those views.
	 *
	 * Runs only on those two views (see maybe_retitle()). Other titles shown on the same page,
	 * such as menu items, are returned through wp_kses_post().
	 *
	 * @param string $title   Title.
	 * @param int    $post_id Post ID.
	 */
	public function received_title( string $title, $post_id = 0 ): string {
		if ( Pages::id( 'checkout' ) === (int) $post_id ) {
			$view = $this->checkout_view();
			if ( 'received' === $view ) {
				return esc_html__( 'Order received', 'zestcart' );
			}
			if ( 'pay' === $view ) {
				return esc_html__( 'Pay for order', 'zestcart' );
			}
		}
		// Any other title on the page (menus, widgets): the HTML a post title may hold, nothing else.
		return wp_kses_post( $title );
	}

	/**
	 * Meta description, canonical and schema.org Product data.
	 */
	public function head(): void {
		if ( self::$category ) {
			$this->category_head( self::$category );
			return;
		}
		if ( self::$tag ) {
			$this->tag_head( self::$tag, self::tag_url( self::$tag['slug'] ) );
			return;
		}
		if ( self::$brand ) {
			$this->tag_head( self::$brand, self::brand_url( self::$brand['slug'] ) );
			return;
		}
		$p = self::$current;
		if ( ! $p ) {
			return;
		}
		$url         = self::product_url( $p['slug'] );
		$description = wp_strip_all_tags( '' !== $p['short_description'] ? $p['short_description'] : $p['description'] );
		$description = mb_substr( trim( (string) preg_replace( '/\s+/', ' ', $description ) ), 0, 160 );
		$currency    = (string) zestcart()->settings->get( 'currency' );

		if ( '' !== $description ) {
			printf( "<meta name=\"description\" content=\"%s\">\n", esc_attr( $description ) );
		}
		printf( "<link rel=\"canonical\" href=\"%s\">\n", esc_url( $url ) );

		$offers = array();
		$prices = 'variable' === $p['type'] ? array_filter( array_column( $p['variants'], 'price' ), 'is_int' ) : array( $p['price'] );
		$prices = array_filter( $prices, 'is_int' );
		if ( $prices ) {
			$decimals = (int) ( \ZestCart\Settings::currencies()[ $currency ][2] ?? 2 );
			$offers   = array(
				'@type'         => 'AggregateOffer',
				'priceCurrency' => $currency,
				'lowPrice'      => number_format( min( $prices ) / ( 10 ** $decimals ), $decimals, '.', '' ),
				'highPrice'     => number_format( max( $prices ) / ( 10 ** $decimals ), $decimals, '.', '' ),
				'offerCount'    => count( $prices ),
				'availability'  => 'out_of_stock' === $p['stock_status'] ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock',
				'url'           => $url,
			);
		}
		$data = array_filter(
			array(
				'@context'    => 'https://schema.org',
				'@type'       => 'Product',
				'name'        => $p['name'],
				'description' => $description,
				'sku'         => $p['sku'],
				'category'    => isset( $p['categories'][0] ) ? $p['categories'][0]['path'] : null,
				'image'       => $p['image']['url'] ?? null,
				'url'         => $url,
				'offers'      => $offers,
			)
		);
		if ( $p['rating_count'] > 0 && zestcart()->settings->get( 'reviews_enabled' ) ) {
			$data['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (string) $p['rating_average'],
				'reviewCount' => $p['rating_count'],
				'bestRating'  => '5',
				'worstRating' => '1',
			);
			foreach ( zestcart()->reviews->published( (int) $p['id'], 1, 5 )['items'] as $r ) {
				$data['review'][] = array(
					'@type'         => 'Review',
					'reviewRating'  => array(
						'@type'       => 'Rating',
						'ratingValue' => (string) $r['rating'],
					),
					'author'        => array(
						'@type' => 'Person',
						'name'  => $r['author'],
					),
					'datePublished' => substr( (string) $r['created_at'], 0, 10 ),
					'reviewBody'    => $r['body'],
				);
			}
		}
		wp_print_inline_script_tag( Json::for_script( $data ), array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * Category pages: description, canonical (with the page number) and breadcrumbs for search engines.
	 *
	 * @param array<string, mixed> $cat Category.
	 */
	private function category_head( array $cat ): void {
		$page        = self::page();
		$url         = self::category_url( $cat['slug'] );
		$canonical   = $page > 1 ? add_query_arg( 'pg', $page, $url ) : $url;
		$description = mb_substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $cat['description'] ) ) ), 0, 160 );
		if ( '' !== $description ) {
			printf( "<meta name=\"description\" content=\"%s\">\n", esc_attr( $description ) );
		}
		printf( "<link rel=\"canonical\" href=\"%s\">\n", esc_url( $canonical ) );

		$items = array();
		foreach ( self::trail( $cat ) as $i => $crumb ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $crumb['name'],
				'item'     => $crumb['url'],
			);
		}
		$data = array(
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $items,
		);
		wp_print_inline_script_tag( Json::for_script( $data ), array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * Tag and brand pages: description and canonical (with the page number).
	 *
	 * @param array<string, mixed> $tag Tag or brand.
	 * @param string               $url Its page.
	 */
	private function tag_head( array $tag, string $url ): void {
		$page        = self::page();
		$description = mb_substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $tag['description'] ) ) ), 0, 160 );
		if ( '' !== $description ) {
			printf( "<meta name=\"description\" content=\"%s\">\n", esc_attr( $description ) );
		}
		printf( "<link rel=\"canonical\" href=\"%s\">\n", esc_url( $page > 1 ? add_query_arg( 'pg', $page, $url ) : $url ) );
	}

	/**
	 * Breadcrumbs from the Shop page down to a category: [ { name, url } ].
	 *
	 * @param array<string, mixed>|null $cat Category, or null for just the Shop page.
	 * @return array<int, array{name: string, url: string}>
	 */
	public static function trail( ?array $cat ): array {
		$trail = array();
		if ( Pages::id( 'shop' ) ) {
			$trail[] = array(
				'name' => get_the_title( Pages::id( 'shop' ) ),
				'url'  => Pages::url( 'shop' ),
			);
		}
		foreach ( $cat ? zestcart()->categories->ancestors( (int) $cat['id'] ) : array() as $c ) {
			$trail[] = array(
				'name' => (string) $c['name'],
				'url'  => self::category_url( (string) $c['slug'] ),
			);
		}
		return $trail;
	}

	/**
	 * Current listing page (?pg=2).
	 */
	public static function page(): int {
		return isset( $_GET['pg'] ) ? max( 1, absint( $_GET['pg'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- paging.
	}

	/**
	 * Order confirmation lives on the Checkout page.
	 *
	 * @param string               $url   Default URL.
	 * @param array<string, mixed> $order Order.
	 */
	public function order_received_url( string $url, array $order ): string {
		return Pages::id( 'checkout' ) ? add_query_arg( 'order-received', $order['order_key'], Pages::url( 'checkout' ) ) : $url;
	}

	/**
	 * Money for display, in the shopper's currency.
	 *
	 * @param int|null $minor Minor units, already in that currency.
	 */
	public static function money( ?int $minor ): string {
		return null === $minor ? '' : Money::format( $minor, \ZestCart\Support\Currencies::current() );
	}

	/**
	 * A catalogue price (store currency) shown in the shopper's currency.
	 *
	 * @param int|null $minor Minor units in the store currency.
	 */
	public static function price( ?int $minor ): string {
		return null === $minor ? '' : self::money( \ZestCart\Support\Currencies::convert( $minor, null, true ) );
	}
}
