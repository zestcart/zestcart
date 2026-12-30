<?php
/**
 * Storefront blocks.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Frontend;

use ZestCart\Catalog\ProductRepository;
use ZestCart\Catalog\QuantityRules;
use ZestCart\Cart\CartService;
use ZestCart\Orders\OrderRepository;
use ZestCart\Orders\OrderStatus;
use ZestCart\Payments\Gateways;
use ZestCart\Support\Countries;
use ZestCart\Support\Currencies;
use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and server-renders the storefront blocks.
 *
 * Blocks render complete HTML on the server; the Interactivity API
 * (assets/store/store.js, ~6 KB) adds behaviour after load. Styles and the
 * script are block assets, so WordPress loads them only on pages that contain
 * a ZestCart block. The Product grid needs no script at all.
 */
final class Blocks {

	private const NS = 'zestcart';

	/**
	 * Products.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Gateways.
	 *
	 * @var Gateways
	 */
	private Gateways $gateways;

	/**
	 * Cart factory.
	 *
	 * @var callable(): CartService
	 */
	private $cart;

	/**
	 * Whether the shared state was printed.
	 *
	 * @var bool
	 */
	private bool $state_ready = false;

	/**
	 * Checkout field values for the page being rendered.
	 *
	 * @var array<string, mixed>
	 */
	private array $checkout_values = array();

	/**
	 * How many times each ID-bearing section was printed on this page.
	 *
	 * @var array<string, int>
	 */
	private static array $printed = array();

	/**
	 * Constructor.
	 *
	 * @param ProductRepository       $products Products.
	 * @param OrderRepository         $orders   Orders.
	 * @param Gateways                $gateways Gateways.
	 * @param callable(): CartService $cart     Cart factory.
	 */
	public function __construct( ProductRepository $products, OrderRepository $orders, Gateways $gateways, callable $cart ) {
		$this->products = $products;
		$this->orders   = $orders;
		$this->gateways = $gateways;
		$this->cart     = $cart;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register' ) );
		add_filter( 'block_categories_all', array( self::class, 'category' ) );
	}

	/**
	 * A "ZestCart" group in the block inserter for the store's blocks.
	 *
	 * @param array<int, array<string, mixed>> $categories Block categories.
	 * @return array<int, array<string, mixed>>
	 */
	public static function category( $categories ): array {
		$categories = (array) $categories;
		if ( ! in_array( 'zestcart', array_column( $categories, 'slug' ), true ) ) {
			$categories[] = array(
				'slug'  => 'zestcart',
				'title' => __( 'ZestCart', 'zestcart' ),
				'icon'  => null,
			);
		}
		return $categories;
	}

	/**
	 * Registers assets and blocks.
	 */
	public function register(): void {
		// The version follows the file, so browsers fetch it again whenever it changes.
		$ver = static fn( string $file ): string => ZESTCART_VERSION . '.' . (int) @filemtime( ZESTCART_DIR . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file just keeps the plugin version.
		wp_register_style( 'zestcart-store', ZESTCART_URL . 'assets/store/store.css', array(), $ver( 'assets/store/store.css' ) );
		wp_style_add_data( 'zestcart-store', 'rtl', 'replace' ); // store-rtl.css for Arabic, Hebrew and other right-to-left languages.
		wp_register_script_module( '@zestcart/store', ZESTCART_URL . 'assets/store/store.js', array( '@wordpress/interactivity' ), $ver( 'assets/store/store.js' ) );

		$asset_file = ZESTCART_DIR . 'assets/build/editor.asset.php';
		if ( is_readable( $asset_file ) ) {
			$asset = require $asset_file;
			wp_register_script( 'zestcart-blocks-editor', ZESTCART_URL . 'assets/build/editor.js', $asset['dependencies'], $asset['version'], true );
			\ZestCart\Support\ScriptTranslations::attach( 'zestcart-blocks-editor' );
		}

		$renderers = array(
			'product-grid'      => 'render_product_grid',
			'category'          => 'render_category',
			'product'           => 'render_product',
			'cart'              => 'render_cart',
			'checkout'          => 'render_checkout',
			'mini-cart'         => 'render_mini_cart',
			'account'           => 'render_account',
			'currency-switcher' => 'render_currency_switcher',
		);
		foreach ( $renderers as $dir => $method ) {
			register_block_type(
				ZESTCART_DIR . 'blocks/' . $dir,
				array(
					// Values are escaped where the markup is built; the finished HTML (add-on output
					// included) then goes through wp_kses() on its way out.
					'render_callback' => fn( $attributes ): string => \ZestCart\Support\Html::kses( (string) $this->$method( is_array( $attributes ) ? $attributes : array() ) ),
				)
			);
		}
	}

	// ---- Product grid (no JavaScript) ----

	/**
	 * Grid of active products with paging.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_product_grid( array $attributes ): string {
		$columns  = max( 1, min( 6, (int) ( $attributes['columns'] ?? 3 ) ) );
		$per_page = max( 1, min( 48, (int) ( $attributes['perPage'] ?? 12 ) ) );
		$page     = Storefront::page();

		// Which category: the block's own setting, else the category page being viewed, else all.
		$category = null;
		if ( '' !== (string) ( $attributes['category'] ?? '' ) ) {
			$category = zestcart()->categories->find_by_slug( (string) $attributes['category'] );
		} elseif ( empty( $attributes['ignorePage'] ) ) {
			$category = Storefront::current_category();
		}
		// Which tag, the same way. A grid can narrow by both.
		$tag = null;
		if ( '' !== (string) ( $attributes['tag'] ?? '' ) ) {
			// A tag that's gone shows no products, not every product.
			$tag = zestcart()->tags->find_by_slug( (string) $attributes['tag'] ) ?? array(
				'id'   => -1,
				'slug' => '',
			);
		} elseif ( empty( $attributes['ignorePage'] ) ) {
			$tag = Storefront::current_tag();
		}
		// And which brand.
		$brand = null;
		if ( '' !== (string) ( $attributes['brand'] ?? '' ) ) {
			$brand = zestcart()->brands->find_by_slug( (string) $attributes['brand'] ) ?? array(
				'id'   => -1,
				'slug' => '',
			);
		} elseif ( empty( $attributes['ignorePage'] ) ) {
			$brand = Storefront::current_brand();
		}

		// A search term in the URL narrows the grid; the shop page and a builder's search
		// widget both use it (?zestcart_search=…; older themes send zc_search).
		$search = \ZestCart\Support\QueryArg::get( 'search' );

		$result = $this->products->list(
			array(
				'status'     => 'active',
				'visibility' => 'visible',
				'page'       => $page,
				'per_page'   => $per_page,
				'category'   => $category ? (int) $category['id'] : '',
				'tag'        => $tag ? (int) $tag['id'] : '',
				'brand'      => $brand ? (int) $brand['id'] : '',
				'search'     => $search,
				'orderby'    => (string) ( $attributes['orderBy'] ?? 'created_at' ),
				'order'      => 'name' === ( $attributes['orderBy'] ?? '' ) ? 'asc' : 'desc',
			)
		);

		$wrapper = get_block_wrapper_attributes( array( 'class' => 'zc-grid-block' ) );
		// Links to the categories one level down (top-level ones on the Shop page).
		$links = ! empty( $attributes['showCategories'] ?? true ) && ! $tag && ! $brand ? $this->category_links( $category ? (int) $category['id'] : 0 ) : '';
		if ( ! $result['items'] ) {
			if ( '' !== $search ) {
				/* translators: %s: what the shopper searched for. */
				$empty = sprintf( __( 'No products match “%s”.', 'zestcart' ), $search );
			} else {
				$empty = $brand ? __( 'No products from this brand yet.', 'zestcart' ) : ( $tag ? __( 'No products with this tag yet.', 'zestcart' ) : ( $category ? __( 'No products in this category yet.', 'zestcart' ) : __( 'No products yet. Check back soon.', 'zestcart' ) ) );
			}
			return sprintf( '<div %s>%s<p class="zc-empty">%s</p></div>', $wrapper, $links, esc_html( $empty ) );
		}

		// What the shopper searched for, above the results.
		$heading = '';
		if ( '' !== $search ) {
			$heading = sprintf(
				'<p class="zc-grid__search">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: what the shopper searched for, 2: number of products. */
						_n( 'Results for “%1$s” (%2$s product)', 'Results for “%1$s” (%2$s products)', (int) $result['total'], 'zestcart' ),
						$search,
						number_format_i18n( (int) $result['total'] )
					)
				)
			);
		}

		$cards = '';
		foreach ( $result['items'] as $i => $p ) {
			$cards .= $this->card( $p, $i, $columns );
		}

		$pages = (int) ceil( $result['total'] / $per_page );
		$nav   = '';
		if ( $pages > 1 ) {
			$nav = '<nav class="zc-pager" aria-label="' . esc_attr__( 'Product pages', 'zestcart' ) . '">';
			if ( $page > 1 ) {
				$nav .= '<a href="' . esc_url( add_query_arg( 'pg', $page - 1 ) ) . '" rel="prev">' . esc_html__( '← Previous', 'zestcart' ) . '</a>';
			}
			/* translators: 1: page, 2: pages. */
			$nav .= '<span>' . esc_html( sprintf( __( 'Page %1$d of %2$d', 'zestcart' ), $page, $pages ) ) . '</span>';
			if ( $page < $pages ) {
				$nav .= '<a href="' . esc_url( add_query_arg( 'pg', $page + 1 ) ) . '" rel="next">' . esc_html__( 'Next →', 'zestcart' ) . '</a>';
			}
			$nav .= '</nav>';
		}

		return sprintf( '<div %1$s>%6$s%5$s<ul class="zc-grid" style="--zc-cols:%2$d">%3$s</ul>%4$s</div>', $wrapper, $columns, $cards, $nav, $links, $heading );
	}

	/**
	 * One product card, as in the shop grid and related products.
	 *
	 * @param array<string, mixed> $p       Product list row.
	 * @param int                  $i       Position (the first row loads its images eagerly).
	 * @param int                  $columns Columns in the grid.
	 */
	public function card( array $p, int $i, int $columns ): string {
		$on_sale  = null !== $p['compare_at_price'] && null !== $p['price_min'] && $p['compare_at_price'] > $p['price_min'];
		$sold_out = 'out_of_stock' === $p['stock_status'];
		$price    = $p['price_min'] !== $p['price_max']
			/* translators: %s: lowest price. */
			? sprintf( __( 'From %s', 'zestcart' ), Storefront::price( $p['price_min'] ) )
			: Storefront::price( $p['price_min'] );
		if ( ! empty( $p['subscription']['enabled'] ) ) {
			$price .= ' ' . \ZestCart\Subscriptions\Plan::per( $p['subscription'] );
		}
		$image = $p['image_id']
			? wp_get_attachment_image(
				(int) $p['image_id'],
				'medium_large',
				false,
				array(
					'class'   => 'zc-card__img',
					'loading' => $i < $columns ? 'eager' : 'lazy',
					'sizes'   => sprintf( '(max-width: 600px) 50vw, %dvw', (int) ceil( 100 / $columns ) ),
					'alt'     => '',
				)
			)
			: '<span class="zc-card__placeholder" aria-hidden="true"></span>';

		$badge = $sold_out ? '<span class="zc-badge zc-badge--muted">' . esc_html__( 'Sold out', 'zestcart' ) . '</span>'
			: ( $on_sale ? '<span class="zc-badge">' . esc_html__( 'Sale', 'zestcart' ) . '</span>' : '' );

		$rating = $p['rating_count'] > 0 && zestcart()->settings->get( 'reviews_enabled' )
			? '<span class="zc-card__rating">' . self::stars( (float) $p['rating_average'] ) . ' <span>(' . esc_html( number_format_i18n( $p['rating_count'] ) ) . ')</span></span>'
			: '';
		/**
		 * Filters buttons shown over a product card's image (wishlist, compare, quick view…).
		 * Return HTML; it sits outside the card's link, so buttons and links work.
		 *
		 * @param string $html    HTML ('' by default).
		 * @param array  $product Product list row.
		 */
		$actions = trim( (string) apply_filters( 'zestcart_product_card_actions', '', $p ) );
		$actions = '' === $actions ? '' : '<div class="zc-card__actions">' . $actions . '</div>';
		return sprintf(
			'<li class="zc-card"><a class="zc-card__link" href="%1$s"><span class="zc-card__media">%2$s%3$s</span><span class="zc-card__name">%4$s</span>%7$s<span class="zc-card__price">%5$s%6$s</span></a>%8$s</li>',
			esc_url( Storefront::product_url( $p['slug'] ) ),
			$image,
			$badge,
			esc_html( $p['name'] ),
			esc_html( $price ),
			$on_sale ? ' <del>' . esc_html( Storefront::price( $p['compare_at_price'] ) ) . '</del>' : '',
			$rating,
			$actions // Add-ons escape their own HTML.
		);
	}

	/**
	 * Links to a category's subcategories that have products (0 = the top-level categories).
	 *
	 * @param int $under Category ID.
	 */
	private function category_links( int $under ): string {
		$filled   = zestcart()->categories->with_products();
		$children = array_filter( zestcart()->categories->children( $under ), static fn( $c ) => isset( $filled[ $c['id'] ] ) );
		if ( ! $children ) {
			return '';
		}
		$items = '';
		foreach ( $children as $c ) {
			$items .= sprintf( '<li><a class="zc-chip" href="%s">%s</a></li>', esc_url( Storefront::category_url( $c['slug'] ) ), esc_html( $c['name'] ) );
		}
		$label = $under ? __( 'Subcategories', 'zestcart' ) : __( 'Categories', 'zestcart' );
		return sprintf( '<nav class="zc-chips" aria-label="%s"><ul>%s</ul></nav>', esc_attr( $label ), $items );
	}

	/**
	 * Breadcrumbs: Shop › Clothing › T-shirts (the last one is the current page).
	 *
	 * @param array<int, array{name: string, url: string}> $trail Links from Storefront::trail().
	 * @param string                                       $here  Current page name.
	 */
	private function breadcrumbs( array $trail, string $here ): string {
		if ( ! $trail ) {
			return '';
		}
		$items = '';
		foreach ( $trail as $crumb ) {
			$items .= sprintf( '<li><a href="%s">%s</a></li>', esc_url( $crumb['url'] ), esc_html( $crumb['name'] ) );
		}
		$items .= sprintf( '<li aria-current="page">%s</li>', esc_html( $here ) );
		return sprintf( '<nav class="zc-crumbs" aria-label="%s"><ol>%s</ol></nav>', esc_attr__( 'Breadcrumb', 'zestcart' ), $items );
	}

	// ---- Category page ----

	/**
	 * A category page: breadcrumbs, name, description, subcategories and its products.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_category( array $attributes ): string {
		$tag = Storefront::current_tag();
		if ( $tag ) {
			return $this->render_tag( $tag, $attributes );
		}
		$brand = Storefront::current_brand();
		if ( $brand ) {
			return $this->render_tag( $brand, $attributes, 'brand' );
		}
		$cat = Storefront::current_category();
		if ( ! $cat && ( wp_is_serving_rest_request() || is_admin() ) ) {
			// Editor preview: the first category.
			$first = zestcart()->categories->all()[0] ?? null;
			$cat   = $first ? zestcart()->categories->find( (int) $first['id'] ) : null;
		}
		if ( ! $cat ) {
			return '';
		}
		$trail = Storefront::trail( $cat );
		array_pop( $trail ); // The category itself is the last crumb, unlinked.
		$grid        = $this->render_product_grid(
			array(
				'category'       => $cat['slug'],
				'columns'        => $attributes['columns'] ?? 3,
				'perPage'        => $attributes['perPage'] ?? 12,
				'orderBy'        => $attributes['orderBy'] ?? 'created_at',
				'showCategories' => true,
			)
		);
		$description = '' !== trim( $cat['description'] ) ? '<div class="zc-category__description">' . wpautop( wp_kses_post( $cat['description'] ) ) . '</div>' : '';
		return sprintf(
			'<div %1$s>%2$s<header class="zc-category__header"><h1 class="zc-category__title">%3$s</h1>%4$s</header>%5$s</div>',
			get_block_wrapper_attributes( array( 'class' => 'zc-category' ) ),
			$this->breadcrumbs( $trail, (string) $cat['name'] ),
			esc_html( $cat['name'] ),
			$description,
			$grid
		);
	}

	// ---- Product ----

	/**
	 * Builds the interactivity context for a product.
	 *
	 * Public because page-builder add-ons (ZestCart → Plugins) place the parts of a product
	 * page as separate widgets. Every part needs the same context the product block uses, so
	 * it is built here once: variations, stock, the shopper's currency and the subscription
	 * wording all stay in step with the storefront.
	 *
	 * @param array<string, mixed> $p Product.
	 * @return array<string, mixed>
	 */
	public function product_context( array $p ): array {
		$images    = $this->images( $p );
		$variants  = array();
		$image_ids = array_column( $images, 'id' );
		foreach ( $p['variants'] as $v ) {
			$variants[] = array(
				'id'         => $v['id'],
				'attributes' => $v['attributes'],
				'price'      => null === $v['price'] ? null : Currencies::convert( (int) $v['price'], null, true ),
				'compare'    => null === $v['compare_at_price'] ? null : Currencies::convert( (int) $v['compare_at_price'], null, true ),
				'maxQty'     => $v['manage_stock'] && ! $p['allow_backorders'] ? max( 0, (int) $v['stock_quantity'] ) : null,
				'available'  => $v['manage_stock'] ? ( $v['stock_quantity'] > 0 || $p['allow_backorders'] ) : 'out_of_stock' !== $v['stock_status'],
				'image'      => $v['image_id'] ? array_search( $v['image_id'], $image_ids, true ) : false,
				// Minimum, maximum and pack size (the product's where the variant has none).
				'rules'      => self::rules_with_note( QuantityRules::for( $p, $v ) ),
			);
		}

		$is_variable = 'variable' === $p['type'];
		$selected    = array();
		if ( $is_variable && $variants ) {
			$pick = null;
			foreach ( $variants as $v ) {
				if ( $v['available'] ) {
					$pick = $v;
					break;
				}
			}
			$selected = ( $pick ?? $variants[0] )['attributes'];
		}

		$context = array(
			'productId'   => $p['id'],
			'type'        => $p['type'],
			'externalUrl' => $p['external_url'],
			// Subscriptions: "/ month" after the price, and the terms under it.
			'per'         => ! empty( $p['subscription']['enabled'] ) ? \ZestCart\Subscriptions\Plan::per( $p['subscription'] ) : '',
			'terms'       => ! empty( $p['subscription']['enabled'] ) ? \ZestCart\Subscriptions\Plan::terms( $p['subscription'], Currencies::current(), null === $p['subscription']['signup_fee'] ? 0 : Currencies::convert( (int) $p['subscription']['signup_fee'] ) ) : '',
			'options'     => $p['options'],
			// Option names and values as shown (a translation); the originals stay the keys.
			'labels'      => (object) ( $p['option_labels'] ?? array() ),
			'variants'    => $variants,
			'selected'    => (object) $selected,
			// Prices in the shopper's currency; store.js formats them as they pick options.
			'price'       => null === $p['price'] ? null : Currencies::convert( (int) $p['price'], null, true ),
			'compare'     => null === $p['compare_at_price'] ? null : Currencies::convert( (int) $p['compare_at_price'], null, true ),
			'maxQty'      => $p['manage_stock'] && ! $p['allow_backorders'] ? max( 0, (int) $p['stock_quantity'] ) : null,
			'available'   => $p['manage_stock'] ? ( $p['stock_quantity'] > 0 || $p['allow_backorders'] ) : 'out_of_stock' !== $p['stock_status'],
			'rules'       => self::rules_with_note( QuantityRules::for( $p ) ),
			'images'      => $images,
			'imageIndex'  => 0,
			'quantity'    => 1,
			'message'     => '',
			'added'       => false,
			'busy'        => false,
		);
		return array_merge( $context, self::product_display( $context ) );
	}

	/**
	 * Quantity rules with their note for the product page ("Sold in packs of 12").
	 *
	 * @param array{min: int, max: int|null, step: int} $rules Rules.
	 * @return array{min: int, max: int|null, step: int, note: string}
	 */
	private static function rules_with_note( array $rules ): array {
		return $rules + array( 'note' => QuantityRules::note( $rules ) );
	}

	/**
	 * Renders one part of a product page.
	 *
	 * For page-builder add-ons: they place a single part (the price, the add-to-cart form,
	 * the gallery) as its own widget instead of the whole product block. The markup is the
	 * same as the product block's, so a builder page and the storefront look and behave
	 * alike, and a change in the storefront carries over.
	 *
	 * The parts that need the shopper to pick options or press a button (gallery, options,
	 * stock, add-to-cart) are wrapped in the same `data-wp-interactive` context the block
	 * uses, so they work on their own. Several of them on one page share ZestCart's single
	 * interactivity state, so they keep in step with each other.
	 *
	 * @param string               $part    title|price|terms|short_description|description|image|options|stock|add_to_cart|meta|tags|breadcrumbs|reviews|tabs|related|share.
	 * @param array<string, mixed> $p       Product.
	 * @param array<string, mixed> $context Product context from product_context(), or array() to build it.
	 * @return string
	 */
	public function product_part( string $part, array $p, array $context = array() ): string {
		if ( ! $context ) {
			$this->state();
			$context = $this->product_context( $p );
		}

		$attr = sprintf(
			'data-wp-interactive="zestcart" %s data-wp-watch="callbacks.syncProduct"',
			wp_interactivity_data_wp_context( $context )
		);

		switch ( $part ) {
			case 'breadcrumbs':
				return $this->breadcrumbs( Storefront::trail( $p['categories'][0] ?? null ), (string) $p['name'] );

			case 'title':
				return sprintf( '<h1 class="zc-product__title wp-block-post-title">%s</h1>', esc_html( (string) $p['name'] ) );

			case 'price':
				$per = (string) ( $context['per'] ?? '' );
				$out = sprintf(
					'<p class="zc-price"%4$s><span class="zc-price__now" data-wp-text="context.priceText">%1$s</span>%2$s<del class="zc-price__was" data-wp-text="context.compareText" data-wp-bind--hidden="!context.compareText"%3$s>%5$s</del>%6$s</p>',
					esc_html( (string) $context['priceText'] ),
					'' !== $per ? '<span class="zc-price__per">' . esc_html( $per ) . '</span>' : '',
					'' === (string) $context['compareText'] ? ' hidden' : '',
					' ' . $attr, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above.
					esc_html( (string) $context['compareText'] ),
					'' !== \ZestCart\Tax\IndiaGst::price_note() ? ' <span class="zc-price__tax">' . esc_html( \ZestCart\Tax\IndiaGst::price_note() ) . '</span>' : ''
				);
				return $out;

			case 'terms':
				return '' !== (string) ( $context['terms'] ?? '' )
					? sprintf( '<p class="zc-product__terms">%s</p>', esc_html( (string) $context['terms'] ) )
					: '';

			case 'short_description':
				return '' !== trim( (string) $p['short_description'] )
					? sprintf( '<div class="zc-product__lead">%s</div>', wp_kses_post( wpautop( (string) $p['short_description'] ) ) )
					: '';

			case 'description':
				return '' !== trim( (string) $p['description'] )
					? sprintf( '<div class="zc-product__description">%s</div>', wp_kses_post( wpautop( (string) $p['description'] ) ) )
					: '';

			case 'image':
				return $this->part_gallery( $p, $attr );

			case 'options':
				// Wrapped in the product's context, like the other interactive parts, so a choice
				// reaches the price, stock and add-to-cart parts (see state.selections in store.js).
				return 'variable' === $p['type'] && $p['options'] ? '<div class="zc-product__options" ' . $attr . '>' . $this->part_options( $p, $context ) . '</div>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above.

			case 'stock':
				return sprintf(
					'<p class="zc-stock"%3$s data-wp-text="context.stockText" data-wp-class--is-low="context.stockLow" data-wp-class--is-out="!context.canAdd">%1$s</p>',
					esc_html( (string) $context['stockText'] ),
					'',
					' ' . $attr // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above.
				);

			case 'add_to_cart':
				return $this->part_add_to_cart( $p, $context, $attr );

			case 'meta':
				return $this->part_meta( $p );

			case 'tags':
				return $this->tag_links( $p['tags'] ?? array() );

			case 'reviews':
				return $this->reviews_section( $p );

			case 'tabs':
				// Wrapped so the tabs' buttons work outside the product block.
				$tabs = ProductPage::tabs_html( ProductPage::tabs( $p, $this->reviews_section( $p ) ) );
				return '' !== $tabs ? '<div data-wp-interactive="zestcart">' . $tabs . '</div>' : '';

			case 'related':
				return $this->related_section( $p );

			case 'share':
				$share = ProductPage::share_html( $p, Storefront::product_url( (string) $p['slug'] ) );
				return '' !== $share ? '<div data-wp-interactive="zestcart">' . $share . '</div>' : '';
		}

		return '';
	}

	/**
	 * The gallery part: main image and thumbnails.
	 *
	 * @param array<string, mixed> $p    Product.
	 * @param string               $attr Interactivity attributes.
	 */
	private function part_gallery( array $p, string $attr ): string {
		$images = $this->images( $p );
		if ( ! $images ) {
			return '<div class="zc-product__gallery"' . ( ' ' . $attr ) . '><span class="zc-card__placeholder" aria-hidden="true"></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above.
		}

		ob_start();
		?>
		<div class="zc-product__gallery" <?php echo $attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above. ?>>
			<div class="zc-product__main">
				<img src="<?php echo esc_url( $images[0]['src'] ); ?>" srcset="<?php echo esc_attr( $images[0]['srcset'] ); ?>" sizes="(max-width: 782px) 100vw, 600px"
					width="<?php echo (int) $images[0]['width']; ?>" height="<?php echo (int) $images[0]['height']; ?>"
					alt="<?php echo esc_attr( $images[0]['alt'] ? $images[0]['alt'] : $p['name'] ); ?>"
					fetchpriority="high" decoding="async"
					data-wp-bind--src="context.imageSrc" data-wp-bind--srcset="context.imageSrcset">
			</div>
			<?php if ( count( $images ) > 1 ) : ?>
				<ul class="zc-product__thumbs">
					<?php foreach ( $images as $i => $img ) : ?>
						<li>
							<button type="button" class="zc-thumb" <?php echo wp_interactivity_data_wp_context( array( 'index' => $i ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								data-wp-on--click="actions.showImage" data-wp-class--is-active="state.isActiveImage"
								aria-label="<?php /* translators: %d: image number. */ echo esc_attr( sprintf( __( 'Show image %d', 'zestcart' ), $i + 1 ) ); ?>">
								<img src="<?php echo esc_url( $img['thumb'] ); ?>" alt="" width="80" height="80" loading="lazy">
							</button>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * An option name or value as shoppers see it: its translation when the product
	 * carries one (`option_labels`, set through `zestcart_product_data`), else itself.
	 *
	 * @param array<string, mixed> $p    Product.
	 * @param string               $text Option name or value.
	 */
	public static function option_label( array $p, string $text ): string {
		$labels = (array) ( $p['option_labels'] ?? array() );
		return isset( $labels[ $text ] ) && '' !== (string) $labels[ $text ] ? (string) $labels[ $text ] : $text;
	}

	/**
	 * The options part: one fieldset per variation option.
	 *
	 * @param array<string, mixed> $p       Product.
	 * @param array<string, mixed> $context Product context.
	 */
	private function part_options( array $p, array $context ): string {
		if ( ! $p['options'] ) {
			return '';
		}
		$selected = (array) $context['selected'];
		ob_start();
		foreach ( $p['options'] as $option ) :
			?>
			<fieldset class="zc-option">
				<legend><?php echo esc_html( self::option_label( $p, (string) $option['name'] ) ); ?>: <strong data-wp-text="state.selectedValue" <?php echo wp_interactivity_data_wp_context( array( 'option' => $option['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php echo esc_html( self::option_label( $p, (string) ( $selected[ $option['name'] ] ?? '' ) ) ); ?></strong></legend>
				<div class="zc-option__values">
					<?php foreach ( $option['values'] as $value ) : ?>
						<button type="button" class="zc-chip"
							<?php
							echo wp_interactivity_data_wp_context( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								array(
									'option' => $option['name'],
									'value'  => $value,
								)
							);
							?>
							data-wp-on--click="actions.selectOption"
							data-wp-class--is-selected="state.isSelected"
							data-wp-class--is-unavailable="!state.isValueAvailable"
							data-wp-bind--aria-pressed="state.isSelected"><?php echo esc_html( self::option_label( $p, (string) $value ) ); ?></button>
					<?php endforeach; ?>
				</div>
			</fieldset>
			<?php
		endforeach;
		return (string) ob_get_clean();
	}

	/**
	 * The add-to-cart part: add-on form fields, quantity, button and the notice.
	 *
	 * The `zestcart_product_form_fields` action runs here, so a donation amount, an
	 * engraving or any other add-on field appears in a builder page exactly as it does in
	 * the storefront.
	 *
	 * @param array<string, mixed> $p       Product.
	 * @param array<string, mixed> $context Product context.
	 * @param string               $attr    Interactivity attributes.
	 */
	private function part_add_to_cart( array $p, array $context, string $attr ): string {
		if ( 'external' === $p['type'] ) {
			return sprintf(
				'<p><a class="wp-element-button zc-buy" href="%s" rel="nofollow noopener" target="_blank">%s</a></p>',
				esc_url( (string) $p['external_url'] ),
				esc_html__( 'Buy now', 'zestcart' )
			);
		}

		ob_start();
		?>
		<div class="zc-product__buy" <?php echo $attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above. ?>>
			<?php
			/**
			 * Prints extra fields in the product form, above Add to cart. Inputs with a
			 * `data-zc-item-data="name"` attribute are sent with the add to cart as `data.name`
			 * (see zestcart_cart_item_data).
			 *
			 * @param array $product Product.
			 */
			do_action( 'zestcart_product_form_fields', $p );
			?>
			<p class="zc-qty-note" data-wp-text="context.qtyNote" data-wp-bind--hidden="!context.qtyNote"<?php echo '' === $context['qtyNote'] ? ' hidden' : ''; ?>><?php echo esc_html( (string) $context['qtyNote'] ); ?></p>
			<div class="zc-buy-row">
				<div class="zc-qty">
					<button type="button" data-wp-on--click="actions.decQuantity" aria-label="<?php esc_attr_e( 'Decrease quantity', 'zestcart' ); ?>">−</button>
					<input type="number" min="<?php echo (int) $context['qtyMin']; ?>" step="<?php echo (int) $context['qtyStep']; ?>" inputmode="numeric" value="<?php echo (int) $context['qtyMin']; ?>" aria-label="<?php esc_attr_e( 'Quantity', 'zestcart' ); ?>"
						data-wp-bind--value="context.quantity" data-wp-bind--min="context.qtyMin" data-wp-bind--step="context.qtyStep" data-wp-bind--max="context.qtyMax" data-wp-on--change="actions.setQuantity">
					<button type="button" data-wp-on--click="actions.incQuantity" aria-label="<?php esc_attr_e( 'Increase quantity', 'zestcart' ); ?>">+</button>
				</div>
				<button type="button" class="wp-element-button zc-buy" data-wp-on--click="actions.addToCart"
					data-wp-bind--disabled="!context.canAdd" data-wp-bind--aria-busy="context.busy" <?php disabled( ! $context['canAdd'] ); ?>>
					<span data-wp-text="context.buttonText"><?php echo esc_html( (string) $context['buttonText'] ); ?></span>
				</button>
			</div>
			<p class="zc-notice" role="status" data-wp-class--is-error="!context.added" data-wp-bind--hidden="!context.message" hidden>
				<span data-wp-text="context.message"></span>
				<a href="<?php echo esc_url( Pages::url( 'cart' ) ); ?>" data-wp-bind--hidden="!context.added"><?php esc_html_e( 'View cart', 'zestcart' ); ?> →</a>
			</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The meta part: SKU, categories, tags and brand.
	 *
	 * @param array<string, mixed> $p Product.
	 */
	private function part_meta( array $p ): string {
		$rows = array();

		if ( '' !== trim( (string) ( $p['sku'] ?? '' ) ) ) {
			$rows[] = sprintf(
				'<span class="zc-product__sku"><span class="zc-product__meta-label">%s</span> %s</span>',
				esc_html__( 'SKU:', 'zestcart' ),
				esc_html( (string) $p['sku'] )
			);
		}

		if ( ! empty( $p['brand'] ) ) {
			$rows[] = sprintf(
				'<span class="zc-product__brand-meta"><span class="zc-product__meta-label">%s</span> <a href="%s">%s</a></span>',
				esc_html__( 'Brand:', 'zestcart' ),
				esc_url( Storefront::brand_url( (string) $p['brand']['slug'] ) ),
				esc_html( (string) $p['brand']['name'] )
			);
		}

		if ( ! empty( $p['categories'] ) ) {
			$links = array();
			foreach ( $p['categories'] as $cat ) {
				$links[] = sprintf( '<a href="%s">%s</a>', esc_url( Storefront::category_url( (string) $cat['slug'] ) ), esc_html( (string) $cat['name'] ) );
			}
			$rows[] = sprintf(
				'<span class="zc-product__categories"><span class="zc-product__meta-label">%s</span> %s</span>',
				esc_html__( 'Categories:', 'zestcart' ),
				implode( ', ', $links )
			);
		}

		if ( ! $rows ) {
			return '';
		}
		return '<p class="zc-product__meta">' . implode( '<span class="zc-product__meta-sep" aria-hidden="true">·</span>', $rows ) . '</p>';
	}

	/**
	 * Single product: gallery, price, options, quantity, add to cart.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_product( array $attributes ): string {
		// A chosen product (the [zestcart_product] shortcode), else the product page being viewed.
		$chosen = (int) ( $attributes['productId'] ?? 0 );
		$p      = $chosen ? $this->products->find( $chosen ) : Storefront::current_product();
		if ( $chosen && $p && 'active' !== ( $p['status'] ?? '' ) ) {
			$p = null;
		}
		if ( ! $p && ( wp_is_serving_rest_request() || is_admin() ) ) {
			// Editor preview: show the newest product.
			$first = $this->products->list(
				array(
					'status'   => 'active',
					'per_page' => 1,
				)
			)['items'][0] ?? null;
			$p     = $first ? $this->products->find( (int) $first['id'] ) : null;
		}
		if ( ! $p ) {
			return '';
		}
		$this->state();

		// One source of truth for the context, shared with product_part().
		$context     = $this->product_context( $p );
		$images      = $context['images'];
		$is_variable = 'variable' === $p['type'];
		$selected    = (array) $context['selected'];
		$main        = $images[ $context['imageIndex'] ] ?? null;

		ob_start();
		?>
		<div <?php echo get_block_wrapper_attributes( array( 'class' => 'zc-product' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			data-wp-interactive="zestcart"
			<?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			data-wp-watch="callbacks.syncProduct">
			<?php echo $this->breadcrumbs( Storefront::trail( $p['categories'][0] ?? null ), (string) $p['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built. ?>
			<div class="zc-product__layout">
			<div class="zc-product__gallery">
				<div class="zc-product__main">
					<?php if ( $main ) : ?>
						<img src="<?php echo esc_url( $main['src'] ); ?>" srcset="<?php echo esc_attr( $main['srcset'] ); ?>" sizes="(max-width: 782px) 100vw, 600px"
							width="<?php echo (int) $main['width']; ?>" height="<?php echo (int) $main['height']; ?>" alt="<?php echo esc_attr( $main['alt'] ? $main['alt'] : $p['name'] ); ?>"
							fetchpriority="high" decoding="async"
							data-wp-bind--src="context.imageSrc" data-wp-bind--srcset="context.imageSrcset">
					<?php else : ?>
						<span class="zc-card__placeholder" aria-hidden="true"></span>
					<?php endif; ?>
				</div>
				<?php if ( count( $images ) > 1 ) : ?>
					<ul class="zc-product__thumbs">
						<?php foreach ( $images as $i => $img ) : ?>
							<li>
								<button type="button" class="zc-thumb" <?php echo wp_interactivity_data_wp_context( array( 'index' => $i ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									data-wp-on--click="actions.showImage" data-wp-class--is-active="state.isActiveImage"
									aria-label="<?php /* translators: %d: image number. */ echo esc_attr( sprintf( __( 'Show image %d', 'zestcart' ), $i + 1 ) ); ?>">
									<img src="<?php echo esc_url( $img['thumb'] ); ?>" alt="" width="80" height="80" loading="lazy">
								</button>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>

			<div class="zc-product__summary">
				<?php if ( ! empty( $p['brand'] ) ) : ?>
					<a class="zc-product__brand" href="<?php echo esc_url( Storefront::brand_url( $p['brand']['slug'] ) ); ?>"><?php echo esc_html( $p['brand']['name'] ); ?></a>
				<?php endif; ?>
				<h1 class="zc-product__title wp-block-post-title"><?php echo esc_html( $p['name'] ); ?></h1>
				<p class="zc-price">
					<span class="zc-price__now" data-wp-text="context.priceText"><?php echo esc_html( $context['priceText'] ); ?></span>
					<?php if ( '' !== $context['per'] ) : ?>
						<span class="zc-price__per"><?php echo esc_html( $context['per'] ); ?></span>
					<?php endif; ?>
					<del class="zc-price__was" data-wp-text="context.compareText" data-wp-bind--hidden="!context.compareText" <?php echo '' === $context['compareText'] ? 'hidden' : ''; ?>><?php echo esc_html( $context['compareText'] ); ?></del>
					<?php if ( '' !== \ZestCart\Tax\IndiaGst::price_note() ) : ?>
						<span class="zc-price__tax"><?php echo esc_html( \ZestCart\Tax\IndiaGst::price_note() ); ?></span>
					<?php endif; ?>
				</p>
				<?php if ( '' !== $context['terms'] ) : ?>
					<p class="zc-product__terms"><?php echo esc_html( $context['terms'] ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $p['short_description'] ) : ?>
					<div class="zc-product__lead"><?php echo wp_kses_post( wpautop( $p['short_description'] ) ); ?></div>
				<?php endif; ?>

				<?php foreach ( $is_variable ? $p['options'] : array() as $option ) : ?>
					<fieldset class="zc-option">
						<legend><?php echo esc_html( self::option_label( $p, (string) $option['name'] ) ); ?>: <strong data-wp-text="state.selectedValue" <?php echo wp_interactivity_data_wp_context( array( 'option' => $option['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php echo esc_html( self::option_label( $p, (string) ( $selected[ $option['name'] ] ?? '' ) ) ); ?></strong></legend>
						<div class="zc-option__values">
							<?php foreach ( $option['values'] as $value ) : ?>
								<button type="button" class="zc-chip"
									<?php
									echo wp_interactivity_data_wp_context( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
										array(
											'option' => $option['name'],
											'value'  => $value,
										)
									);
									?>
									data-wp-on--click="actions.selectOption"
									data-wp-class--is-selected="state.isSelected"
									data-wp-class--is-unavailable="!state.isValueAvailable"
									data-wp-bind--aria-pressed="state.isSelected"><?php echo esc_html( self::option_label( $p, (string) $value ) ); ?></button>
							<?php endforeach; ?>
						</div>
					</fieldset>
				<?php endforeach; ?>

				<p class="zc-stock" data-wp-text="context.stockText" data-wp-class--is-low="context.stockLow" data-wp-class--is-out="!context.canAdd"><?php echo esc_html( $context['stockText'] ); ?></p>

				<?php if ( 'external' === $p['type'] ) : ?>
					<p><a class="wp-element-button zc-buy" href="<?php echo esc_url( (string) $p['external_url'] ); ?>" rel="nofollow noopener" target="_blank"><?php esc_html_e( 'Buy now', 'zestcart' ); ?></a></p>
				<?php else : ?>
					<?php
					/**
					 * Prints extra fields in the product form, above Add to cart. Inputs with a
					 * `data-zc-item-data="name"` attribute are sent with the add to cart as `data.name`
					 * (see zestcart_cart_item_data).
					 *
					 * @param array $product Product.
					 */
					do_action( 'zestcart_product_form_fields', $p );
					?>
					<p class="zc-qty-note" data-wp-text="context.qtyNote" data-wp-bind--hidden="!context.qtyNote"<?php echo '' === $context['qtyNote'] ? ' hidden' : ''; ?>><?php echo esc_html( (string) $context['qtyNote'] ); ?></p>
					<div class="zc-buy-row">
						<div class="zc-qty">
							<button type="button" data-wp-on--click="actions.decQuantity" aria-label="<?php esc_attr_e( 'Decrease quantity', 'zestcart' ); ?>">−</button>
							<input type="number" min="<?php echo (int) $context['qtyMin']; ?>" step="<?php echo (int) $context['qtyStep']; ?>" inputmode="numeric" value="<?php echo (int) $context['qtyMin']; ?>" aria-label="<?php esc_attr_e( 'Quantity', 'zestcart' ); ?>"
								data-wp-bind--value="context.quantity" data-wp-bind--min="context.qtyMin" data-wp-bind--step="context.qtyStep" data-wp-bind--max="context.qtyMax" data-wp-on--change="actions.setQuantity">
							<button type="button" data-wp-on--click="actions.incQuantity" aria-label="<?php esc_attr_e( 'Increase quantity', 'zestcart' ); ?>">+</button>
						</div>
						<button type="button" class="wp-element-button zc-buy" data-wp-on--click="actions.addToCart"
							data-wp-bind--disabled="!context.canAdd" data-wp-bind--aria-busy="context.busy" <?php disabled( ! $context['canAdd'] ); ?>>
							<span data-wp-text="context.buttonText"><?php echo esc_html( $context['buttonText'] ); ?></span>
						</button>
					</div>
					<p class="zc-notice" role="status" data-wp-class--is-error="!context.added" data-wp-bind--hidden="!context.message" hidden>
						<span data-wp-text="context.message"></span>
						<a href="<?php echo esc_url( Pages::url( 'cart' ) ); ?>" data-wp-bind--hidden="!context.added"><?php esc_html_e( 'View cart', 'zestcart' ); ?> →</a>
					</p>
				<?php endif; ?>

				<?php
				ob_start();
				/**
				 * Prints links or buttons in a row under Add to cart: wishlist, compare, size guide,
				 * delivery and returns, ask a question… Each add-on prints its own `<button>` or `<a>`
				 * with the class `zc-product__action`.
				 *
				 * @param array $product Product.
				 */
				do_action( 'zestcart_product_actions', $p );
				$actions = trim( (string) ob_get_clean() );
				if ( '' !== $actions ) {
					echo '<div class="zc-product__actions">' . \ZestCart\Support\Html::kses( $actions ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- add-on HTML, through wp_kses().
				}
				echo $this->part_meta( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
				echo $this->tag_links( $p['tags'] ?? array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
				echo ProductPage::share_html( $p, Storefront::product_url( (string) $p['slug'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
				?>
			</div>
			</div>
			<?php
			// Description, Additional information, custom tabs and Reviews.
			echo ProductPage::tabs_html( ProductPage::tabs( $p, $this->reviews_section( $p ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.

			/**
			 * Prints sections below the product's tabs, above related products (recently viewed,
			 * frequently bought together…).
			 *
			 * @param array $product Product.
			 */
			do_action( 'zestcart_product_after', $p );

			echo $this->related_section( $p ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
			?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * "You may also like": picked products, then others from the same categories.
	 *
	 * @param array<string, mixed> $p Product.
	 */
	private function related_section( array $p ): string {
		$count = (int) zestcart()->settings->get( 'product_related_count' );
		$items = ProductPage::related( $p, $count );
		if ( ! $items ) {
			return '';
		}
		$columns = max( 2, min( 4, count( $items ) ) );
		$cards   = '';
		foreach ( $items as $i => $item ) {
			$cards .= $this->card( $item, $i + $columns, $columns ); // Below the fold: lazy images.
		}
		$id = wp_unique_id( 'zc-related-title-' );
		return sprintf(
			'<section class="zc-related zc-grid-block" aria-labelledby="%4$s"><h2 class="zc-related__title" id="%4$s">%1$s</h2><ul class="zc-grid" style="--zc-cols:%2$d">%3$s</ul></section>',
			esc_html__( 'You may also like', 'zestcart' ),
			$columns,
			$cards, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
			esc_attr( $id )
		);
	}

	/**
	 * A tag or brand page: breadcrumbs, its name (a brand's logo too) and description, and its products.
	 *
	 * @param array<string, mixed> $tag        Tag or brand.
	 * @param array<string, mixed> $attributes Category block attributes.
	 * @param string               $kind       tag | brand.
	 */
	private function render_tag( array $tag, array $attributes, string $kind = 'tag' ): string {
		$grid        = $this->render_product_grid(
			array(
				$kind            => $tag['slug'],
				'columns'        => $attributes['columns'] ?? 3,
				'perPage'        => $attributes['perPage'] ?? 12,
				'orderBy'        => $attributes['orderBy'] ?? 'created_at',
				'showCategories' => false,
				'ignorePage'     => true,
			)
		);
		$description = '' !== trim( $tag['description'] ) ? '<div class="zc-category__description">' . wpautop( wp_kses_post( $tag['description'] ) ) . '</div>' : '';
		$logo        = 'brand' === $kind && ! empty( $tag['image_id'] ) ? wp_get_attachment_image( (int) $tag['image_id'], 'medium', false, array( 'class' => 'zc-brand-logo' ) ) : '';
		return sprintf(
			'<div %1$s>%2$s<header class="zc-category__header">%6$s<h1 class="zc-category__title">%3$s</h1>%4$s</header>%5$s</div>',
			get_block_wrapper_attributes( array( 'class' => 'zc-category zc-category--' . $kind ) ),
			$this->breadcrumbs( Storefront::trail( null ), (string) $tag['name'] ),
			esc_html( $tag['name'] ),
			$description,
			$grid,
			$logo
		);
	}

	/**
	 * A product's tags as links to their pages.
	 *
	 * @param array<int, array{id: int, name: string, slug: string}> $tags Tags.
	 */
	private function tag_links( array $tags ): string {
		if ( ! $tags ) {
			return '';
		}
		$items = '';
		foreach ( $tags as $t ) {
			$items .= sprintf( '<li><a class="zc-tag" href="%s" rel="tag">%s</a></li>', esc_url( Storefront::tag_url( $t['slug'] ) ), esc_html( $t['name'] ) );
		}
		return sprintf( '<nav class="zc-product__tags" aria-label="%1$s"><span class="zc-product__tags-label">%2$s</span><ul>%3$s</ul></nav>', esc_attr__( 'Tags', 'zestcart' ), esc_html__( 'Tags:', 'zestcart' ), $items );
	}

	// ---- Reviews ----

	/**
	 * Stars as text, read out as "4.5 out of 5 stars".
	 *
	 * @param float  $rating Rating.
	 * @param string $extra  Extra class.
	 */
	public static function stars( float $rating, string $extra = '' ): string {
		$pct = max( 0, min( 100, $rating / 5 * 100 ) );
		/* translators: %s: rating, e.g. 4.5. */
		$label = sprintf( __( '%s out of 5 stars', 'zestcart' ), number_format_i18n( $rating, 1 ) );
		return sprintf(
			'<span class="zc-stars %1$s" role="img" aria-label="%2$s"><span class="zc-stars__on" style="width:%3$s%%" aria-hidden="true">★★★★★</span><span aria-hidden="true">★★★★★</span></span>',
			esc_attr( $extra ),
			esc_attr( $label ),
			esc_attr( (string) round( $pct, 1 ) )
		);
	}

	/**
	 * Reviews under a product: summary, approved reviews (10 a page) and the form.
	 *
	 * @param array<string, mixed> $p Product.
	 */
	private function reviews_section( array $p ): string {
		$settings = zestcart()->settings;
		if ( ! $settings->get( 'reviews_enabled' ) ) {
			return '';
		}
		$reviews = zestcart()->reviews;
		$summary = $reviews->summary( (int) $p['id'] );
		$page    = isset( $_GET['reviews'] ) ? max( 1, absint( $_GET['reviews'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- paging.
		$list    = $summary['count'] ? $reviews->published( (int) $p['id'], $page ) : array(
			'items' => array(),
			'total' => 0,
		);
		$store   = (string) $settings->get( 'store_name' );
		$store   = '' !== $store ? $store : get_bloginfo( 'name' );
		$user    = wp_get_current_user();
		$context = array(
			'productId'   => (int) $p['id'],
			'reviewBusy'  => false,
			'reviewDone'  => false,
			'reviewError' => false,
			'reviewMsg'   => '',
		);

		ob_start();
		?>
		<section class="zc-reviews" id="reviews" aria-labelledby="zc-reviews-title" data-wp-interactive="zestcart" <?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<h2 id="zc-reviews-title" class="zc-reviews__title"><?php esc_html_e( 'Reviews', 'zestcart' ); ?></h2>

			<?php if ( $summary['count'] ) : ?>
				<div class="zc-reviews__summary">
					<div class="zc-reviews__score">
						<span class="zc-reviews__average"><?php echo esc_html( number_format_i18n( (float) $summary['average'], 1 ) ); ?></span>
						<?php echo self::stars( (float) $summary['average'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span class="zc-reviews__count">
							<?php
							/* translators: %s: number of reviews. */
							echo esc_html( sprintf( _n( 'Based on %s review', 'Based on %s reviews', $summary['count'], 'zestcart' ), number_format_i18n( $summary['count'] ) ) );
							?>
						</span>
					</div>
					<ul class="zc-reviews__bars">
						<?php foreach ( $summary['stars'] as $star => $n ) : ?>
							<li>
								<?php /* translators: %d: number of stars. */ ?>
								<span><?php echo esc_html( sprintf( _n( '%d star', '%d stars', $star, 'zestcart' ), $star ) ); ?></span>
								<span class="zc-reviews__bar"><span style="width:<?php echo esc_attr( (string) round( $n / $summary['count'] * 100 ) ); ?>%"></span></span>
								<span class="zc-reviews__n"><?php echo esc_html( number_format_i18n( $n ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>

				<ol class="zc-reviews__list">
					<?php foreach ( $list['items'] as $r ) : ?>
						<li class="zc-review">
							<div class="zc-review__top">
								<?php echo self::stars( (float) $r['rating'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<?php if ( '' !== $r['title'] ) : ?>
									<strong class="zc-review__title"><?php echo esc_html( $r['title'] ); ?></strong>
								<?php endif; ?>
							</div>
							<p class="zc-review__body"><?php echo nl2br( esc_html( $r['body'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
							<p class="zc-review__meta">
								<span><?php echo esc_html( $r['author'] ); ?></span>
								<?php if ( $r['verified'] ) : ?>
									<span class="zc-review__verified"><?php esc_html_e( 'Verified buyer', 'zestcart' ); ?></span>
								<?php endif; ?>
								<time datetime="<?php echo esc_attr( $r['created_at'] ); ?>"><?php echo esc_html( wp_date( get_option( 'date_format' ), (int) strtotime( $r['created_at'] ) ) ); ?></time>
							</p>
							<?php if ( $r['reply'] ) : ?>
								<div class="zc-review__reply">
									<?php /* translators: %s: store name. */ ?>
									<strong><?php echo esc_html( sprintf( __( 'Reply from %s', 'zestcart' ), $store ) ); ?></strong>
									<p><?php echo nl2br( esc_html( $r['reply'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
								</div>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ol>
				<?php
				$pages = (int) ceil( $list['total'] / 10 );
				if ( $pages > 1 ) :
					?>
					<nav class="zc-pager" aria-label="<?php esc_attr_e( 'Review pages', 'zestcart' ); ?>">
						<?php if ( $page > 1 ) : ?>
							<a href="<?php echo esc_url( add_query_arg( 'reviews', $page - 1 ) . '#reviews' ); ?>" rel="prev"><?php esc_html_e( '← Newer', 'zestcart' ); ?></a>
						<?php endif; ?>
						<?php /* translators: 1: page, 2: pages. */ ?>
						<span><?php echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'zestcart' ), $page, $pages ) ); ?></span>
						<?php if ( $page < $pages ) : ?>
							<a href="<?php echo esc_url( add_query_arg( 'reviews', $page + 1 ) . '#reviews' ); ?>" rel="next"><?php esc_html_e( 'Older →', 'zestcart' ); ?></a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
			<?php else : ?>
				<?php /* translators: %s: product name. */ ?>
				<p class="zc-reviews__none"><?php echo esc_html( sprintf( __( 'No reviews yet. Be the first to review %s.', 'zestcart' ), $p['name'] ) ); ?></p>
			<?php endif; ?>

			<details class="zc-review-form" data-wp-bind--hidden="context.reviewDone">
				<summary class="wp-element-button"><?php esc_html_e( 'Write a review', 'zestcart' ); ?></summary>
				<form method="post" action="" data-wp-on--submit="actions.submitReview" novalidate>
					<noscript><p class="zc-notice is-error"><?php esc_html_e( 'Turn on JavaScript in your browser to send a review.', 'zestcart' ); ?></p></noscript>
					<fieldset class="zc-rate">
						<legend><?php esc_html_e( 'Your rating', 'zestcart' ); ?> <span aria-hidden="true">*</span></legend>
						<div class="zc-rate__stars">
							<?php for ( $i = 5; $i >= 1; $i-- ) : ?>
								<input type="radio" id="zc-rate-<?php echo (int) $i; ?>" name="rating" value="<?php echo (int) $i; ?>" required>
								<?php /* translators: %d: number of stars. */ ?>
								<label for="zc-rate-<?php echo (int) $i; ?>" title="<?php echo esc_attr( sprintf( _n( '%d star', '%d stars', $i, 'zestcart' ), $i ) ); ?>"><span class="screen-reader-text"><?php echo esc_html( sprintf( _n( '%d star', '%d stars', $i, 'zestcart' ), $i ) ); ?></span>★</label>
							<?php endfor; ?>
						</div>
					</fieldset>
					<p class="zc-field">
						<label for="zc-review-title"><?php esc_html_e( 'Title', 'zestcart' ); ?> <span class="zc-optional"><?php esc_html_e( '(optional)', 'zestcart' ); ?></span></label>
						<input type="text" id="zc-review-title" name="title" maxlength="150">
					</p>
					<p class="zc-field">
						<label for="zc-review-body"><?php esc_html_e( 'Your review', 'zestcart' ); ?> <span aria-hidden="true">*</span></label>
						<textarea id="zc-review-body" name="body" rows="5" minlength="10" maxlength="5000" required></textarea>
					</p>
					<?php if ( $user->exists() ) : ?>
						<?php /* translators: %s: customer's name. */ ?>
						<p class="zc-review-form__as"><?php echo esc_html( sprintf( __( 'Posting as %s.', 'zestcart' ), $user->display_name ) ); ?></p>
					<?php else : ?>
						<div class="zc-review-form__who">
							<p class="zc-field">
								<label for="zc-review-name"><?php esc_html_e( 'Name', 'zestcart' ); ?> <span aria-hidden="true">*</span></label>
								<input type="text" id="zc-review-name" name="name" autocomplete="name" maxlength="100" required>
							</p>
							<p class="zc-field">
								<label for="zc-review-email"><?php esc_html_e( 'Email', 'zestcart' ); ?> <span aria-hidden="true">*</span></label>
								<input type="email" id="zc-review-email" name="email" autocomplete="email" required aria-describedby="zc-review-email-help">
								<span class="zc-field__help" id="zc-review-email-help"><?php esc_html_e( 'Not shown. Use the one from your order to get the Verified buyer label.', 'zestcart' ); ?></span>
							</p>
						</div>
					<?php endif; ?>
					<p class="zc-hp" aria-hidden="true"><label><?php esc_html_e( 'Leave this empty', 'zestcart' ); ?> <input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>
					<button type="submit" class="wp-element-button" data-wp-bind--disabled="context.reviewBusy" data-wp-bind--aria-busy="context.reviewBusy"><?php esc_html_e( 'Send review', 'zestcart' ); ?></button>
				</form>
			</details>
			<p class="zc-notice" role="status" data-wp-class--is-error="context.reviewError" data-wp-bind--hidden="!context.reviewMsg" data-wp-text="context.reviewMsg" hidden></p>
		</section>
		<?php
		return self::unique_ids( (string) ob_get_clean(), 'reviews', '(?:reviews|zc-reviews?-[a-z-]+|zc-rate-\\d)' );
	}

	/**
	 * Gives a section's IDs a number when it is printed more than once on a page (two product
	 * shortcodes, a mini cart in the header and the mobile menu), so labels, aria-controls and
	 * aria-labelledby point at their own copy. The first copy keeps its IDs, so #reviews links work.
	 *
	 * @param string $html    Section HTML.
	 * @param string $section Section name.
	 * @param string $ids     Pattern matching the section's IDs.
	 */
	private static function unique_ids( string $html, string $section, string $ids ): string {
		self::$printed[ $section ] = ( self::$printed[ $section ] ?? 0 ) + 1;
		$n                         = self::$printed[ $section ];
		if ( $n < 2 ) {
			return $html;
		}
		return (string) preg_replace( '/\\b(id|for|aria-controls|aria-labelledby|aria-describedby)="(' . $ids . ')"/', '$1="$2-' . $n . '"', $html );
	}

	/**
	 * Price, stock and button text for the current selection. Mirrors callbacks.syncProduct in store.js.
	 *
	 * @param array<string, mixed> $c Product context.
	 * @return array<string, mixed>
	 */
	public static function product_display( array $c ): array {
		$price     = $c['price'];
		$compare   = $c['compare'];
		$max       = $c['maxQty'];
		$available = $c['available'];
		$rules     = $c['rules'] ?? QuantityRules::normalise( null, null, null );
		$image     = 0;

		if ( 'variable' === $c['type'] ) {
			$variant = null;
			foreach ( $c['variants'] as $v ) {
				if ( $v['attributes'] == (array) $c['selected'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- key order may differ.
					$variant = $v;
					break;
				}
			}
			$price     = $variant['price'] ?? null;
			$compare   = $variant['compare'] ?? null;
			$max       = $variant['maxQty'] ?? null;
			$available = $variant ? $variant['available'] : false;
			$rules     = $variant['rules'] ?? $rules;
			if ( $variant && false !== $variant['image'] ) {
				$image = (int) $variant['image'];
			}
		}

		// The quantity box: from the minimum, in packs, up to the lower of the maximum and the stock.
		$ceiling = QuantityRules::ceiling( $rules, $max );
		if ( null !== $ceiling && $ceiling < $rules['min'] ) {
			$available = false; // Fewer left than the smallest quantity it's sold in.
		}
		$can_add = $available && null !== $price && 'external' !== $c['type'];
		$low     = $can_add && null !== $max && $max <= 5;
		$img     = $c['images'][ $image ] ?? null;

		if ( ! $available ) {
			$stock = __( 'Out of stock', 'zestcart' );
		} elseif ( $low ) {
			/* translators: %d: units left. */
			$stock = sprintf( _n( 'Only %d left', 'Only %d left', (int) $max, 'zestcart' ), (int) $max );
		} else {
			$stock = 'external' === $c['type'] ? '' : __( 'In stock', 'zestcart' );
		}

		return array(
			'priceText'   => Storefront::money( $price ),
			'compareText' => null !== $compare && null !== $price && $compare > $price ? Storefront::money( $compare ) : '',
			'stockText'   => $stock,
			'stockLow'    => $low,
			'canAdd'      => $can_add,
			'qtyMax'      => $ceiling,
			'qtyMin'      => $rules['min'],
			'qtyStep'     => $rules['step'],
			'qtyNote'     => QuantityRules::note( $rules ),
			'quantity'    => $rules['min'],
			'buttonText'  => $can_add ? __( 'Add to cart', 'zestcart' ) : __( 'Sold out', 'zestcart' ),
			'imageIndex'  => $image,
			'imageSrc'    => $img['src'] ?? '',
			'imageSrcset' => $img['srcset'] ?? '',
		);
	}

	/**
	 * Product images (main, gallery, then variant images), de-duplicated.
	 *
	 * @param array<string, mixed> $p Product.
	 * @return array<int, array{id: int, src: string, srcset: string, thumb: string, alt: string, width: int, height: int}>
	 */
	private function images( array $p ): array {
		$ids = array_merge( array( $p['image_id'] ), $p['gallery_ids'], array_column( $p['variants'], 'image_id' ) );
		$out = array();
		foreach ( array_values( array_unique( array_filter( $ids ) ) ) as $id ) {
			$large = wp_get_attachment_image_src( (int) $id, 'large' );
			if ( ! $large ) {
				continue;
			}
			$out[] = array(
				'id'     => (int) $id,
				'src'    => $large[0],
				'srcset' => (string) wp_get_attachment_image_srcset( (int) $id, 'large' ),
				'thumb'  => (string) wp_get_attachment_image_url( (int) $id, 'thumbnail' ),
				'alt'    => (string) get_post_meta( (int) $id, '_wp_attachment_image_alt', true ),
				'width'  => (int) $large[1],
				'height' => (int) $large[2],
			);
		}
		return $out;
	}

	// ---- Cart ----

	/**
	 * Why the order can't be placed yet (minimum order amount…), kept current as the cart changes.
	 *
	 * @param array<string, mixed> $cart Cart, for the first render; [] when the store fills it in.
	 */
	private function order_limit_notice( array $cart ): string {
		$text = implode( ' ', (array) ( $cart['order_limits'] ?? array() ) );
		return '<p class="zc-notice zc-notice--limit" role="status" data-wp-bind--hidden="!state.orderBlocked" data-wp-text="state.orderLimitText"' . ( '' === $text ? ' hidden' : '' ) . '>' . esc_html( $text ) . '</p>';
	}

	/**
	 * Cart page.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_cart( array $attributes ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		Storefront::do_not_cache();
		$cart = ( $this->cart )()->get();
		$this->state( $cart );
		ob_start();
		?>
		<div <?php echo get_block_wrapper_attributes( array( 'class' => 'zc-cart' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> data-wp-interactive="zestcart" data-wp-context='{"busyKey":""}'>
			<div class="zc-cart__empty" data-wp-bind--hidden="!state.cartEmpty">
				<p><?php esc_html_e( 'Your cart is empty.', 'zestcart' ); ?></p>
				<p><a class="wp-element-button" href="<?php echo esc_url( Pages::url( 'shop' ) ); ?>"><?php esc_html_e( 'Continue shopping', 'zestcart' ); ?></a></p>
			</div>
			<div class="zc-cart__body" data-wp-bind--hidden="state.cartEmpty">
				<p class="zc-notice" role="status" data-wp-bind--hidden="!state.cartNotice" data-wp-text="state.cartNotice"></p>
				<ul class="zc-lines">
					<template data-wp-each--item="state.cart.items" data-wp-each-key="context.item.key">
						<li class="zc-line" data-wp-class--is-busy="state.lineBusy">
							<p class="zc-line__group" data-wp-text="context.item.group_heading" data-wp-bind--hidden="!context.item.group_heading" hidden></p>
							<a class="zc-line__media" data-wp-bind--href="context.item.url" tabindex="-1" aria-hidden="true">
								<img data-wp-bind--src="context.item.image" data-wp-bind--hidden="!context.item.image" alt="" width="80" height="80" loading="lazy">
							</a>
							<div class="zc-line__info">
								<a class="zc-line__name" data-wp-bind--href="context.item.url" data-wp-text="context.item.name"></a>
								<span class="zc-line__meta" data-wp-text="context.item.variant_label"></span>
								<span class="zc-line__meta" data-wp-text="context.item.unit_text"></span>
								<span class="zc-line__meta zc-line__store" data-wp-text="context.item.store_text" data-wp-bind--hidden="!context.item.store_text"></span>
							</div>
							<div class="zc-qty">
								<button type="button" data-wp-on--click="actions.decLine" aria-label="<?php esc_attr_e( 'Decrease quantity', 'zestcart' ); ?>">−</button>
								<input type="number" min="0" inputmode="numeric" data-wp-bind--value="context.item.quantity" data-wp-bind--step="context.item.quantity_step" data-wp-bind--max="context.item.max_quantity" data-wp-on--change="actions.setLine" aria-label="<?php esc_attr_e( 'Quantity', 'zestcart' ); ?>">
								<button type="button" data-wp-on--click="actions.incLine" aria-label="<?php esc_attr_e( 'Increase quantity', 'zestcart' ); ?>">+</button>
							</div>
							<span class="zc-line__total" data-wp-text="context.item.total_text"></span>
							<button type="button" class="zc-line__remove" data-wp-on--click="actions.removeLine"><?php esc_html_e( 'Remove', 'zestcart' ); ?></button>
						</li>
					</template>
				</ul>
				<div class="zc-summary">
					<dl class="zc-totals">
						<div><dt><?php esc_html_e( 'Subtotal', 'zestcart' ); ?></dt><dd data-wp-text="state.cart.totals_text.subtotal"></dd></div>
						<div data-wp-bind--hidden="!state.hasDiscount"><dt data-wp-text="state.discountLabel"><?php esc_html_e( 'Discount', 'zestcart' ); ?></dt><dd class="zc-totals__discount" data-wp-text="state.discountText"></dd></div>
						<div><dt><?php esc_html_e( 'Shipping', 'zestcart' ); ?></dt><dd><?php esc_html_e( 'Calculated at checkout', 'zestcart' ); ?></dd></div>
						<div class="zc-totals__grand"><dt><?php esc_html_e( 'Total', 'zestcart' ); ?></dt><dd data-wp-text="state.cart.totals_text.total"></dd></div>
					</dl>
					<?php echo $this->coupon_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $this->summary_fields( 'cart', $cart ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $this->order_limit_notice( $cart ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<a class="wp-element-button zc-buy" href="<?php echo esc_url( Pages::url( 'checkout' ) ); ?>" data-wp-bind--aria-disabled="state.orderBlocked" data-wp-on--click="actions.guardCheckout"<?php echo empty( $cart['order_limits'] ) ? '' : ' aria-disabled="true"'; ?>><?php esc_html_e( 'Checkout', 'zestcart' ); ?></a>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ---- Checkout and order received ----

	/**
	 * Checkout form, or the order confirmation when ?order-received={key}.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_checkout( array $attributes ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		Storefront::do_not_cache();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the key is the secret.
		$key = isset( $_GET['order-received'] ) ? sanitize_text_field( wp_unslash( $_GET['order-received'] ) ) : '';
		if ( '' !== $key ) {
			$order = \ZestCart\Orders\OrderRepository::is_key( $key ) ? $this->orders->find_by_key( $key ) : null;
			return $order ? $this->render_received( $order ) : '<p class="zc-empty">' . esc_html__( 'We couldn’t find that order.', 'zestcart' ) . '</p>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the key is the secret.
		$pay = isset( $_GET['pay'] ) ? sanitize_text_field( wp_unslash( $_GET['pay'] ) ) : '';
		if ( '' !== $pay ) {
			$order = \ZestCart\Orders\OrderRepository::is_key( $pay ) ? $this->orders->find_by_key( $pay ) : null;
			return $order ? $this->render_pay( $order ) : '<p class="zc-empty">' . esc_html__( 'We couldn’t find that order.', 'zestcart' ) . '</p>';
		}

		$cart = ( $this->cart )()->get();
		$this->state( $cart );
		$wrapper = get_block_wrapper_attributes( array( 'class' => 'zc-checkout' ) );
		if ( ! $cart['items'] ) {
			return sprintf(
				'<div %1$s><div class="zc-cart__empty"><p>%2$s</p><p><a class="wp-element-button" href="%3$s">%4$s</a></p></div></div>',
				$wrapper,
				esc_html__( 'Your cart is empty.', 'zestcart' ),
				esc_url( Pages::url( 'shop' ) ),
				esc_html__( 'Continue shopping', 'zestcart' )
			);
		}

		$methods  = array_values( $this->gateways->enabled( Currencies::current() ) );
		$prefill  = $this->prefill();
		$currency = (string) zestcart()->settings->get( 'currency' );
		$default  = array(
			'INR' => 'IN',
			'USD' => 'US',
			'GBP' => 'GB',
			'AED' => 'AE',
			'SAR' => 'SA',
			'MYR' => 'MY',
			'SGD' => 'SG',
			'AUD' => 'AU',
			'CAD' => 'CA',
			'JPY' => 'JP',
		)[ $currency ] ?? '';

		// Field values live in context so a re-render (e.g. showing an error) never wipes what the shopper typed.
		$values = array( 'email' => (string) ( $prefill['email'] ?? '' ) );
		foreach ( (array) ( $prefill['billing'] ?? array() ) as $k => $v ) {
			$values[ 'billing.' . $k ] = (string) $v;
		}
		$values['billing.country']  = $values['billing.country'] ?? $default;
		$values['shipping.country'] = $default;
		$values['customer_note']    = '';
		foreach ( \ZestCart\Orders\CheckoutFields::get()['custom'] as $f ) {
			$values[ 'fields.' . $f['key'] ] = 'checkbox' === $f['type'] ? false : '';
		}
		$values['create_account']        = ! is_user_logged_in() && ! zestcart()->settings->get( 'guest_checkout' );
		$values['account_password']      = '';
		$values['cart_reminder_consent'] = false;
		$values['marketing_opt_in']      = false;
		$this->checkout_values           = $values;

		// Show delivery options and tax straight away for the address we already know.
		if ( empty( $cart['shipping']['destination'] ) && '' !== $values['billing.country'] ) {
			$cart = ( $this->cart )()->set_destination(
				array(
					'country'  => $values['billing.country'],
					'state'    => $values['billing.state'] ?? '',
					'postcode' => $values['billing.postcode'] ?? '',
					'city'     => $values['billing.city'] ?? '',
				)
			);
			$this->state( $cart );
		}

		$context = array(
			'values'        => $values,
			'errors'        => (object) array(),
			'message'       => '',
			'busy'          => false,
			'shipElsewhere' => false,
			'method'        => $methods ? $methods[0]->id() : '',
			'isCheckout'    => true,
			// Abandoned-cart reminders: whether to save the email, and whether a tick is needed first.
			'cartReminders' => \ZestCart\Cart\AbandonedCarts::settings()['enabled'],
			'askConsent'    => \ZestCart\Cart\AbandonedCarts::settings()['require_consent'],
		);

		ob_start();
		?>
		<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> data-wp-interactive="zestcart" <?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<div class="zc-checkout__layout">
			<form method="post" action="" class="zc-checkout__form" novalidate data-wp-on--submit="actions.placeOrder" data-wp-init="callbacks.rememberEmail">
				<noscript><p class="zc-notice is-error"><?php esc_html_e( 'Checkout needs JavaScript, which secure card payments rely on. Turn it on in your browser to place your order.', 'zestcart' ); ?></p></noscript>
				<section class="zc-section">
					<h2><?php esc_html_e( 'Contact', 'zestcart' ); ?></h2>
					<?php $this->field( 'email', __( 'Email', 'zestcart' ), 'email', 'email', $prefill['email'] ?? '' ); ?>
					<?php $this->cart_reminder_notice(); ?>
					<?php $this->checkout_account(); ?>
					<?php $this->marketing_checkbox(); ?>
					<?php $this->custom_fields( 'contact' ); ?>
				</section>

				<section class="zc-section">
					<h2><?php echo esc_html( $cart['needs_shipping'] ? __( 'Delivery address', 'zestcart' ) : __( 'Billing details', 'zestcart' ) ); ?></h2>
					<?php $this->address_fields( 'billing', $prefill['billing'] ?? array(), $default, (bool) $cart['needs_shipping'] ); ?>
					<?php $this->custom_fields( 'address' ); ?>
				</section>

				<?php if ( $cart['needs_shipping'] ) : ?>
					<section class="zc-section">
						<label class="zc-check">
							<input type="checkbox" name="ship_elsewhere" data-wp-bind--checked="context.shipElsewhere" data-wp-on--change="actions.toggleShipping">
							<?php esc_html_e( 'Ship to a different address', 'zestcart' ); ?>
						</label>
						<div class="zc-ship" data-wp-bind--hidden="!context.shipElsewhere" hidden>
							<?php $this->address_fields( 'shipping', array(), $default, true ); ?>
						</div>
					</section>

					<section class="zc-section">
						<h2><?php esc_html_e( 'Delivery', 'zestcart' ); ?></h2>
						<p class="zc-muted-text" data-wp-bind--hidden="!state.needsAddress"><?php esc_html_e( 'Enter your address to see delivery options.', 'zestcart' ); ?></p>
						<p class="zc-notice is-error" data-wp-bind--hidden="!state.shippingUnavailable"><?php esc_html_e( 'Sorry, we don’t deliver to this address yet.', 'zestcart' ); ?></p>
						<div class="zc-methods" role="radiogroup" aria-label="<?php esc_attr_e( 'Delivery option', 'zestcart' ); ?>" data-wp-bind--hidden="!state.hasRates">
							<template data-wp-each--rate="state.cart.shipping.rates" data-wp-each-key="context.rate.id">
								<label class="zc-method" data-wp-class--is-selected="state.isRateSelected">
									<input type="radio" name="shipping_rate" data-wp-bind--value="context.rate.id" data-wp-bind--checked="state.isRateSelected" data-wp-on--change="actions.chooseRate">
									<span class="zc-method__title"><span data-wp-text="context.rate.label"></span><span class="zc-method__price" data-wp-text="context.rate.cost_text"></span></span>
									<span class="zc-method__desc zc-pre" data-wp-text="context.rate.description"></span>
								</label>
							</template>
						</div>
						<p class="zc-field__error" data-wp-context='{"field":"shipping_rate"}' data-wp-text="state.fieldError"></p>
					</section>
				<?php endif; ?>

				<section class="zc-section">
					<h2><?php esc_html_e( 'Payment', 'zestcart' ); ?></h2>
					<?php if ( ! $methods ) : ?>
						<p class="zc-notice is-error"><?php esc_html_e( 'This store isn’t taking payments right now.', 'zestcart' ); ?></p>
					<?php endif; ?>
					<div class="zc-methods" role="radiogroup" aria-label="<?php esc_attr_e( 'Payment method', 'zestcart' ); ?>">
						<?php foreach ( $methods as $i => $gateway ) : ?>
							<label class="zc-method" <?php echo wp_interactivity_data_wp_context( array( 'id' => $gateway->id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> data-wp-class--is-selected="state.isMethodSelected">
								<input type="radio" name="payment_method" value="<?php echo esc_attr( $gateway->id() ); ?>" <?php checked( 0 === $i ); ?> data-wp-bind--checked="state.isMethodSelected" data-wp-on--change="actions.chooseMethod">
								<span class="zc-method__title"><?php echo esc_html( $gateway->title() ); ?></span>
								<span class="zc-method__desc"><?php echo esc_html( $gateway->description() ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="zc-field__error" data-wp-context='{"field":"payment_method"}' data-wp-text="state.fieldError"></p>
				</section>

				<?php if ( $this->has_custom_fields( 'additional' ) ) : ?>
					<section class="zc-section">
						<h2><?php esc_html_e( 'Additional information', 'zestcart' ); ?></h2>
						<?php $this->custom_fields( 'additional' ); ?>
					</section>
				<?php endif; ?>

				<?php if ( 'hidden' !== \ZestCart\Orders\CheckoutFields::mode( 'customer_note' ) ) : ?>
				<section class="zc-section">
					<label class="zc-label" for="zc-note"><?php esc_html_e( 'Order note (optional)', 'zestcart' ); ?></label>
					<textarea id="zc-note" name="customer_note" rows="2" class="zc-input" <?php echo wp_interactivity_data_wp_context( array( 'field' => 'customer_note' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> data-wp-bind--value="state.fieldValue" data-wp-on--input="actions.updateField"></textarea>
				</section>
				<?php endif; ?>

				<p class="zc-notice is-error" role="alert" data-wp-bind--hidden="!context.message" data-wp-text="context.message" hidden></p>
				<?php echo $this->order_limit_notice( $cart ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<button type="submit" class="wp-element-button zc-buy zc-place" data-wp-bind--disabled="state.placeDisabled" data-wp-bind--aria-busy="context.busy" <?php disabled( ! $methods || ! empty( $cart['order_limits'] ) ); ?>>
					<span data-wp-text="state.placeLabel"><?php /* translators: %s: order total. */ echo esc_html( sprintf( __( 'Place order · %s', 'zestcart' ), $cart['totals_text']['total'] ) ); ?></span>
				</button>
				<p class="zc-fineprint"><?php esc_html_e( 'Card and wallet payments open on the provider’s secure page.', 'zestcart' ); ?></p>
			</form>

			<aside class="zc-summary zc-checkout__summary" aria-label="<?php esc_attr_e( 'Order summary', 'zestcart' ); ?>">
				<h2><?php esc_html_e( 'Order summary', 'zestcart' ); ?></h2>
				<ul class="zc-mini-lines">
					<?php foreach ( $cart['items'] as $item ) : ?>
						<li>
							<span class="zc-mini-lines__media"><?php echo $item['image'] ? '<img src="' . esc_url( $item['image'] ) . '" alt="" width="56" height="56" loading="lazy">' : ''; ?><span class="zc-mini-lines__qty"><?php echo (int) $item['quantity']; ?></span></span>
							<span class="zc-mini-lines__name"><?php echo esc_html( $item['name'] ); ?><small><?php echo esc_html( $item['variant_label'] ); ?></small></span>
							<span><?php echo esc_html( $item['total_text'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php
				$offer = $cart['checkout_offer'] ?? null;
				if ( $offer ) :
					$offer_ctx = array(
						'offerId'    => $offer['id'],
						'offerBusy'  => false,
						'offerError' => '',
					);
					?>
					<div class="zc-offer" data-wp-context='<?php echo esc_attr( (string) wp_json_encode( $offer_ctx ) ); ?>'>
						<p class="zc-offer__headline"><?php echo esc_html( $offer['headline'] ); ?></p>
						<div class="zc-offer__card">
							<span class="zc-offer__thumb"><?php echo $offer['image'] ? '<img src="' . esc_url( $offer['image'] ) . '" alt="" width="56" height="56" loading="lazy">' : ''; ?></span>
							<span class="zc-offer__name"><?php echo esc_html( $offer['name'] ); ?>
								<small>
									<?php if ( $offer['discount'] > 0 ) : ?>
										<del><?php echo esc_html( Money::format( (int) $offer['regular_price'], $cart['currency'] ) ); ?></del>
									<?php endif; ?>
									<?php echo esc_html( Money::format( (int) $offer['unit_price'], $cart['currency'] ) ); ?>
								</small>
							</span>
							<button type="button" class="wp-element-button zc-offer__add" data-wp-on--click="actions.addOffer" data-wp-bind--disabled="context.offerBusy"><?php esc_html_e( 'Add to my order', 'zestcart' ); ?></button>
						</div>
						<p class="zc-field__error" role="alert" data-wp-text="context.offerError" data-wp-bind--hidden="!context.offerError" hidden></p>
					</div>
				<?php endif; ?>
				<?php echo $this->coupon_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php echo $this->summary_fields( 'checkout', $cart ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<dl class="zc-totals">
					<div><dt><?php esc_html_e( 'Subtotal', 'zestcart' ); ?></dt><dd data-wp-text="state.cart.totals_text.subtotal"></dd></div>
					<div data-wp-bind--hidden="!state.hasDiscount"><dt data-wp-text="state.discountLabel"><?php esc_html_e( 'Discount', 'zestcart' ); ?></dt><dd class="zc-totals__discount" data-wp-text="state.discountText"></dd></div>
					<?php if ( $cart['needs_shipping'] ) : ?>
						<div><dt><?php esc_html_e( 'Shipping', 'zestcart' ); ?></dt><dd data-wp-text="state.shippingText"></dd></div>
					<?php endif; ?>
					<template data-wp-each--tax="state.cart.tax_lines" data-wp-each-key="context.tax.label">
						<div><dt data-wp-text="context.tax.label"></dt><dd data-wp-text="context.tax.amount_text"></dd></div>
					</template>
					<div class="zc-totals__grand"><dt><?php esc_html_e( 'Total', 'zestcart' ); ?></dt><dd data-wp-text="state.cart.totals_text.total"></dd></div>
				</dl>
				<p class="zc-fineprint" data-wp-bind--hidden="!state.taxNote" data-wp-text="state.taxNote"></p>
				<p><a href="<?php echo esc_url( Pages::url( 'cart' ) ); ?>"><?php esc_html_e( '← Edit cart', 'zestcart' ); ?></a></p>
			</aside>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Pay for an order the team created (or retry a failed payment): summary + payment methods.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function render_pay( array $order ): string {
		if ( ! \ZestCart\Orders\CheckoutService::payable( $order ) ) {
			return $this->render_received( $order );
		}
		$this->state();
		$methods = array_values( $this->gateways->enabled( (string) $order['currency'] ) );
		$money   = static fn( int $v ): string => Money::format( $v, (string) $order['currency'] );
		$context = array(
			'key'     => $order['order_key'],
			'method'  => $methods ? $methods[0]->id() : '',
			'busy'    => false,
			// A gateway sends the shopper back here with zestcart_failed=1 (or zc_failed=1) when the payment didn't go through.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			'message' => '' !== \ZestCart\Support\QueryArg::get( 'failed' ) ? __( 'Your payment didn’t go through. Please try again or choose another way to pay.', 'zestcart' ) : '',
		);
		ob_start();
		?>
		<div <?php echo get_block_wrapper_attributes( array( 'class' => 'zc-checkout zc-pay' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> data-wp-interactive="zestcart" <?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<p class="zc-received__eyebrow"><?php /* translators: %s: order number. */ echo esc_html( sprintf( __( 'Order #%s', 'zestcart' ), $order['number'] ) ); ?></p>
			<h2 class="zc-received__title"><?php /* translators: %s: amount. */ echo esc_html( sprintf( __( 'Pay %s', 'zestcart' ), $money( (int) $order['total'] ) ) ); ?></h2>
			<div class="zc-checkout__layout">
				<form method="post" action="" class="zc-checkout__form" novalidate data-wp-on--submit="actions.payOrder">
					<noscript><p class="zc-notice is-error"><?php esc_html_e( 'Paying needs JavaScript, which secure card payments rely on. Turn it on in your browser to pay.', 'zestcart' ); ?></p></noscript>
					<section class="zc-section">
						<h2><?php esc_html_e( 'Payment', 'zestcart' ); ?></h2>
						<?php if ( ! $methods ) : ?>
							<p class="zc-notice is-error"><?php esc_html_e( 'This store isn’t taking payments right now.', 'zestcart' ); ?></p>
						<?php endif; ?>
						<div class="zc-methods" role="radiogroup" aria-label="<?php esc_attr_e( 'Payment method', 'zestcart' ); ?>">
							<?php foreach ( $methods as $i => $gateway ) : ?>
								<label class="zc-method" <?php echo wp_interactivity_data_wp_context( array( 'id' => $gateway->id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> data-wp-class--is-selected="state.isMethodSelected">
									<input type="radio" name="payment_method" value="<?php echo esc_attr( $gateway->id() ); ?>" <?php checked( 0 === $i ); ?> data-wp-bind--checked="state.isMethodSelected" data-wp-on--change="actions.chooseMethod">
									<span class="zc-method__title"><?php echo esc_html( $gateway->title() ); ?></span>
									<span class="zc-method__desc"><?php echo esc_html( $gateway->description() ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</section>
					<p class="zc-notice is-error" role="alert" data-wp-bind--hidden="!context.message" data-wp-text="context.message" hidden></p>
					<button type="submit" class="wp-element-button zc-buy zc-place" data-wp-bind--disabled="context.busy" <?php disabled( ! $methods ); ?>>
						<?php /* translators: %s: amount. */ echo esc_html( sprintf( __( 'Pay %s', 'zestcart' ), $money( (int) $order['total'] ) ) ); ?>
					</button>
				</form>
				<aside class="zc-summary zc-checkout__summary" aria-label="<?php esc_attr_e( 'Order summary', 'zestcart' ); ?>">
					<h2><?php esc_html_e( 'Order summary', 'zestcart' ); ?></h2>
					<ul class="zc-mini-lines">
						<?php foreach ( $order['items'] as $item ) : ?>
							<li>
								<span class="zc-mini-lines__media"><?php echo $item['image'] ? '<img src="' . esc_url( $item['image'] ) . '" alt="" width="56" height="56" loading="lazy">' : ''; ?><span class="zc-mini-lines__qty"><?php echo (int) $item['quantity']; ?></span></span>
								<span class="zc-mini-lines__name"><?php echo esc_html( $item['name'] ); ?><small><?php echo esc_html( $item['variant_label'] ); ?></small></span>
								<span><?php echo esc_html( $money( (int) $item['subtotal'] ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
					<dl class="zc-totals">
						<div><dt><?php esc_html_e( 'Subtotal', 'zestcart' ); ?></dt><dd><?php echo esc_html( $money( (int) $order['subtotal'] ) ); ?></dd></div>
						<?php if ( (int) $order['discount_total'] > 0 ) : ?>
							<div><dt><?php esc_html_e( 'Discount', 'zestcart' ); ?></dt><dd class="zc-totals__discount">−<?php echo esc_html( $money( (int) $order['discount_total'] ) ); ?></dd></div>
						<?php endif; ?>
						<?php if ( $order['shipping'] ) : ?>
							<div><dt><?php echo esc_html( '' !== $order['shipping_method'] ? $order['shipping_method'] : __( 'Shipping', 'zestcart' ) ); ?></dt><dd><?php echo esc_html( $order['shipping_total'] ? $money( (int) $order['shipping_total'] ) : __( 'Free', 'zestcart' ) ); ?></dd></div>
						<?php endif; ?>
						<?php foreach ( $order['tax_lines'] as $t ) : ?>
							<div><dt><?php echo esc_html( sprintf( '%s (%s%%)', $t['name'], rtrim( rtrim( number_format( (float) $t['rate'], 4, '.', '' ), '0' ), '.' ) ) ); ?></dt><dd><?php echo esc_html( $money( (int) $t['amount'] ) ); ?></dd></div>
						<?php endforeach; ?>
						<div class="zc-totals__grand"><dt><?php esc_html_e( 'Total', 'zestcart' ); ?></dt><dd><?php echo esc_html( $money( (int) $order['total'] ) ); ?></dd></div>
					</dl>
				</aside>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Order confirmation.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function render_received( array $order ): string {
		$this->state();
		$money = static fn( int $v ): string => Money::format( $v, (string) $order['currency'] );
		$title = array(
			'pending' => __( 'We’re confirming your payment', 'zestcart' ),
			'failed'  => __( 'Your payment didn’t go through', 'zestcart' ),
		)[ $order['status'] ] ?? __( 'Thank you! Your order is confirmed.', 'zestcart' );

		ob_start();
		?>
		<div <?php echo get_block_wrapper_attributes( array( 'class' => 'zc-received' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<p class="zc-received__eyebrow">
				<?php /* translators: %s: order number. */ echo esc_html( sprintf( __( 'Order #%s', 'zestcart' ), $order['number'] ) ); ?> ·
				<?php echo esc_html( OrderStatus::labels()[ $order['status'] ] ?? $order['status'] ); ?>
			</p>
			<h2 class="zc-received__title"><?php echo esc_html( $title ); ?></h2>
			<p>
				<?php
				echo 'failed' === $order['status']
					? esc_html__( 'You haven’t been charged. Your cart is still saved, so you can try again.', 'zestcart' )
					/* translators: %s: email address. */
					: esc_html( sprintf( __( 'We’ll send updates to %s.', 'zestcart' ), $order['email'] ) );
				?>
			</p>
			<?php if ( \ZestCart\Orders\CheckoutService::payable( $order ) && 'admin' === $order['created_via'] ) : ?>
				<p><a class="wp-element-button" href="<?php echo esc_url( PaymentReturn::pay_url( $order ) ); ?>"><?php esc_html_e( 'Pay for this order', 'zestcart' ); ?></a></p>
			<?php endif; ?>
			<?php if ( '' !== $order['payment_instructions'] && in_array( $order['status'], array( 'on-hold', 'processing', 'pending' ), true ) ) : ?>
				<div class="zc-instructions"><h3><?php esc_html_e( 'How to pay', 'zestcart' ); ?></h3><p><?php echo nl2br( esc_html( $order['payment_instructions'] ) ); ?></p></div>
			<?php endif; ?>
			<?php $order_shipments = zestcart()->shipments->for_order( (int) $order['id'] ); ?>
			<?php if ( $order_shipments ) : ?>
				<div class="zc-instructions zc-tracking"><h3><?php esc_html_e( 'Tracking', 'zestcart' ); ?></h3>
					<?php foreach ( $order_shipments as $shipment_row ) : ?>
						<p>
							<?php /* translators: 1: carrier, 2: tracking number. */ echo esc_html( sprintf( __( '%1$s · %2$s', 'zestcart' ), $shipment_row['carrier_name'], $shipment_row['number'] ) ); ?>
							<?php if ( '' !== $shipment_row['url'] ) : ?>
								· <a href="<?php echo esc_url( $shipment_row['url'] ); ?>" target="_blank" rel="noopener nofollow"><?php esc_html_e( 'Track your parcel', 'zestcart' ); ?></a>
							<?php endif; ?>
						</p>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<?php $invoice_doc = zestcart()->invoices->invoice( (int) $order['id'] ); ?>
			<?php if ( $invoice_doc ) : ?>
				<p><a class="zc-linkish" href="<?php echo esc_url( \ZestCart\Documents\Invoices::customer_url( $order ) ); ?>" rel="nofollow">
					<?php /* translators: %s: invoice number. */ echo esc_html( sprintf( __( 'Download invoice %s (PDF)', 'zestcart' ), $invoice_doc['number'] ) ); ?>
				</a></p>
			<?php endif; ?>
			<?php echo $this->downloads_list( zestcart()->downloads->for_order( (int) $order['id'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php
			/**
			 * HTML add-ons show on the order confirmation, after the downloads: licence keys,
			 * booking details, next steps. The page opens with the order's secret key, so it may
			 * show what the order bought. Return escaped HTML.
			 *
			 * @param string $html  HTML so far.
			 * @param array  $order The order.
			 */
			echo \ZestCart\Support\Html::kses( (string) apply_filters( 'zestcart_order_received_content', '', $order ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- add-on HTML, through wp_kses().
			?>
			<?php if ( ! empty( $order['fields'] ) ) : ?>
				<dl class="zc-details">
					<?php foreach ( $order['fields'] as $f ) : ?>
						<div><dt><?php echo esc_html( $f['label'] ); ?></dt><dd><?php echo nl2br( esc_html( $f['value'] ) ); ?></dd></div>
					<?php endforeach; ?>
				</dl>
			<?php endif; ?>
			<div class="zc-received__grid">
				<section class="zc-summary">
					<h3><?php esc_html_e( 'Items', 'zestcart' ); ?></h3>
					<ul class="zc-mini-lines">
						<?php foreach ( $order['items'] as $item ) : ?>
							<li>
								<span class="zc-mini-lines__media"><?php echo $item['image'] ? '<img src="' . esc_url( $item['image'] ) . '" alt="" width="56" height="56" loading="lazy">' : ''; ?><span class="zc-mini-lines__qty"><?php echo (int) $item['quantity']; ?></span></span>
								<span class="zc-mini-lines__name"><?php echo esc_html( $item['name'] ); ?><small><?php echo esc_html( $item['variant_label'] ); ?></small></span>
								<span><?php echo esc_html( $money( (int) $item['subtotal'] ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
					<dl class="zc-totals">
						<div><dt><?php esc_html_e( 'Subtotal', 'zestcart' ); ?></dt><dd><?php echo esc_html( $money( (int) $order['subtotal'] ) ); ?></dd></div>
						<?php if ( (int) $order['discount_total'] > 0 ) : ?>
							<div><dt><?php /* translators: %s: coupon codes. */ echo esc_html( \ZestCart\Orders\OrderRepository::discount_names( $order ) ? sprintf( __( 'Discount (%s)', 'zestcart' ), implode( ', ', \ZestCart\Orders\OrderRepository::discount_names( $order ) ) ) : __( 'Discount', 'zestcart' ) ); ?></dt><dd class="zc-totals__discount">−<?php echo esc_html( $money( (int) $order['discount_total'] ) ); ?></dd></div>
						<?php endif; ?>
						<?php if ( $order['shipping'] ) : ?>
							<div><dt><?php echo esc_html( '' !== $order['shipping_method'] ? $order['shipping_method'] : __( 'Shipping', 'zestcart' ) ); ?></dt><dd><?php echo esc_html( $order['shipping_total'] ? $money( (int) $order['shipping_total'] ) : __( 'Free', 'zestcart' ) ); ?></dd></div>
						<?php endif; ?>
						<?php foreach ( $order['tax_lines'] as $t ) : ?>
							<div><dt><?php echo esc_html( sprintf( '%s (%s%%)', $t['name'], rtrim( rtrim( number_format( (float) $t['rate'], 4, '.', '' ), '0' ), '.' ) ) ); ?></dt><dd><?php echo esc_html( $money( (int) $t['amount'] ) ); ?></dd></div>
						<?php endforeach; ?>
						<div class="zc-totals__grand"><dt><?php esc_html_e( 'Total', 'zestcart' ); ?></dt><dd><?php echo esc_html( $money( (int) $order['total'] ) ); ?></dd></div>
					</dl>
				</section>
				<?php $pickup = $order['shipping'] ? zestcart()->shipping->pickup_for( $order ) : null; ?>
				<?php if ( null !== $pickup ) : ?>
					<section class="zc-summary">
						<h3><?php echo esc_html( '' !== $pickup ? __( 'Collect from', 'zestcart' ) : __( 'Pickup', 'zestcart' ) ); ?></h3>
						<p><?php echo '' !== $pickup ? nl2br( esc_html( $pickup ) ) : esc_html__( 'You collect this order.', 'zestcart' ); ?></p>
					</section>
				<?php elseif ( $order['shipping'] ) : ?>
					<section class="zc-summary">
						<h3><?php esc_html_e( 'Delivering to', 'zestcart' ); ?></h3>
						<address>
							<?php
							$a = $order['shipping'];
							echo esc_html( trim( $a['first_name'] . ' ' . $a['last_name'] ) ) . '<br>';
							foreach ( array( $a['company'], $a['line1'], $a['line2'], trim( $a['city'] . ', ' . $a['state'] . ' ' . $a['postcode'], ', ' ), Countries::all()[ $a['country'] ] ?? $a['country'] ) as $line ) {
								if ( '' !== trim( (string) $line ) ) {
									echo esc_html( $line ) . '<br>';
								}
							}
							?>
						</address>
					</section>
				<?php endif; ?>
			</div>
			<p><a class="wp-element-button" href="<?php echo esc_url( Pages::url( 'shop' ) ); ?>"><?php esc_html_e( 'Continue shopping', 'zestcart' ); ?></a></p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Prints one form field.
	 *
	 * @param string $name         Input name (dotted path, matches API error keys).
	 * @param string $label        Label.
	 * @param string $type         Input type.
	 * @param string $autocomplete Autocomplete token.
	 * @param string $value        Prefilled value.
	 * @param bool   $required     Required.
	 */
	private function field( string $name, string $label, string $type, string $autocomplete, string $value = '', bool $required = true ): void {
		$id    = 'zc-' . str_replace( '.', '-', $name );
		$value = (string) ( $this->checkout_values[ $name ] ?? $value );
		printf(
			'<p class="zc-field" %1$s data-wp-class--has-error="state.hasFieldError"><label class="zc-label" for="%2$s">%3$s%4$s</label><input class="zc-input" id="%2$s" name="%5$s" type="%6$s" autocomplete="%7$s" value="%8$s" %9$s data-wp-bind--value="state.fieldValue" data-wp-bind--aria-invalid="state.hasFieldError" data-wp-on--input="actions.updateField"%10$s><span class="zc-field__error" data-wp-text="state.fieldError"></span></p>',
			wp_interactivity_data_wp_context( array( 'field' => $name ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_attr( $id ),
			esc_html( $label ),
			$required ? '' : ' <span class="zc-optional">' . esc_html__( '(optional)', 'zestcart' ) . '</span>',
			esc_attr( $name ),
			esc_attr( $type ),
			esc_attr( $autocomplete ),
			esc_attr( $value ),
			$required ? 'required' : '',
			preg_match( '/^(billing|shipping)\.(state|postcode|city)$/', $name ) ? ' data-wp-on--change="actions.addressChanged"' : ''
		);
	}

	/**
	 * Prints an address block.
	 *
	 * @param string                $prefix         billing or shipping.
	 * @param array<string, string> $values         Prefill.
	 * @param string                $default_country Default country code.
	 * @param bool                  $full           Street address needed (physical goods).
	 */
	private function address_fields( string $prefix, array $values, string $default_country, bool $full ): void {
		$section = 'shipping' === $prefix ? 'shipping ' : '';
		echo '<div class="zc-row2">';
		$this->field( "$prefix.first_name", __( 'First name', 'zestcart' ), 'text', $section . 'given-name', $values['first_name'] ?? '' );
		$this->field( "$prefix.last_name", __( 'Last name', 'zestcart' ), 'text', $section . 'family-name', $values['last_name'] ?? '' );
		echo '</div>';
		$modes = \ZestCart\Orders\CheckoutFields::get()['core'];
		if ( $full ) {
			if ( 'hidden' !== $modes['company'] ) {
				$this->field( "$prefix.company", __( 'Company', 'zestcart' ), 'text', $section . 'organization', $values['company'] ?? '', 'required' === $modes['company'] );
			}
			$this->field( "$prefix.line1", __( 'Address', 'zestcart' ), 'text', $section . 'address-line1', $values['line1'] ?? '' );
			if ( 'hidden' !== $modes['line2'] ) {
				$this->field( "$prefix.line2", __( 'Apartment, suite, etc.', 'zestcart' ), 'text', $section . 'address-line2', $values['line2'] ?? '', 'required' === $modes['line2'] );
			}
			$with_state = 'hidden' !== $modes['state'];
			echo '<div class="' . ( $with_state ? 'zc-row3' : 'zc-row2' ) . '">';
			$this->field( "$prefix.city", __( 'City', 'zestcart' ), 'text', $section . 'address-level2', $values['city'] ?? '' );
			if ( $with_state ) {
				$this->field( "$prefix.state", __( 'State / region', 'zestcart' ), 'text', $section . 'address-level1', $values['state'] ?? '', 'required' === $modes['state'] );
			}
			$this->field( "$prefix.postcode", __( 'PIN / postcode', 'zestcart' ), 'text', $section . 'postal-code', $values['postcode'] ?? '' );
			echo '</div>';
		}

		$country = $this->checkout_values[ "$prefix.country" ] ?? ( $values['country'] ?? $default_country );
		$name    = "$prefix.country";
		$id      = 'zc-' . $prefix . '-country';
		echo '<p class="zc-field" ' . wp_interactivity_data_wp_context( array( 'field' => $name ) ) . ' data-wp-class--has-error="state.hasFieldError">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<label class="zc-label" for="' . esc_attr( $id ) . '">' . esc_html__( 'Country / region', 'zestcart' ) . '</label>';
		echo '<select class="zc-input" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" autocomplete="' . esc_attr( $section . 'country' ) . '" required data-wp-bind--value="state.fieldValue" data-wp-bind--aria-invalid="state.hasFieldError" data-wp-on--change="actions.updateField">';
		echo '<option value="">' . esc_html__( 'Choose…', 'zestcart' ) . '</option>';
		foreach ( Countries::all() as $code => $label ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $country, $code, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><span class="zc-field__error" data-wp-text="state.fieldError"></span></p>';

		if ( str_ends_with( $prefix, 'billing' ) && 'hidden' !== $modes['phone'] ) {
			$this->field( "$prefix.phone", __( 'Phone', 'zestcart' ), 'tel', 'tel', $values['phone'] ?? '', 'required' === $modes['phone'] );
		}
	}

	/**
	 * Saved details for a logged-in customer.
	 *
	 * @return array{email?: string, billing?: array<string, string>}
	 */
	private function prefill(): array {
		if ( ! is_user_logged_in() ) {
			return array();
		}
		$user = wp_get_current_user();
		// read_customer() withholds a guest record's address until the email is confirmed, so a
		// new account cannot be pre-filled with someone else's details.
		$customer = zestcart()->accounts->read_customer( $user );
		$billing  = array_filter( (array) $customer['billing'] );
		return array(
			'email'   => $user->user_email,
			'billing' => $billing ? $customer['billing'] : array(
				'first_name' => $user->first_name,
				'last_name'  => $user->last_name,
			),
		);
	}

	/**
	 * Whether a checkout section has custom fields.
	 *
	 * @param string $section contact, address or additional.
	 */
	private function has_custom_fields( string $section ): bool {
		return (bool) array_filter( \ZestCart\Orders\CheckoutFields::get()['custom'], static fn( $f ) => $f['section'] === $section );
	}

	/**
	 * Prints the store's custom checkout fields for one section.
	 *
	 * @param string $section contact, address or additional.
	 */
	private function custom_fields( string $section ): void {
		foreach ( \ZestCart\Orders\CheckoutFields::get()['custom'] as $f ) {
			if ( $f['section'] !== $section ) {
				continue;
			}
			$name = 'fields.' . $f['key'];
			$id   = 'zc-f-' . $f['key'];
			$ctx  = wp_interactivity_data_wp_context( array( 'field' => $name ) );
			$help = '' !== $f['help'] ? '<span class="zc-help">' . esc_html( $f['help'] ) . '</span>' : '';
			$opt  = $f['required'] ? '' : ' <span class="zc-optional">' . esc_html__( '(optional)', 'zestcart' ) . '</span>';
			if ( 'text' === $f['type'] ) {
				$this->field( $name, $f['label'], 'text', 'off', '', (bool) $f['required'] );
				if ( '' !== $f['help'] ) {
					echo $help; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				continue;
			}
			echo '<div class="zc-field" ' . $ctx . ' data-wp-class--has-error="state.hasFieldError">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( 'checkbox' === $f['type'] ) {
				echo '<label class="zc-check"><input type="checkbox" id="' . esc_attr( $id ) . '" data-wp-bind--checked="state.fieldValue" data-wp-bind--aria-invalid="state.hasFieldError" data-wp-on--change="actions.toggleField"' . ( $f['required'] ? ' required' : '' ) . '> ' . esc_html( $f['label'] ) . '</label>';
			} else {
				echo '<label class="zc-label" for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] ) . $opt . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( 'textarea' === $f['type'] ) {
					echo '<textarea class="zc-input" id="' . esc_attr( $id ) . '" rows="3" data-wp-bind--value="state.fieldValue" data-wp-bind--aria-invalid="state.hasFieldError" data-wp-on--input="actions.updateField"' . ( $f['required'] ? ' required' : '' ) . '></textarea>';
				} else {
					echo '<select class="zc-input" id="' . esc_attr( $id ) . '" data-wp-bind--value="state.fieldValue" data-wp-bind--aria-invalid="state.hasFieldError" data-wp-on--change="actions.updateField"' . ( $f['required'] ? ' required' : '' ) . '><option value="">' . esc_html__( 'Choose…', 'zestcart' ) . '</option>';
					foreach ( $f['options'] as $o ) {
						echo '<option value="' . esc_attr( $o ) . '">' . esc_html( $o ) . '</option>';
					}
					echo '</select>';
				}
			}
			echo $help . '<span class="zc-field__error" data-wp-text="state.fieldError"></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Under the email at checkout: what happens to it if they leave (or a tick box, when the store asks first).
	 */
	private function cart_reminder_notice(): void {
		$s = \ZestCart\Cart\AbandonedCarts::settings();
		if ( ! $s['enabled'] ) {
			return;
		}
		if ( $s['require_consent'] ) {
			echo '<div ' . wp_interactivity_data_wp_context( array( 'field' => 'cart_reminder_consent' ) ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<label class="zc-check"><input type="checkbox" data-wp-bind--checked="state.fieldValue" data-wp-on--change="actions.consentReminders"> ' . esc_html__( 'Email me a reminder if I don’t finish my order', 'zestcart' ) . '</label></div>';
			return;
		}
		echo '<p class="zc-help zc-help--tight">' . esc_html__( 'If you leave before ordering, we may email you a link back to your cart. You can opt out from that email.', 'zestcart' ) . '</p>';
	}

	/**
	 * "Email me news and offers", when the store asks (never ticked for the shopper). A
	 * customer who already agreed isn't asked again.
	 */
	private function marketing_checkbox(): void {
		if ( ! zestcart()->settings->get( 'marketing_opt_in' ) ) {
			return;
		}
		$user = wp_get_current_user();
		if ( $user->exists() && zestcart()->customers->marketing( $user->user_email ) ) {
			return;
		}
		echo '<div class="zc-marketing" ' . wp_interactivity_data_wp_context( array( 'field' => 'marketing_opt_in' ) ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<label class="zc-check"><input type="checkbox" name="marketing_opt_in" data-wp-bind--checked="state.fieldValue" data-wp-on--change="actions.toggleField"> ' . esc_html( \ZestCart\Customers\CustomerRepository::marketing_label() ) . '</label></div>';
	}

	/**
	 * Under the email at checkout: log-in link, or "create an account" with a password.
	 */
	private function checkout_account(): void {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			printf(
				'<p class="zc-muted-text">%s</p>',
				esc_html(
					/* translators: %s: name. */
					sprintf( __( 'Logged in as %s. This order will be saved to your account.', 'zestcart' ), $user->display_name )
				)
			);
			return;
		}
		$login = add_query_arg( 'redirect', 'checkout', Pages::url( 'account' ) );
		printf(
			'<p class="zc-muted-text">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html__( 'Have an account?', 'zestcart' ),
			esc_url( $login ),
			esc_html__( 'Log in', 'zestcart' )
		);
		if ( ! zestcart()->settings->get( 'account_registration' ) ) {
			return;
		}
		$required = ! zestcart()->settings->get( 'guest_checkout' );
		echo '<div class="zc-create-account" ' . wp_interactivity_data_wp_context( array( 'field' => 'create_account' ) ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		printf(
			'<label class="zc-check"><input type="checkbox" name="create_account" data-wp-bind--checked="state.fieldValue" data-wp-on--change="actions.toggleField"%1$s%2$s> %3$s</label>',
			$required ? ' checked disabled' : '',
			'',
			esc_html( $required ? __( 'An account is needed to order from this store. Choose a password:', 'zestcart' ) : __( 'Create an account to track orders and check out faster', 'zestcart' ) )
		);
		echo '<p class="zc-field__error" data-wp-text="state.fieldError"></p>';
		echo '<div data-wp-bind--hidden="!state.fieldValue"' . ( $required ? '' : ' hidden' ) . '>';
		$this->field( 'account_password', __( 'Password (at least 8 characters)', 'zestcart' ), 'password', 'new-password', '', true );
		echo '</div></div>';
	}

	// ---- My account ----

	/**
	 * My account: log in / create account, or the shopper's orders, addresses and details.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_account( array $attributes ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		Storefront::do_not_cache();
		$this->state();
		$wrapper = get_block_wrapper_attributes( array( 'class' => 'zc-account' ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$redirect = isset( $_GET['redirect'] ) && 'checkout' === $_GET['redirect'] ? Pages::url( 'checkout' ) : '';
		$section  = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ( isset( $_GET['subscription'] ) ? 'subscriptions' : 'orders' );
		$reset    = isset( $_GET['reset'] ) && 'sent' === $_GET['reset'];
		// phpcs:enable

		ob_start();
		echo '<div ' . $wrapper . ' data-wp-interactive="zestcart">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( ! is_user_logged_in() ) {
			$this->account_forms( $redirect, $reset );
		} else {
			$this->account_area( '' !== $section ? $section : 'orders' );
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/**
	 * Signed-out My account: one card that shows log in, create account or reset password.
	 * Each view has its own address (?view=register, ?view=lost), so it works without JavaScript;
	 * store.js switches between them in place.
	 *
	 * @param string $redirect Where to go after signing in ('' = reload).
	 * @param bool   $reset    Show "reset email sent".
	 */
	private function account_forms( string $redirect, bool $reset ): void {
		$register = (bool) zestcart()->settings->get( 'account_registration' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'login';
		$view  = in_array( $view, $register ? array( 'login', 'register', 'lost' ) : array( 'login', 'lost' ), true ) ? $view : 'login';
		$base  = remove_query_arg( array( 'view', 'reset' ) );
		$state = wp_interactivity_state( self::NS );
		wp_interactivity_state(
			self::NS,
			array(
				'authView'  => $view,
				'authShown' => static function (): bool {
					$c = wp_interactivity_get_context();
					$s = wp_interactivity_state( 'zestcart' );
					return isset( $c['panel'] ) && ( $s['authView'] ?? 'login' ) === $c['panel'];
				},
				'i18n'      => array_merge(
					(array) ( $state['i18n'] ?? array() ),
					array(
						'showPassword' => __( 'Show password', 'zestcart' ),
						'hidePassword' => __( 'Hide password', 'zestcart' ),
					)
				),
			)
		);
		$switch = static function ( string $to, string $label ) use ( $base ): string {
			return sprintf(
				'<a href="%1$s" %2$s data-wp-on--click="actions.authView">%3$s</a>',
				esc_url( 'login' === $to ? $base : add_query_arg( 'view', $to, $base ) ),
				wp_interactivity_data_wp_context( array( 'panel' => $to ) ),
				esc_html( $label )
			);
		};
		$panel  = static function ( string $name ) use ( $view ): string {
			return '<div class="zc-auth__panel" ' . wp_interactivity_data_wp_context( array( 'panel' => $name ) ) . ' data-wp-bind--hidden="!state.authShown"' . ( $name === $view ? '' : ' hidden' ) . '>';
		};
		$head   = static function ( string $title, string $lead ): void {
			echo '<h2 class="zc-auth__title">' . esc_html( $title ) . '</h2><p class="zc-auth__lead">' . esc_html( $lead ) . '</p>';
		};
		$form   = function ( array $ctx ) use ( $redirect ): void {
			$this->account_form_open( $ctx, 'zc-auth__form', $redirect );
		};
		$ctx    = static fn( string $endpoint, string $prefix, array $values, array $extra = array() ): array => array_merge(
			array(
				'endpoint' => $endpoint,
				'method'   => 'POST',
				'prefix'   => $prefix,
				'redirect' => $redirect,
				'values'   => $values,
				'errors'   => (object) array(),
				'message'  => '',
				'busy'     => false,
			),
			$extra
		);

		echo '<div class="zc-auth"><div class="zc-auth__card">';

		// Log in.
		echo $panel( 'login' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $reset ) {
			echo '<p class="zc-notice zc-auth__notice">' . esc_html__( 'Check your email for a link to choose a new password.', 'zestcart' ) . '</p>';
		}
		$head( __( 'Welcome back', 'zestcart' ), '' !== $redirect ? __( 'Log in to check out with your saved details.', 'zestcart' ) : __( 'Log in to see your orders and check out faster.', 'zestcart' ) );
		$form(
			$ctx(
				'account/login',
				'login',
				array(
					'login.login'    => '',
					'login.password' => '',
					'login.remember' => true,
				)
			)
		);
		$this->field( 'login.login', __( 'Email', 'zestcart' ), 'email', 'username' );
		$this->password_field( 'login.password', __( 'Password', 'zestcart' ), 'current-password', $switch( 'lost', __( 'Forgot password?', 'zestcart' ) ) );
		echo '<label class="zc-check zc-auth__remember" ' . wp_interactivity_data_wp_context( array( 'field' => 'login.remember' ) ) . '><input type="checkbox" name="login.remember" value="1" checked data-wp-bind--checked="state.fieldValue" data-wp-on--change="actions.toggleField"> ' . esc_html__( 'Keep me logged in', 'zestcart' ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->account_submit( __( 'Log in', 'zestcart' ) );
		echo '</form>';
		if ( $register ) {
			/* translators: %s: "Create an account" link. */
			echo '<p class="zc-auth__switch">' . sprintf( esc_html__( 'New here? %s', 'zestcart' ), $switch( 'register', __( 'Create an account', 'zestcart' ) ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</div>';

		// Create account.
		if ( $register ) {
			echo $panel( 'register' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$head( __( 'Create your account', 'zestcart' ), __( 'Track your orders, save your addresses and check out faster.', 'zestcart' ) );
			$form(
				$ctx(
					'account/register',
					'reg',
					array(
						'reg.first_name' => '',
						'reg.last_name'  => '',
						'reg.email'      => '',
						'reg.password'   => '',
					)
				)
			);
			echo '<div class="zc-row2">';
			$this->field( 'reg.first_name', __( 'First name', 'zestcart' ), 'text', 'given-name' );
			$this->field( 'reg.last_name', __( 'Last name', 'zestcart' ), 'text', 'family-name', '', false );
			echo '</div>';
			$this->field( 'reg.email', __( 'Email', 'zestcart' ), 'email', 'email' );
			$this->password_field( 'reg.password', __( 'Password', 'zestcart' ), 'new-password', '', __( 'At least 8 characters.', 'zestcart' ) );
			$this->account_submit( __( 'Create account', 'zestcart' ) );
			echo '</form>';
			/* translators: %s: "Log in" link. */
			echo '<p class="zc-auth__switch">' . sprintf( esc_html__( 'Already have an account? %s', 'zestcart' ), $switch( 'login', __( 'Log in', 'zestcart' ) ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</div>';
		}

		// Reset password.
		echo $panel( 'lost' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$head( __( 'Reset your password', 'zestcart' ), __( 'Enter the email you shop with and we’ll send you a link to choose a new password.', 'zestcart' ) );
		$form(
			$ctx(
				'account/lost-password',
				'lost',
				array( 'lost.email' => '' ),
				array( 'successText' => __( 'If that email has an account, a reset link is on its way. Check your inbox.', 'zestcart' ) )
			)
		);
		$this->field( 'lost.email', __( 'Email', 'zestcart' ), 'email', 'email' );
		$this->account_submit( __( 'Send reset link', 'zestcart' ) );
		echo '</form>';
		echo '<p class="zc-auth__switch">' . $switch( 'login', __( 'Back to log in', 'zestcart' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';

		echo '</div></div>';
	}

	/**
	 * A password input with a show/hide button, an optional link beside the label and a hint.
	 *
	 * @param string $name         Field name.
	 * @param string $label        Label.
	 * @param string $autocomplete current-password or new-password.
	 * @param string $aside        HTML beside the label (e.g. "Forgot password?").
	 * @param string $hint         Help text under the input.
	 */
	private function password_field( string $name, string $label, string $autocomplete, string $aside = '', string $hint = '' ): void {
		$id  = 'zc-' . str_replace( '.', '-', $name );
		$eye = '<svg class="zc-password__show" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>'
			. '<svg class="zc-password__hide" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-2.4 3.3M6.6 6.6C3.7 8.4 2 12 2 12s3.5 7 10 7a9.7 9.7 0 0 0 5.4-1.6M9.9 9.9a3 3 0 0 0 4.2 4.2M3 3l18 18"/></svg>';
		printf(
			'<p class="zc-field" %1$s data-wp-class--has-error="state.hasFieldError"><span class="zc-auth__label-row"><label class="zc-label" for="%2$s">%3$s</label>%4$s</span><span class="zc-password"><input class="zc-input" id="%2$s" name="%5$s" type="password" autocomplete="%6$s" value="" required%7$s data-wp-bind--value="state.fieldValue" data-wp-bind--aria-invalid="state.hasFieldError" data-wp-on--input="actions.updateField"><button type="button" class="zc-password__toggle" aria-label="%8$s" aria-pressed="false" aria-controls="%2$s" data-wp-on--click="actions.togglePassword">%9$s</button></span>%10$s<span class="zc-field__error" data-wp-text="state.fieldError"></span></p>',
			wp_interactivity_data_wp_context( array( 'field' => $name ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_attr( $id ),
			esc_html( $label ),
			$aside, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			esc_attr( $name ),
			esc_attr( $autocomplete ),
			'' !== $hint ? ' aria-describedby="' . esc_attr( $id ) . '-hint"' : '',
			esc_attr__( 'Show password', 'zestcart' ),
			$eye, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
			'' !== $hint ? '<span class="zc-field__hint" id="' . esc_attr( $id ) . '-hint">' . esc_html( $hint ) . '</span>' : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	/**
	 * Signed-in area: navigation + one section.
	 *
	 * @param string $section orders, addresses or details.
	 */
	private function account_area( string $section ): void {
		$user     = wp_get_current_user();
		$base     = Pages::url( 'account' );
		$nav      = array(
			'orders'    => __( 'Orders', 'zestcart' ),
			'addresses' => __( 'Addresses', 'zestcart' ),
			'details'   => __( 'Account details', 'zestcart' ),
		);
		$customer = zestcart()->accounts->read_customer( $user );
		$claimed  = ! empty( $customer['claimed'] );
		// Downloads and subscriptions are only looked up once the account's email is confirmed.
		$downloads = $claimed ? zestcart()->downloads->for_customer( (int) $customer['id'] ) : array();
		if ( $downloads ) {
			$nav = array_slice( $nav, 0, 1, true ) + array( 'downloads' => __( 'Downloads', 'zestcart' ) ) + array_slice( $nav, 1, null, true );
		}
		$subscriptions = $claimed ? zestcart()->subscriptions->list(
			array(
				'customer_id' => (int) $customer['id'],
				'per_page'    => 100,
			)
		)['items'] : array();
		if ( $subscriptions ) {
			$nav = array_slice( $nav, 0, 1, true ) + array( 'subscriptions' => __( 'Subscriptions', 'zestcart' ) ) + array_slice( $nav, 1, null, true );
		}

		/**
		 * Sections add-ons add to My Account, shown after the built-in ones that come before
		 * Addresses. Each: key => { label: string, render: callable( WP_User $user, array $customer ): string }.
		 * The render callback returns the section's HTML and must escape what it prints.
		 *
		 * @param array    $sections Sections by key (lowercase letters, numbers and dashes).
		 * @param \WP_User $user     Signed-in user.
		 * @param array    $customer Customer record.
		 */
		$sections = (array) apply_filters( 'zestcart_account_sections', array(), $user, $customer );
		$extra    = array();
		foreach ( $sections as $key => $def ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key && ! isset( $nav[ $key ] ) && is_array( $def ) && isset( $def['label'], $def['render'] ) && is_callable( $def['render'] ) ) {
				$extra[ $key ] = $def;
			}
		}
		if ( $extra ) {
			$at  = (int) array_search( 'addresses', array_keys( $nav ), true );
			$nav = array_slice( $nav, 0, $at, true ) + array_map( static fn( $d ) => (string) $d['label'], $extra ) + array_slice( $nav, $at, null, true );
		}
		// Unknown sections (a removed add-on, a typo) show Orders.
		if ( ! isset( $extra[ $section ] ) && ! in_array( $section, array( 'orders', 'subscriptions', 'downloads', 'addresses', 'details' ), true ) ) {
			$section = 'orders';
		}
		echo '<div class="zc-account__head"><h2>';
		/* translators: %s: first name or display name. */
		echo esc_html( sprintf( __( 'Hi, %s', 'zestcart' ), '' !== $user->first_name ? $user->first_name : $user->display_name ) );
		echo '</h2><a class="zc-linkish" href="' . esc_url( wp_logout_url( $base ) ) . '" data-wp-on--click="actions.logout">' . esc_html__( 'Log out', 'zestcart' ) . '</a></div>';
		echo '<nav class="zc-account__nav" aria-label="' . esc_attr__( 'Account', 'zestcart' ) . '">';
		foreach ( $nav as $key => $label ) {
			$url = 'orders' === $key ? $base : add_query_arg( 'section', $key, $base );
			printf( '<a href="%1$s"%2$s>%3$s</a>', esc_url( $url ), $key === $section ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		echo '</nav><div class="zc-account__body">';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only feedback on a redirect.
		$email_change = isset( $_GET['email_change'] ) ? sanitize_key( wp_unslash( (string) $_GET['email_change'] ) ) : '';
		$changes      = array(
			'done'    => __( 'Your email address is changed.', 'zestcart' ),
			'invalid' => __( 'That link is not valid any more. Change your email again in Account details to get a new one.', 'zestcart' ),
			'taken'   => __( 'That email address is already used, so your email was not changed.', 'zestcart' ),
		);
		if ( isset( $changes[ $email_change ] ) ) {
			echo '<p class="zc-claim__state">' . esc_html( $changes[ $email_change ] ) . '</p>';
		}
		if ( ! $claimed ) {
			echo $this->claim_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		}
		if ( isset( $extra[ $section ] ) ) {
			echo \ZestCart\Support\Html::kses( (string) call_user_func( $extra[ $section ]['render'], $user, $customer ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- add-on HTML, through wp_kses().
		} elseif ( 'subscriptions' === $section ) {
			$this->account_subscriptions( $subscriptions );
		} elseif ( 'downloads' === $section ) {
			echo $downloads ? $this->downloads_list( $downloads, true ) : '<p class="zc-muted-text">' . esc_html__( 'No downloads yet.', 'zestcart' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} elseif ( 'addresses' === $section ) {
			$this->account_addresses( $user );
		} elseif ( 'details' === $section ) {
			$this->account_details( $user );
		} else {
			$this->account_orders( $user );
		}
		echo '</div>';
	}

	/**
	 * Explains that the account's email is not confirmed yet, with a button to send the link.
	 *
	 * Shown above every section while the address is unconfirmed, because until then the account
	 * deliberately shows no order, subscription or download history.
	 */
	private function claim_notice(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only feedback on a redirect.
		$state = isset( $_GET['claim'] ) ? sanitize_key( wp_unslash( (string) $_GET['claim'] ) ) : '';
		// phpcs:enable

		$messages = array(
			'sent'      => __( 'Sent. Check your inbox for the confirmation link.', 'zestcart' ),
			'throttled' => __( 'We sent that a moment ago. Check your inbox before asking again.', 'zestcart' ),
			'done'      => __( 'Thank you — your email is confirmed. Your past orders are available now.', 'zestcart' ),
			'invalid'   => __( 'That confirmation link is not valid any more. Request a new one below.', 'zestcart' ),
			'failed'    => __( 'That email could not be sent. Check the store’s email setup.', 'zestcart' ),
		);

		$out = '<div class="zc-claim">';
		if ( isset( $messages[ $state ] ) ) {
			$out .= '<p class="zc-claim__state">' . esc_html( $messages[ $state ] ) . '</p>';
		}
		$out .= '<h3 class="zc-claim__title">' . esc_html__( 'Confirm your email address', 'zestcart' ) . '</h3>';
		$out .= '<p class="zc-claim__text">' . esc_html__( 'We can see you are signed in, but we cannot tell that this address is really yours — so any orders placed with it before you had an account are hidden until you confirm. Press the button and we will email you a link.', 'zestcart' ) . '</p>';
		$out .= '<form method="post" class="zc-claim__form">';
		$out .= wp_nonce_field( \ZestCart\Customers\Accounts::CLAIM_NONCE, '_wpnonce', true, false );
		$out .= '<button type="submit" name="' . esc_attr( \ZestCart\Customers\Accounts::CLAIM_FIELD ) . '" value="1" class="wp-element-button">' . esc_html__( 'Email me the link', 'zestcart' ) . '</button>';
		$out .= '</form></div>';

		return $out;
	}

	/**
	 * Orders table.
	 *
	 * @param \WP_User $user User.
	 */
	private function account_orders( \WP_User $user ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page   = max( 1, isset( $_GET['pg'] ) ? (int) $_GET['pg'] : 1 );
		$data   = zestcart()->accounts->overview( $user, $page );
		$labels = \ZestCart\Orders\OrderStatus::labels();
		if ( ! $data['orders'] ) {
			echo '<div class="zc-cart__empty"><p>' . esc_html__( 'No orders yet.', 'zestcart' ) . '</p><p><a class="wp-element-button" href="' . esc_url( Pages::url( 'shop' ) ) . '">' . esc_html__( 'Start shopping', 'zestcart' ) . '</a></p></div>';
			return;
		}
		echo '<table class="zc-orders"><thead><tr><th>' . esc_html__( 'Order', 'zestcart' ) . '</th><th>' . esc_html__( 'Date', 'zestcart' ) . '</th><th>' . esc_html__( 'Status', 'zestcart' ) . '</th><th class="zc-num">' . esc_html__( 'Total', 'zestcart' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'zestcart' ) . '</span></th></tr></thead><tbody>';
		foreach ( $data['orders'] as $o ) {
			printf(
				'<tr><td data-label="%1$s"><strong>#%2$s</strong></td><td data-label="%3$s">%4$s</td><td data-label="%5$s"><span class="zc-status is-%6$s">%7$s</span></td><td class="zc-num" data-label="%8$s">%9$s</td><td><a href="%10$s">%11$s</a>%12$s</td></tr>',
				esc_attr__( 'Order', 'zestcart' ),
				esc_html( $o['number'] ),
				esc_attr__( 'Date', 'zestcart' ),
				esc_html( wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $o['created_at'] ) ) ),
				esc_attr__( 'Status', 'zestcart' ),
				esc_attr( $o['status'] ),
				esc_html( $labels[ $o['status'] ] ?? $o['status'] ),
				esc_attr__( 'Total', 'zestcart' ),
				esc_html( Money::format( (int) $o['total'], (string) $o['currency'] ) ),
				esc_url( $o['url'] ),
				esc_html__( 'View', 'zestcart' ),
				$o['invoice_url'] ? ' · <a href="' . esc_url( $o['invoice_url'] ) . '" rel="nofollow">' . esc_html__( 'Invoice', 'zestcart' ) . '</a>' : ''
			);
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $data['total'] / 10 );
		if ( $pages > 1 ) {
			echo '<nav class="zc-pager">';
			if ( $page > 1 ) {
				echo '<a href="' . esc_url( add_query_arg( 'pg', $page - 1 ) ) . '">' . esc_html__( '← Newer', 'zestcart' ) . '</a>';
			}
			if ( $page < $pages ) {
				echo '<a href="' . esc_url( add_query_arg( 'pg', $page + 1 ) ) . '">' . esc_html__( 'Older →', 'zestcart' ) . '</a>';
			}
			echo '</nav>';
		}
	}

	/**
	 * Subscriptions: the list, or one with its payments and what the subscriber can change.
	 *
	 * @param array<int, array<string, mixed>> $subs The customer's subscriptions.
	 */
	private function account_subscriptions( array $subs ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id     = isset( $_GET['subscription'] ) ? (int) $_GET['subscription'] : 0;
		$labels = self::subscription_labels();
		$base   = add_query_arg( 'section', 'subscriptions', Pages::url( 'account' ) );
		$date   = static fn( ?string $iso ): string => $iso ? wp_date( (string) get_option( 'date_format' ), (int) strtotime( $iso ) ) : '—';
		$one    = null;
		foreach ( $subs as $sub ) {
			if ( $sub['id'] === $id ) {
				$one = $sub;
			}
		}
		if ( ! $subs ) {
			echo '<p class="zc-muted-text">' . esc_html__( 'No subscriptions yet.', 'zestcart' ) . '</p>';
			return;
		}
		if ( ! $one ) {
			echo '<table class="zc-orders"><thead><tr><th>' . esc_html__( 'Subscription', 'zestcart' ) . '</th><th>' . esc_html__( 'Status', 'zestcart' ) . '</th><th>' . esc_html__( 'Next payment', 'zestcart' ) . '</th><th class="zc-num">' . esc_html__( 'Amount', 'zestcart' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'zestcart' ) . '</span></th></tr></thead><tbody>';
			foreach ( $subs as $sub ) {
				printf(
					'<tr><td data-label="%1$s"><strong>%2$s</strong>%3$s</td><td data-label="%4$s"><span class="zc-status is-%5$s">%6$s</span></td><td data-label="%7$s">%8$s</td><td class="zc-num" data-label="%9$s">%10$s</td><td><a href="%11$s">%12$s</a></td></tr>',
					esc_attr__( 'Subscription', 'zestcart' ),
					esc_html( $sub['name'] ),
					'' !== $sub['variant_label'] ? ' <span class="zc-muted-text">' . esc_html( $sub['variant_label'] ) . '</span>' : '',
					esc_attr__( 'Status', 'zestcart' ),
					esc_attr( $sub['status'] ),
					esc_html( $sub['cancel_at_period_end'] ? __( 'Cancelling', 'zestcart' ) : ( $labels[ $sub['status'] ] ?? $sub['status'] ) ),
					esc_attr__( 'Next payment', 'zestcart' ),
					esc_html( $sub['cancel_at_period_end'] || 'active' !== $sub['status'] ? '—' : $date( $sub['next_payment_at'] ) ),
					esc_attr__( 'Amount', 'zestcart' ),
					esc_html( $sub['summary'] ),
					esc_url( add_query_arg( 'subscription', $sub['id'], $base ) ),
					esc_html__( 'Manage', 'zestcart' )
				);
			}
			echo '</tbody></table>';
			return;
		}

		$sub      = $one;
		$settings = \ZestCart\Subscriptions\Subscriptions::settings();
		$history  = zestcart()->subscriptions->with_history( $sub );
		echo '<p><a href="' . esc_url( $base ) . '">' . esc_html__( '← All subscriptions', 'zestcart' ) . '</a></p>';
		echo '<div class="zc-section zc-sub">';
		echo '<div class="zc-sub__head"><h3>' . esc_html( $sub['name'] ) . ( '' !== $sub['variant_label'] ? ' <span class="zc-muted-text">' . esc_html( $sub['variant_label'] ) . '</span>' : '' ) . '</h3>';
		echo '<span class="zc-status is-' . esc_attr( $sub['status'] ) . '">' . esc_html( $sub['cancel_at_period_end'] ? __( 'Cancelling', 'zestcart' ) : ( $labels[ $sub['status'] ] ?? $sub['status'] ) ) . '</span></div>';
		echo '<dl class="zc-sub__facts">';
		echo '<div><dt>' . esc_html__( 'Plan', 'zestcart' ) . '</dt><dd>' . esc_html( $sub['summary'] ) . ( $sub['quantity'] > 1 ? ' · ' . esc_html( sprintf( '× %d', $sub['quantity'] ) ) : '' ) . '</dd></div>';
		if ( 'active' === $sub['status'] && $sub['cancel_at_period_end'] ) {
			echo '<div><dt>' . esc_html__( 'Ends on', 'zestcart' ) . '</dt><dd>' . esc_html( $date( $sub['next_payment_at'] ) ) . '</dd></div>';
		} elseif ( 'active' === $sub['status'] && $sub['next_payment_at'] ) {
			$trial = $sub['trial_end_at'] && 0 === $sub['payments'];
			echo '<div><dt>' . esc_html( $trial ? __( 'Free trial ends', 'zestcart' ) : __( 'Next payment', 'zestcart' ) ) . '</dt><dd>' . esc_html( $date( $sub['next_payment_at'] ) ) . '</dd></div>';
		} elseif ( 'active' === $sub['status'] && $sub['end_at'] ) {
			echo '<div><dt>' . esc_html__( 'Ends on', 'zestcart' ) . '</dt><dd>' . esc_html( $date( $sub['end_at'] ) ) . '</dd></div>';
		}
		if ( 'paused' === $sub['status'] ) {
			echo '<div><dt>' . esc_html__( 'Paused since', 'zestcart' ) . '</dt><dd>' . esc_html( $date( $sub['paused_at'] ) ) . '</dd></div>';
		}
		echo '<div><dt>' . esc_html__( 'Payment', 'zestcart' ) . '</dt><dd>' . esc_html(
			$sub['card']
				/* translators: %s: card, e.g. "Visa •••• 4242". */
				? sprintf( __( '%s, charged automatically', 'zestcart' ), $sub['card'] )
				: __( 'We email you a payment link each time', 'zestcart' )
		) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Started', 'zestcart' ) . '</dt><dd>' . esc_html( $date( $sub['created_at'] ) ) . '</dd></div>';
		echo '</dl>';

		$due     = null;
		$upgrade = null;
		foreach ( $history['orders'] as $o ) {
			if ( 'renewal' === $o['role'] && in_array( $o['status'], array( 'pending', 'failed' ), true ) ) {
				$due = $o;
			}
			if ( 'switch' === $o['role'] && in_array( $o['status'], array( 'pending', 'failed' ), true ) && (int) ( $sub['recurring']['switch_order'] ?? 0 ) === $o['id'] ) {
				$upgrade = $o;
			}
		}
		if ( $upgrade ) {
			echo '<p class="zc-notice">' . esc_html( sprintf( /* translators: %s: amount. */ __( 'Your plan change applies once the %s difference is paid.', 'zestcart' ), Money::format( (int) $upgrade['total'], (string) $upgrade['currency'] ) ) ) . ' <a class="wp-element-button" href="' . esc_url( \ZestCart\Frontend\PaymentReturn::pay_url( $upgrade ) ) . '">' . esc_html__( 'Pay now', 'zestcart' ) . '</a></p>';
		}
		if ( $due ) {
			echo '<p class="zc-notice">' . esc_html( sprintf( /* translators: %s: amount. */ __( 'Your renewal of %s is waiting for payment.', 'zestcart' ), Money::format( (int) $due['total'], (string) $due['currency'] ) ) ) . ' <a class="wp-element-button" href="' . esc_url( \ZestCart\Frontend\PaymentReturn::pay_url( $due ) ) . '">' . esc_html__( 'Pay now', 'zestcart' ) . '</a></p>';
		}

		$actions = array();
		if ( $settings['customer_pause'] && 'active' === $sub['status'] && ! $sub['cancel_at_period_end'] ) {
			$actions['pause'] = array( __( 'Pause', 'zestcart' ), __( 'Pause this subscription? You won’t be charged until you resume it.', 'zestcart' ), false );
		}
		if ( $settings['customer_pause'] && 'paused' === $sub['status'] ) {
			$actions['resume'] = array( __( 'Resume', 'zestcart' ), '', true );
		}
		if ( 'active' === $sub['status'] && $sub['cancel_at_period_end'] ) {
			$actions['keep'] = array( __( 'Keep my subscription', 'zestcart' ), '', true );
		}
		if ( $settings['customer_cancel'] && in_array( $sub['status'], array( 'active', 'paused', 'on-hold' ), true ) && ! $sub['cancel_at_period_end'] ) {
			$actions['cancel'] = array(
				__( 'Cancel subscription', 'zestcart' ),
				'active' === $sub['status'] && $sub['next_payment_at']
					/* translators: %s: date. */
					? sprintf( __( 'Cancel? You keep it until %s and won’t be charged again.', 'zestcart' ), $date( $sub['next_payment_at'] ) )
					: __( 'Cancel this subscription now?', 'zestcart' ),
				false,
			);
		}
		// Change plan: the other variants of the product, with what changes on the next payment.
		$switch = $settings['customer_switch'] ? zestcart()->subscriptions->switch_options( $sub ) : array();
		if ( $switch ) {
			$ctx = wp_interactivity_data_wp_context(
				array(
					'subId'    => $sub['id'],
					'subBusy'  => false,
					'subError' => '',
				)
			);
			echo '<div class="zc-sub__switch" ' . $ctx . '><label for="zc-switch-' . (int) $sub['id'] . '">' . esc_html__( 'Change plan', 'zestcart' ) . '</label> <select id="zc-switch-' . (int) $sub['id'] . '" data-zc-switch>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes the context attribute.
			foreach ( $switch as $o ) {
				$adj  = (int) $o['adjustment'];
				$note = 0 === $adj ? '' : ( $adj > 0
					/* translators: %s: amount. */
					? sprintf( __( 'pay %s now for the rest of this period', 'zestcart' ), Money::format( $adj, (string) $sub['currency'] ) )
					/* translators: %s: amount. */
					: sprintf( __( '%s off your next payment', 'zestcart' ), Money::format( -$adj, (string) $sub['currency'] ) ) );
				printf(
					'<option value="%1$d">%2$s</option>',
					(int) $o['variant_id'],
					esc_html( $o['label'] . ' — ' . Money::format( (int) $o['price'], (string) $sub['currency'] ) . ' ' . \ZestCart\Subscriptions\Plan::per( $sub['plan'] ) . ( '' !== $note ? ' (' . $note . ')' : '' ) )
				);
			}
			printf(
				'</select> <button type="button" class="zc-button-secondary" data-confirm="%1$s" data-wp-on--click="actions.subscriptionSwitch" data-wp-bind--disabled="context.subBusy">%2$s</button>',
				esc_attr__( 'Switch to this plan? A dearer plan starts once you pay the difference for the rest of this period; the new price applies from your next payment.', 'zestcart' ),
				esc_html__( 'Switch', 'zestcart' )
			);
			echo '<p class="zc-field__error" role="alert" data-wp-text="context.subError" data-wp-bind--hidden="!context.subError" hidden></p></div>';
		}

		// Subscription saver: Cancel opens an offer first (discount, pause, or cancel with a reason).
		$offer = isset( $actions['cancel'] ) ? zestcart()->subscriptions->saver_offer( $sub ) : null;
		if ( $offer ) {
			$actions['cancel'][1] = '';
		}
		if ( $actions ) {
			$ctx = wp_interactivity_data_wp_context(
				array(
					'subId'     => $sub['id'],
					'subBusy'   => false,
					'subError'  => '',
					'saverOpen' => false,
				)
			);
			echo '<div class="zc-sub__actions" ' . $ctx . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes the context attribute.
			foreach ( $actions as $action => [ $label, $confirm, $primary ] ) {
				if ( 'cancel' === $action && $offer ) {
					printf( '<button type="button" class="zc-button-secondary" data-wp-on--click="actions.openSaver" data-wp-bind--hidden="context.saverOpen">%s</button>', esc_html( $label ) );
					continue;
				}
				printf(
					'<button type="button" class="%1$s" data-action="%2$s" data-confirm="%3$s" data-wp-on--click="actions.subscriptionAction" data-wp-bind--disabled="context.subBusy">%4$s</button>',
					esc_attr( $primary ? 'wp-element-button' : 'zc-button-secondary' ),
					esc_attr( $action ),
					esc_attr( $confirm ),
					esc_html( $label )
				);
			}
			if ( $offer ) {
				$reasons = array(
					''           => __( 'Why are you leaving? (optional)', 'zestcart' ),
					'price'      => __( 'It costs too much', 'zestcart' ),
					'not_using'  => __( 'I don’t use it enough', 'zestcart' ),
					'break'      => __( 'I need a break', 'zestcart' ),
					'other_shop' => __( 'I found something else', 'zestcart' ),
					'other'      => __( 'Another reason', 'zestcart' ),
				);
				echo '<div class="zc-saver" data-wp-bind--hidden="!context.saverOpen" hidden>';
				/* translators: 1: percent, 2: number of payments. */
				echo '<p class="zc-saver__offer"><strong>' . esc_html( sprintf( _n( 'Before you go: stay and get %1$d%% off your next %2$d payment.', 'Before you go: stay and get %1$d%% off your next %2$d payments.', $offer['payments'], 'zestcart' ), $offer['percent'], $offer['payments'] ) ) . '</strong></p>';
				echo '<div class="zc-saver__buttons">';
				printf( '<button type="button" class="wp-element-button" data-action="stay" data-confirm="" data-wp-on--click="actions.subscriptionAction" data-wp-bind--disabled="context.subBusy">%s</button>', esc_html( sprintf( /* translators: %d: percent. */ __( 'Stay with %d%% off', 'zestcart' ), $offer['percent'] ) ) );
				if ( isset( $actions['pause'] ) ) {
					printf( '<button type="button" class="zc-button-secondary" data-action="pause" data-confirm="" data-wp-on--click="actions.subscriptionAction" data-wp-bind--disabled="context.subBusy">%s</button>', esc_html__( 'Pause instead', 'zestcart' ) );
				}
				echo '</div><label class="screen-reader-text" for="zc-reason-' . (int) $sub['id'] . '">' . esc_html__( 'Reason for cancelling', 'zestcart' ) . '</label><select id="zc-reason-' . (int) $sub['id'] . '" data-zc-reason>';
				foreach ( $reasons as $value => $text ) {
					printf( '<option value="%1$s">%2$s</option>', esc_attr( '' === $value ? '' : $text ), esc_html( $text ) );
				}
				printf(
					'</select> <button type="button" class="zc-linkish" data-action="cancel" data-confirm="%1$s" data-wp-on--click="actions.subscriptionAction" data-wp-bind--disabled="context.subBusy">%2$s</button>',
					esc_attr( (string) ( $sub['next_payment_at'] ? sprintf( /* translators: %s: date. */ __( 'Cancel? You keep it until %s and won’t be charged again.', 'zestcart' ), $date( $sub['next_payment_at'] ) ) : __( 'Cancel this subscription now?', 'zestcart' ) ) ),
					esc_html__( 'Cancel anyway', 'zestcart' )
				);
				echo '</div>';
			}
			echo '<p class="zc-field__error" role="alert" data-wp-text="context.subError" data-wp-bind--hidden="!context.subError" hidden></p>';
			echo '</div>';
		} elseif ( in_array( $sub['status'], array( 'active', 'paused' ), true ) ) {
			echo '<p class="zc-muted-text">' . esc_html__( 'To change this subscription, contact us.', 'zestcart' ) . '</p>';
		}
		echo '</div>';

		if ( $history['orders'] ) {
			$order_labels = \ZestCart\Orders\OrderStatus::labels();
			echo '<h3 class="zc-sub__title">' . esc_html__( 'Payments', 'zestcart' ) . '</h3><table class="zc-orders"><tbody>';
			foreach ( $history['orders'] as $o ) {
				printf(
					'<tr><td><strong>#%1$s</strong> <span class="zc-muted-text">%2$s</span></td><td>%3$s</td><td><span class="zc-status is-%4$s">%5$s</span></td><td class="zc-num">%6$s</td></tr>',
					esc_html( $o['number'] ),
					esc_html( 'parent' === $o['role'] ? __( 'First order', 'zestcart' ) : __( 'Renewal', 'zestcart' ) ),
					esc_html( $date( $o['created_at'] ) ),
					esc_attr( $o['status'] ),
					esc_html( $order_labels[ $o['status'] ] ?? $o['status'] ),
					esc_html( Money::format( (int) $o['total'], (string) $o['currency'] ) )
				);
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * Subscription statuses as shoppers see them.
	 *
	 * @return array<string, string>
	 */
	public static function subscription_labels(): array {
		return array(
			'pending'   => __( 'Awaiting first payment', 'zestcart' ),
			'active'    => __( 'Active', 'zestcart' ),
			'on-hold'   => __( 'Payment due', 'zestcart' ),
			'paused'    => __( 'Paused', 'zestcart' ),
			'cancelled' => __( 'Cancelled', 'zestcart' ),
			'expired'   => __( 'Ended', 'zestcart' ),
		);
	}

	/**
	 * Address book.
	 *
	 * @param \WP_User $user User.
	 */
	private function account_addresses( \WP_User $user ): void {
		// read_customer(), not the raw record: an unconfirmed guest record's addresses stay hidden.
		$customer = zestcart()->accounts->read_customer( $user );
		if ( empty( $customer['claimed'] ) ) {
			// Nothing can be saved to the record until the account's address is confirmed (the
			// banner above offers to send the link again).
			echo '<p class="zc-notice">' . esc_html__( 'Confirm your email address to save addresses here. Open the link we sent you; your account page can send it again.', 'zestcart' ) . '</p>';
			return;
		}
		$values = array();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( array( 'first_name', 'last_name', 'company', 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'phone' ) as $f ) {
				$values[ "book_$type.$f" ] = (string) ( $customer[ $type ][ $f ] ?? '' );
			}
		}
		$values['book_billing.first_name'] = '' !== $values['book_billing.first_name'] ? $values['book_billing.first_name'] : $user->first_name;
		$values['book_billing.last_name']  = '' !== $values['book_billing.last_name'] ? $values['book_billing.last_name'] : $user->last_name;
		// Stores that sell nothing to deliver ("What you sell": digital or services) only ask for a
		// billing address. Elsewhere the delivery address can simply follow the billing one.
		$ships = ! in_array( (string) zestcart()->settings->get( 'store_type' ), array( 'digital', 'services' ), true );
		if ( $ships ) {
			$delivery = array_filter( array_map( static fn( $f ) => $values[ "book_shipping.$f" ], array( 'line1', 'line2', 'city', 'state', 'postcode', 'country' ) ), static fn( $v ) => '' !== $v );
			$same     = true;
			foreach ( array( 'first_name', 'last_name', 'company', 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'phone' ) as $f ) {
				$same = $same && $values[ "book_shipping.$f" ] === $values[ "book_billing.$f" ];
			}
			$values['shipping_same'] = ! $delivery || $same;
		}
		$context               = array(
			'endpoint'    => 'account/addresses',
			'method'      => 'PUT',
			'prefix'      => '',
			'rename'      => array(
				'book_billing'  => 'billing',
				'book_shipping' => 'shipping',
			),
			'successText' => __( 'Addresses saved.', 'zestcart' ),
			'values'      => $values,
			'errors'      => (object) array(),
			'message'     => '',
			'busy'        => false,
		);
		$this->checkout_values = $values;
		$this->account_form_open( $context, 'zc-account__form' );
		echo '<div class="zc-account__cols' . ( $ships ? '' : ' is-single' ) . '"><section class="zc-section"><h3>' . esc_html__( 'Billing address', 'zestcart' ) . '</h3>';
		$this->address_fields( 'book_billing', $customer['billing'], '', true );
		echo '</section>';
		if ( $ships ) {
			echo '<section class="zc-section" ' . wp_interactivity_data_wp_context( array( 'field' => 'shipping_same' ) ) . '><h3>' . esc_html__( 'Delivery address', 'zestcart' ) . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<label class="zc-check"><input type="checkbox" name="shipping_same"' . ( $values['shipping_same'] ? ' checked' : '' ) . ' data-wp-bind--checked="state.fieldValue" data-wp-on--change="actions.toggleField"> ' . esc_html__( 'Same as my billing address', 'zestcart' ) . '</label>';
			echo '<div data-wp-bind--hidden="state.fieldValue"' . ( $values['shipping_same'] ? ' hidden' : '' ) . '>';
			$this->address_fields( 'book_shipping', $customer['shipping'], '', true );
			echo '</div></section>';
		}
		echo '</div>';
		$this->account_submit( __( 'Save addresses', 'zestcart' ) );
		echo '</form>';
	}

	/**
	 * Name, email, password.
	 *
	 * @param \WP_User $user User.
	 */
	private function account_details( \WP_User $user ): void {
		$values        = array(
			'first_name'       => $user->first_name,
			'last_name'        => $user->last_name,
			'email'            => $user->user_email,
			'current_password' => '',
			'new_password'     => '',
		);
		$marketing     = zestcart()->customers->marketing( $user->user_email );
		$ask_marketing = $marketing || zestcart()->settings->get( 'marketing_opt_in' );
		if ( $ask_marketing ) {
			$values['marketing_opt_in'] = $marketing;
		}
		$context               = array(
			'endpoint'    => 'account/details',
			'method'      => 'PUT',
			'prefix'      => '',
			'successText' => __( 'Account details saved.', 'zestcart' ),
			'clear'       => array( 'current_password', 'new_password' ),
			'values'      => $values,
			'errors'      => (object) array(),
			'message'     => '',
			'busy'        => false,
		);
		$this->checkout_values = $values;
		$this->account_form_open( $context, 'zc-section zc-account__form zc-account__narrow' );
		echo '<div class="zc-row2">';
		$this->field( 'first_name', __( 'First name', 'zestcart' ), 'text', 'given-name' );
		$this->field( 'last_name', __( 'Last name', 'zestcart' ), 'text', 'family-name', '', false );
		echo '</div>';
		$this->field( 'email', __( 'Email', 'zestcart' ), 'email', 'email' );
		$pending = (string) get_user_meta( $user->ID, \ZestCart\Customers\Accounts::PENDING_EMAIL_META, true );
		if ( '' !== $pending ) {
			/* translators: %s: email address waiting to be confirmed. */
			echo '<p class="zc-muted-text">' . esc_html( sprintf( __( 'Waiting for you to confirm %s: open the link we emailed there.', 'zestcart' ), $pending ) ) . '</p>';
		}
		if ( $ask_marketing ) {
			echo '<div class="zc-marketing" ' . wp_interactivity_data_wp_context( array( 'field' => 'marketing_opt_in' ) ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<label class="zc-check"><input type="checkbox" name="marketing_opt_in" data-wp-bind--checked="state.fieldValue" data-wp-on--change="actions.toggleField"> ' . esc_html( \ZestCart\Customers\CustomerRepository::marketing_label() ) . '</label></div>';
		}
		echo '<h3>' . esc_html__( 'Change password', 'zestcart' ) . '</h3>';
		$this->field( 'new_password', __( 'New password', 'zestcart' ), 'password', 'new-password', '', false );
		$this->field( 'current_password', __( 'Current password (needed to change email or password)', 'zestcart' ), 'password', 'current-password', '', false );
		$this->account_submit( __( 'Save details', 'zestcart' ) );
		echo '</form>';
	}

	/**
	 * Download links with what's left of each.
	 *
	 * @param array<int, array<string, mixed>> $downloads Downloads.
	 * @param bool                             $orders    Show the order number (My account).
	 */
	private function downloads_list( array $downloads, bool $orders = false ): string {
		if ( ! $downloads ) {
			return '';
		}
		$html = '<section class="zc-downloads"><h3>' . esc_html__( 'Your downloads', 'zestcart' ) . '</h3><ul>';
		foreach ( $downloads as $d ) {
			$notes = array();
			if ( $orders && $d['order_number'] ) {
				/* translators: %s: order number. */
				$notes[] = sprintf( __( 'Order #%s', 'zestcart' ), $d['order_number'] );
			}
			if ( null !== $d['remaining'] ) {
				/* translators: %d: downloads left. */
				$notes[] = sprintf( _n( '%d download left', '%d downloads left', (int) $d['remaining'], 'zestcart' ), (int) $d['remaining'] );
			}
			if ( $d['expires_at'] ) {
				/* translators: %s: date. */
				$notes[] = sprintf( __( 'until %s', 'zestcart' ), wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $d['expires_at'] ) ) );
			}
			$html .= '<li><span class="zc-downloads__name">' . esc_html( $d['name'] ) . ( $notes ? '<small>' . esc_html( implode( ' · ', $notes ) ) . '</small>' : '' ) . '</span>'
				. ( $d['available']
					? '<a class="wp-element-button" href="' . esc_url( $d['url'] ) . '" rel="nofollow">' . esc_html__( 'Download', 'zestcart' ) . '</a>'
					: '<span class="zc-muted-text">' . esc_html__( 'No longer available', 'zestcart' ) . '</span>' )
				. '</li>';
		}
		return $html . '</ul></section>';
	}

	/**
	 * Opens an account form. JavaScript sends it to the Store API; without JavaScript it is a
	 * normal POST to the same page, handled by Accounts::handle_form_post() — never a GET, so a
	 * password can't end up in a URL. A result from that POST is shown in place.
	 *
	 * @param array<string, mixed> $ctx      Interactivity context (endpoint, prefix, values …).
	 * @param string               $classes  Form classes.
	 * @param string               $redirect Where to go after signing in.
	 */
	private function account_form_open( array $ctx, string $classes, string $redirect = '' ): void {
		$forms = array(
			'account/login'         => 'login',
			'account/register'      => 'register',
			'account/lost-password' => 'lost',
			'account/details'       => 'details',
			'account/addresses'     => 'addresses',
		);
		$form  = $forms[ (string) $ctx['endpoint'] ] ?? '';
		$done  = \ZestCart\Customers\Accounts::$form_result;
		if ( $done && $done['form'] === $form ) {
			$ctx['message'] = (string) $done['message'];
			$ctx['failed']  = (bool) $done['failed'];
			$prefix         = (string) ( $ctx['prefix'] ?? '' );
			$errors         = array();
			foreach ( (array) $done['fields'] as $key => $message ) {
				$errors[ '' !== $prefix ? $prefix . '.' . $key : (string) $key ] = (string) $message;
			}
			$ctx['errors'] = (object) $errors;
			if ( $done['failed'] ) {
				// Keep what was typed (never passwords).
				foreach ( array_keys( (array) $ctx['values'] ) as $name ) {
					$posted = str_replace( '.', '_', (string) $name );
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked by Accounts::handle_form_post(); display only.
					if ( is_string( $ctx['values'][ $name ] ) && ! str_contains( (string) $name, 'password' ) && isset( $_POST[ $posted ] ) ) {
						// phpcs:ignore WordPress.Security.NonceVerification.Missing
						$ctx['values'][ $name ] = sanitize_text_field( wp_unslash( (string) $_POST[ $posted ] ) );
					}
				}
			}
		}
		$this->checkout_values = (array) $ctx['values'];
		echo '<form method="post" action="" class="' . esc_attr( $classes ) . '" novalidate ' . wp_interactivity_data_wp_context( $ctx ) . ' data-wp-on--submit="actions.submitAccount">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<input type="hidden" name="' . esc_attr( \ZestCart\Customers\Accounts::FORM_FIELD ) . '" value="' . esc_attr( $form ) . '">';
		wp_nonce_field( \ZestCart\Customers\Accounts::FORM_NONCE, '_zestcart_nonce', false );
		if ( '' !== $redirect ) {
			echo '<input type="hidden" name="redirect_to" value="' . esc_url( $redirect ) . '">';
		}
	}

	/**
	 * Message line + submit button for an account form.
	 *
	 * @param string $label Button text.
	 */
	private function account_submit( string $label ): void {
		echo '<p class="zc-notice" role="status" data-wp-class--is-error="context.failed" data-wp-bind--hidden="!context.message" data-wp-text="context.message" hidden></p>';
		echo '<button type="submit" class="wp-element-button zc-buy" data-wp-bind--disabled="context.busy" data-wp-bind--aria-busy="context.busy">' . esc_html( $label ) . '</button>';
	}

	// ---- Mini cart ----

	/**
	 * Currency switcher: a plain GET form, so it works without JavaScript; store.js submits it on change.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_currency_switcher( array $attributes ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$codes = Currencies::available();
		if ( count( $codes ) < 2 ) {
			return defined( 'REST_REQUEST' ) && REST_REQUEST
				? '<p class="zc-muted">' . esc_html__( 'Add currencies in ZestCart → Settings → General and the switcher appears here.', 'zestcart' ) . '</p>'
				: '';
		}
		$current = Currencies::current();
		$known   = \ZestCart\Settings::currencies();
		$keep    = '';
		// Keeps the page's own browsing arguments (search, page, sort, filters), never anything
		// else: a secret such as an order key or a signed link would be sent on and cached.
		/**
		 * Query arguments the currency switcher carries over when it reloads the page.
		 *
		 * @param array $args Argument names.
		 */
		$carry = (array) apply_filters( 'zestcart_currency_switcher_args', array( 's', 'page_id', 'p', 'paged', 'pg', 'post_type', 'section', 'orderby', 'order', 'category', 'tag', 'brand', 'min_price', 'max_price', 'zestcart_search', 'zc_search' ) );
		foreach ( $carry as $k ) {
			$k = (string) $k;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- re-sending the page's own browsing arguments.
			if ( isset( $_GET[ $k ] ) && is_scalar( $_GET[ $k ] ) && ! in_array( $k, Storefront::PRIVATE_LINK_ARGS, true ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$keep .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( sanitize_text_field( wp_unslash( (string) $_GET[ $k ] ) ) ) );
			}
		}
		$options = '';
		foreach ( $codes as $code ) {
			$options .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $code ),
				selected( $code, $current, false ),
				esc_html( trim( $known[ $code ][1] ) === $code ? $code : $code . ' ' . trim( $known[ $code ][1] ) )
			);
		}
		$id = wp_unique_id( 'zc-currency-' );
		return sprintf(
			'<form %1$s method="get" data-wp-interactive="%2$s">%3$s<label class="screen-reader-text" for="%4$s">%5$s</label><select id="%4$s" name="%6$s" class="zc-currency__select" data-wp-on--change="actions.switchCurrency">%7$s</select><noscript><button type="submit" class="zc-currency__go">%8$s</button></noscript></form>',
			get_block_wrapper_attributes( array( 'class' => 'zc-currency' ) ),
			esc_attr( self::NS ),
			$keep,
			esc_attr( $id ),
			esc_html__( 'Currency', 'zestcart' ),
			esc_attr( Currencies::QUERY ),
			$options,
			esc_html__( 'Change', 'zestcart' )
		);
	}

	/**
	 * Header cart link with item count.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_mini_cart( array $attributes ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$this->state();
		$count  = (int) wp_interactivity_state( self::NS )['cartCount'];
		$drawer = CartDrawer::settings();
		$icon   = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>';
		$link   = sprintf(
			'<a class="zc-mini-cart__link" href="%1$s" data-wp-on--click="actions.openDrawer" %6$s>%2$s<span class="screen-reader-text">%3$s</span><span class="zc-mini-cart__count" data-wp-text="state.cartCount" data-wp-bind--hidden="!state.cartCount" %4$s>%5$d</span></a>',
			esc_url( Pages::url( 'cart' ) ),
			$icon,
			esc_html__( 'Cart', 'zestcart' ),
			$count ? '' : 'hidden',
			$count,
			$drawer['enabled'] ? 'aria-haspopup="dialog" aria-controls="zc-drawer"' : ''
		);
		if ( ! $drawer['enabled'] ) {
			return sprintf( '<div %1$s data-wp-interactive="zestcart" data-wp-init="callbacks.readCount">%2$s</div>', get_block_wrapper_attributes( array( 'class' => 'zc-mini-cart' ) ), $link );
		}
		ob_start();
		?>
		<div <?php echo get_block_wrapper_attributes( array( 'class' => 'zc-mini-cart' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> data-wp-interactive="zestcart" data-wp-init="callbacks.readCount" data-wp-context='{"busyKey":""}' data-wp-on-document--keydown="actions.drawerKey">
			<?php echo $link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
			<div class="zc-drawer" id="zc-drawer" data-wp-class--is-open="state.drawerOpen" data-wp-bind--inert="!state.drawerOpen" inert>
				<div class="zc-drawer__overlay" data-wp-on--click="actions.closeDrawer"></div>
				<aside class="zc-drawer__panel" role="dialog" aria-modal="true" aria-labelledby="zc-drawer-title">
					<header class="zc-drawer__head">
						<h2 id="zc-drawer-title"><?php esc_html_e( 'Your cart', 'zestcart' ); ?></h2>
						<button type="button" class="zc-drawer__close" data-wp-on--click="actions.closeDrawer" aria-label="<?php esc_attr_e( 'Close cart', 'zestcart' ); ?>">×</button>
					</header>
					<div class="zc-drawer__freebar" data-wp-bind--hidden="!state.freeBar" hidden>
						<p data-wp-text="state.freeBarText"></p>
						<div class="zc-drawer__track"><span data-wp-style--width="state.freeBarWidth"></span></div>
					</div>
					<div class="zc-drawer__body">
						<p class="zc-drawer__loading" data-wp-bind--hidden="!state.drawerLoading" hidden><?php esc_html_e( 'Loading your cart…', 'zestcart' ); ?></p>
						<div class="zc-drawer__empty" data-wp-bind--hidden="!state.drawerEmpty">
							<p><?php esc_html_e( 'Your cart is empty.', 'zestcart' ); ?></p>
							<a class="wp-element-button" href="<?php echo esc_url( Pages::url( 'shop' ) ); ?>"><?php esc_html_e( 'Start shopping', 'zestcart' ); ?></a>
						</div>
						<p class="zc-notice" role="status" data-wp-bind--hidden="!state.cartNotice" data-wp-text="state.cartNotice" hidden></p>
						<ul class="zc-drawer__lines">
							<template data-wp-each--item="state.cart.items" data-wp-each-key="context.item.key">
								<li data-wp-class--is-busy="state.lineBusy">
									<span class="zc-drawer__group" data-wp-text="context.item.group_heading" data-wp-bind--hidden="!context.item.group_heading" hidden></span>
									<span class="zc-drawer__img"><img data-wp-bind--src="context.item.image" data-wp-bind--hidden="!context.item.image" alt="" width="64" height="64" loading="lazy"></span>
									<span class="zc-drawer__info">
										<a class="zc-drawer__name" data-wp-bind--href="context.item.url" data-wp-text="context.item.name"></a>
										<span class="zc-drawer__meta" data-wp-text="context.item.variant_label"></span>
										<span class="zc-drawer__meta zc-drawer__store" data-wp-text="context.item.store_text" data-wp-bind--hidden="!context.item.store_text"></span>
										<span class="zc-qty zc-qty--sm">
											<button type="button" data-wp-on--click="actions.decLine" aria-label="<?php esc_attr_e( 'Decrease quantity', 'zestcart' ); ?>">−</button>
											<span class="zc-qty__value" data-wp-text="context.item.quantity"></span>
											<button type="button" data-wp-on--click="actions.incLine" aria-label="<?php esc_attr_e( 'Increase quantity', 'zestcart' ); ?>">+</button>
										</span>
									</span>
									<span class="zc-drawer__right">
										<span class="zc-drawer__price" data-wp-text="context.item.total_text"></span>
										<button type="button" class="zc-drawer__remove" data-wp-on--click="actions.removeLine"><?php esc_html_e( 'Remove', 'zestcart' ); ?></button>
									</span>
								</li>
							</template>
						</ul>
						<div class="zc-drawer__bump" data-wp-bind--hidden="!state.hasBump" hidden>
							<p class="zc-drawer__bump-title" data-wp-text="state.cart.bump.text"></p>
							<div class="zc-drawer__bump-card">
								<span class="zc-drawer__bump-thumb"><img data-wp-bind--src="state.cart.bump.image" data-wp-bind--hidden="!state.cart.bump.image" alt="" width="56" height="56" loading="lazy"></span>
								<span><a data-wp-bind--href="state.cart.bump.url" data-wp-text="state.cart.bump.name"></a><span class="zc-drawer__meta" data-wp-text="state.cart.bump.price_text"></span></span>
								<button type="button" class="wp-element-button zc-drawer__bump-add" data-wp-on--click="actions.addBump"><?php esc_html_e( 'Add', 'zestcart' ); ?></button>
							</div>
						</div>
					</div>
					<footer class="zc-drawer__foot" data-wp-bind--hidden="state.drawerEmpty">
						<div class="zc-drawer__subtotal"><span><?php esc_html_e( 'Subtotal', 'zestcart' ); ?></span><strong data-wp-text="state.cart.totals_text.subtotal"></strong></div>
						<p class="zc-drawer__note"><?php esc_html_e( 'Delivery, tax and discount codes at checkout.', 'zestcart' ); ?></p>
						<?php echo $this->order_limit_notice( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<a class="wp-element-button zc-buy" href="<?php echo esc_url( Pages::url( 'checkout' ) ); ?>" data-wp-bind--aria-disabled="state.orderBlocked" data-wp-on--click="actions.guardCheckout"><?php esc_html_e( 'Checkout', 'zestcart' ); ?></a>
						<a class="zc-drawer__viewcart" href="<?php echo esc_url( Pages::url( 'cart' ) ); ?>"><?php esc_html_e( 'View cart', 'zestcart' ); ?></a>
					</footer>
				</aside>
			</div>
		</div>
		<?php
		return self::unique_ids( (string) ob_get_clean(), 'drawer', 'zc-drawer(?:-title)?' );
	}

	// ---- Shared state ----

	/**
	 * Shared Interactivity state (once per page), optionally with the cart.
	 *
	 * @param array<string, mixed>|null $cart Cart from CartService::get().
	 */
	private function state( ?array &$cart = null ): void {
		if ( null !== $cart ) {
			$cart = self::decorate_cart( $cart );
			wp_interactivity_state( self::NS, array( 'cart' => $cart ) );
		}
		if ( $this->state_ready ) {
			return;
		}
		$this->state_ready = true;
		$currency          = Currencies::current();

		wp_interactivity_state(
			self::NS,
			array(
				'restUrl'             => rest_url( 'zestcart/v1/store/' ),
				'nonce'               => wp_create_nonce( 'zestcart_store' ),
				// Logged-in shoppers also need WordPress's REST nonce, or the API sees them as guests.
				'wpNonce'             => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'currency'            => $currency,
				'decimals'            => (int) ( \ZestCart\Settings::currencies()[ $currency ][2] ?? 2 ),
				'locale'              => str_replace( '_', '-', get_locale() ),
				'cartCount'           => isset( $_COOKIE[ CartService::COUNT_COOKIE ] ) ? absint( $_COOKIE[ CartService::COUNT_COOKIE ] ) : 0,
				// Slide-out cart.
				'drawer'              => CartDrawer::settings(),
				'drawerOpen'          => false,
				'drawerLoading'       => false,
				'onCartPage'          => is_page() && get_queried_object_id() === Pages::id( 'cart' ),
				'i18n'                => array(
					'addToCart'    => __( 'Add to cart', 'zestcart' ),
					'adding'       => __( 'Adding…', 'zestcart' ),
					'soldOut'      => __( 'Sold out', 'zestcart' ),
					'inStock'      => __( 'In stock', 'zestcart' ),
					'outOfStock'   => __( 'Out of stock', 'zestcart' ),
					/* translators: %d: units left. Keep the %d. */
					'onlyLeft'     => __( 'Only %d left', 'zestcart' ),
					'added'        => __( 'Added to your cart.', 'zestcart' ),
					'error'        => __( 'Something went wrong. Please try again.', 'zestcart' ),
					'placing'      => __( 'Placing order…', 'zestcart' ),
					'free'         => __( 'Free', 'zestcart' ),
					'freeDelivery' => __( 'Free delivery', 'zestcart' ),
					'enterAddress' => __( 'Enter address', 'zestcart' ),
					/* translators: %s: order total. Keep the %s. */
					'placeOrder'   => __( 'Place order · %s', 'zestcart' ),
					/* translators: %s: tax amount. Keep the %s. */
					'taxIncluded'  => __( 'Prices include %s tax.', 'zestcart' ),
					/* translators: %s: amount. Keep the %s. */
					'freeBarAway'  => __( 'Add %s more for free delivery', 'zestcart' ),
					'freeBarDone'  => __( 'You’ve got free delivery', 'zestcart' ),
					'discount'     => __( 'Discount', 'zestcart' ),
					/* translators: %s: coupon codes and discount names. Keep the %s. */
					'discountOf'   => __( 'Discount (%s)', 'zestcart' ),
				),
				'drawerEmpty'         => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return empty( $s['cart']['items'] );
				},
				'freeBar'             => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['drawer']['free_bar'] ) && ! empty( $s['cart']['free_shipping'] ) && ! empty( $s['cart']['items'] );
				},
				'freeBarText'         => static function (): string {
					$s = wp_interactivity_state( 'zestcart' );
					$f = $s['cart']['free_shipping'] ?? null;
					if ( ! $f ) {
						return '';
					}
					return $f['remaining'] > 0
						/* translators: %s: amount still needed. */
						? sprintf( __( 'Add %s more for free delivery', 'zestcart' ), Money::format( (int) $f['remaining'], (string) $s['cart']['currency'] ) )
						: __( 'You’ve got free delivery', 'zestcart' );
				},
				'freeBarWidth'        => static function (): string {
					$s = wp_interactivity_state( 'zestcart' );
					$f = $s['cart']['free_shipping'] ?? null;
					return $f ? round( 100 * ( 1 - $f['remaining'] / max( 1, $f['threshold'] ) ) ) . '%' : '0%';
				},
				'hasBump'             => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['cart']['bump'] );
				},
				// Derived state, evaluated on the server so the first paint is already right.
				'isTabSelected'       => static function (): bool {
					$c = wp_interactivity_get_context();
					return isset( $c['tab'], $c['activeTab'] ) && $c['tab'] === $c['activeTab'];
				},
				'tabIndex'            => static function (): string {
					$c = wp_interactivity_get_context();
					return isset( $c['tab'], $c['activeTab'] ) && $c['tab'] === $c['activeTab'] ? '0' : '-1';
				},
				'isSelected'          => static function (): bool {
					$c = wp_interactivity_get_context();
					return isset( $c['option'], $c['value'] ) && ( ( (array) $c['selected'] )[ $c['option'] ] ?? null ) === $c['value'];
				},
				'isValueAvailable'    => static function (): bool {
					$c = wp_interactivity_get_context();
					if ( ! isset( $c['option'], $c['value'], $c['variants'] ) ) {
						return true;
					}
					foreach ( $c['variants'] as $v ) {
						if ( ! $v['available'] || ( $v['attributes'][ $c['option'] ] ?? null ) !== $c['value'] ) {
							continue;
						}
						$fits = true;
						foreach ( (array) $c['selected'] as $name => $value ) {
							if ( $name !== $c['option'] && ( $v['attributes'][ $name ] ?? null ) !== $value ) {
								$fits = false;
								break;
							}
						}
						if ( $fits ) {
							return true;
						}
					}
					return false;
				},
				'selectedValue'       => static function (): string {
					$c = wp_interactivity_get_context();
					return (string) ( ( (array) ( $c['selected'] ?? array() ) )[ $c['option'] ?? '' ] ?? '' );
				},
				'isActiveImage'       => static function (): bool {
					$c = wp_interactivity_get_context();
					$index  = (int) ( $c['index'] ?? -1 );
					$active = (int) ( $c['imageIndex'] ?? 0 );
					return $index === $active;
				},
				'cartEmpty'           => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return empty( $s['cart']['items'] );
				},
				'cartNotice'          => static function (): string {
					$s = wp_interactivity_state( 'zestcart' );
					return implode( ' ', (array) ( $s['cart']['notices'] ?? array() ) );
				},
				'orderLimitText'      => static function (): string {
					$s = wp_interactivity_state( 'zestcart' );
					return implode( ' ', (array) ( $s['cart']['order_limits'] ?? array() ) );
				},
				'orderBlocked'        => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['cart']['order_limits'] );
				},
				'lineBusy'            => static fn(): bool => false,
				'fieldValue'          => static function (): string {
					$c = wp_interactivity_get_context();
					return (string) ( ( (array) ( $c['values'] ?? array() ) )[ $c['field'] ?? '' ] ?? '' );
				},
				'fieldError'          => static function (): string {
					$c = wp_interactivity_get_context();
					return (string) ( ( (array) ( $c['errors'] ?? array() ) )[ $c['field'] ?? '' ] ?? '' );
				},
				'hasFieldError'       => static function (): bool {
					$c = wp_interactivity_get_context();
					return '' !== (string) ( ( (array) ( $c['errors'] ?? array() ) )[ $c['field'] ?? '' ] ?? '' );
				},
				'isRateSelected'      => static function (): bool {
					$c = wp_interactivity_get_context();
					$s = wp_interactivity_state( 'zestcart' );
					$selected = $s['cart']['shipping']['selected'] ?? null;
					return isset( $c['rate']['id'] ) && $selected === $c['rate']['id'];
				},
				'hasRates'            => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['cart']['shipping']['rates'] );
				},
				'shippingUnavailable' => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['cart']['shipping']['unavailable'] );
				},
				'needsAddress'        => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['cart']['needs_shipping'] ) && empty( $s['cart']['shipping']['destination'] );
				},
				'shippingText'        => static function (): string {
					$s    = wp_interactivity_state( 'zestcart' );
					$cart = $s['cart'] ?? array();
					if ( empty( $cart['shipping']['selected'] ) ) {
						return __( 'Enter address', 'zestcart' );
					}
					return $cart['totals']['shipping'] ? (string) $cart['totals_text']['shipping'] : __( 'Free', 'zestcart' );
				},
				'placeDisabled'       => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					$c = wp_interactivity_get_context();
					return ! empty( $c['busy'] ) || ! empty( $s['cart']['order_limits'] );
				},
				'placeLabel'          => static function (): string {
					$s = wp_interactivity_state( 'zestcart' );
					/* translators: %s: order total. */
					return sprintf( __( 'Place order · %s', 'zestcart' ), $s['cart']['totals_text']['total'] ?? '' );
				},
				'taxNote'             => static function (): string {
					$s = wp_interactivity_state( 'zestcart' );
					if ( empty( $s['cart']['prices_include_tax'] ) || empty( $s['cart']['totals']['tax'] ) ) {
						return '';
					}
					/* translators: %s: tax amount. */
					return sprintf( __( 'Prices include %s tax.', 'zestcart' ), $s['cart']['totals_text']['tax'] );
				},
				'hasDiscount'         => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['cart']['totals']['discount'] );
				},
				'discountLabel'       => static function (): string {
					$s     = wp_interactivity_state( 'zestcart' );
					$names = array_merge(
						array_column( array_filter( (array) ( $s['cart']['coupons'] ?? array() ), static fn( $c ) => ! empty( $c['discount'] ) ), 'code' ),
						array_column( (array) ( $s['cart']['automatic_discounts'] ?? array() ), 'label' )
					);
					/* translators: %s: coupon codes and discount names. */
					return $names ? sprintf( __( 'Discount (%s)', 'zestcart' ), implode( ', ', $names ) ) : __( 'Discount', 'zestcart' );
				},
				'discountText'        => static function (): string {
					$s = wp_interactivity_state( 'zestcart' );
					return '−' . ( $s['cart']['totals_text']['discount'] ?? '' );
				},
				'hasCoupons'          => static function (): bool {
					$s = wp_interactivity_state( 'zestcart' );
					return ! empty( $s['cart']['coupons'] );
				},
				'couponLabel'         => static function (): string {
					$c = wp_interactivity_get_context();
					$a = (array) ( $c['applied'] ?? array() );
					if ( empty( $a['discount'] ) ) {
						return ! empty( $a['free_shipping'] ) ? __( 'Free delivery', 'zestcart' ) : '';
					}
					$s = wp_interactivity_state( 'zestcart' );
					return '−' . Money::format( (int) $a['discount'], (string) ( $s['cart']['currency'] ?? '' ) );
				},
				'isMethodSelected'    => static function (): bool {
					$c = wp_interactivity_get_context();
					return ( $c['id'] ?? '' ) === ( $c['method'] ?? '' );
				},
			)
		);
	}

	/**
	 * Add-on HTML under the coupon field in the cart and checkout summaries (use points, a gift
	 * card, a note). Through Html::kses(), like every add-on HTML on the storefront.
	 *
	 * @param string               $context cart or checkout.
	 * @param array<string, mixed> $cart    The cart as the Store API returns it.
	 */
	private function summary_fields( string $context, array $cart ): string {
		/**
		 * Filters HTML shown in the cart and checkout summaries, under the coupon field.
		 *
		 * The summary is inside the `zestcart` Interactivity API store, so directives can read
		 * `state.cart` (fields you add with zestcart_store_cart stay live as the cart changes).
		 * For your own actions use your own store namespace on a wrapper element.
		 *
		 * @since 0.1.10
		 *
		 * @param string $html    HTML (empty).
		 * @param string $context cart or checkout.
		 * @param array  $cart    The cart as the Store API returns it.
		 */
		$html = trim( (string) apply_filters( 'zestcart_cart_summary_fields', '', $context, $cart ) );
		return '' === $html ? '' : '<div class="zc-summary-fields">' . \ZestCart\Support\Html::kses( $html ) . '</div>';
	}

	/**
	 * "Have a coupon?" field with the applied codes. Shared by the cart and checkout summaries.
	 * Its own <form>, so on checkout it sits outside the order form.
	 */
	private function coupon_form(): string {
		$id = wp_unique_id( 'zc-coupon-' );
		ob_start();
		?>
		<div class="zc-coupon" data-wp-context='{"couponCode":"","couponError":"","couponBusy":false,"couponOpen":false}'>
			<ul class="zc-coupon__applied" data-wp-bind--hidden="!state.hasCoupons" aria-label="<?php esc_attr_e( 'Applied coupons', 'zestcart' ); ?>">
				<template data-wp-each--applied="state.cart.coupons" data-wp-each-key="context.applied.code">
					<li class="zc-chip">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.6 2.6A2 2 0 0 0 11.2 2H4a2 2 0 0 0-2 2v7.2a2 2 0 0 0 .6 1.4l8.7 8.7a2.4 2.4 0 0 0 3.4 0l6.6-6.6a2.4 2.4 0 0 0 0-3.4z"/><circle cx="7.5" cy="7.5" r=".5" fill="currentColor"/></svg>
						<span class="zc-chip__code" data-wp-text="context.applied.code"></span>
						<span class="zc-chip__amount" data-wp-text="state.couponLabel"></span>
						<button type="button" data-wp-on--click="actions.removeCoupon" aria-label="<?php esc_attr_e( 'Remove coupon', 'zestcart' ); ?>">×</button>
					</li>
				</template>
			</ul>
			<button type="button" class="zc-coupon__toggle" data-wp-bind--hidden="context.couponOpen" data-wp-on--click="actions.openCoupon"><?php esc_html_e( 'Have a coupon code?', 'zestcart' ); ?></button>
			<form method="post" action="" class="zc-coupon__form" data-wp-bind--hidden="!context.couponOpen" data-wp-on--submit="actions.applyCoupon" novalidate hidden>
				<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Coupon code', 'zestcart' ); ?></label>
				<div class="zc-coupon__row">
					<input id="<?php echo esc_attr( $id ); ?>" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="50" placeholder="<?php esc_attr_e( 'Coupon code', 'zestcart' ); ?>" data-wp-bind--value="context.couponCode" data-wp-on--input="actions.typeCoupon" data-wp-bind--aria-invalid="context.couponError" aria-describedby="<?php echo esc_attr( $id ); ?>-error">
					<button type="submit" class="wp-element-button" data-wp-bind--disabled="context.couponBusy"><?php esc_html_e( 'Apply', 'zestcart' ); ?></button>
				</div>
				<p class="zc-field__error" id="<?php echo esc_attr( $id ); ?>-error" role="alert" data-wp-text="context.couponError"></p>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Adds display strings to a Store API cart (store.js does the same after updates).
	 *
	 * @param array<string, mixed> $cart Cart.
	 * @return array<string, mixed>
	 */
	public static function decorate_cart( array $cart ): array {
		$currency = (string) $cart['currency'];
		foreach ( $cart['items'] as $i => $item ) {
			$cart['items'][ $i ]['unit_text']  = Money::format( (int) $item['unit_price'], $currency );
			$cart['items'][ $i ]['total_text'] = Money::format( (int) $item['line_total'], $currency );
		}
		$cart['totals_text'] = array_map( static fn( $v ) => Money::format( (int) $v, $currency ), $cart['totals'] );
		if ( ! empty( $cart['bump'] ) ) {
			$cart['bump']['price_text'] = Money::format( (int) $cart['bump']['unit_price'], $currency );
		}
		foreach ( $cart['shipping']['rates'] ?? array() as $i => $rate ) {
			$cart['shipping']['rates'][ $i ]['cost_text'] = $rate['cost'] ? Money::format( (int) $rate['cost'], $currency ) : __( 'Free', 'zestcart' );
		}
		foreach ( $cart['tax_lines'] ?? array() as $i => $t ) {
			$cart['tax_lines'][ $i ]['label']       = sprintf( '%s (%s%%)', $t['name'], rtrim( rtrim( number_format( (float) $t['rate'], 4, '.', '' ), '0' ), '.' ) );
			$cart['tax_lines'][ $i ]['amount_text'] = Money::format( (int) $t['amount'], $currency );
		}
		return $cart;
	}
}
