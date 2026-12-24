<?php
/**
 * Shortcodes: the storefront blocks for classic themes, page builders and anywhere else a block
 * can't go. Each one renders the matching block, so the markup, styling and behaviour are the same.
 *
 * [zestcart_cart] [zestcart_checkout] [zestcart_my_account] [zestcart_mini_cart] [zestcart_currency_switcher]
 * [zestcart_products category="" tag="" brand="" limit="12" columns="3" orderby="created_at|name|price" show_categories="no"]
 * [zestcart_product id="" sku="" slug=""]
 * [zestcart_add_to_cart id="" sku="" slug="" show_price="yes"]
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Frontend;

use ZestCart\Catalog\ProductRepository;
use ZestCart\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the shortcodes.
 */
final class Shortcodes {

	/**
	 * Storefront renderer.
	 *
	 * @var Blocks
	 */
	private Blocks $blocks;

	/**
	 * Products.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * Constructor.
	 *
	 * @param Blocks            $blocks   Storefront renderer.
	 * @param ProductRepository $products Products.
	 */
	public function __construct( Blocks $blocks, ProductRepository $products ) {
		$this->blocks   = $blocks;
		$this->products = $products;
	}

	/**
	 * Hooks in.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register' ), 20 ); // After the blocks (priority 10).
	}

	/**
	 * Every shortcode and what renders it.
	 *
	 * @return array<string, mixed> Tag => callback (a filter may hand back anything, so register() checks).
	 */
	public function shortcodes(): array {
		$block = fn( string $name ) => fn() => $this->block( $name );
		$list  = array(
			'zestcart_cart'              => $block( 'cart' ),
			'zestcart_checkout'          => $block( 'checkout' ),
			'zestcart_my_account'        => $block( 'account' ),
			'zestcart_mini_cart'         => $block( 'mini-cart' ),
			'zestcart_currency_switcher' => $block( 'currency-switcher' ),
			'zestcart_products'          => array( $this, 'products' ),
			'zestcart_product'           => array( $this, 'product' ),
			'zestcart_add_to_cart'       => array( $this, 'add_to_cart' ),
		);
		/**
		 * Filters ZestCart's shortcodes before they are registered: add your own, or remove one.
		 *
		 * @param array<string, callable> $list Shortcode tag => callback (receives the attributes).
		 */
		return (array) apply_filters( 'zestcart_shortcodes', $list );
	}

	/**
	 * Registers them.
	 */
	public function register(): void {
		foreach ( $this->shortcodes() as $tag => $callback ) {
			if ( is_callable( $callback ) ) {
				// Whatever renders it (an add-on's callback included), the HTML is escaped on the way out.
				add_shortcode(
					(string) $tag,
					static fn( $atts = array(), $content = null, $name = '' ): string => Html::kses( (string) call_user_func( $callback, $atts, $content, $name ) )
				);
			}
		}
	}

	/**
	 * [zestcart_products]: a product grid.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 */
	public function products( $atts ): string {
		$a       = shortcode_atts(
			array(
				'category'        => '',
				'tag'             => '',
				'brand'           => '',
				'limit'           => '12',
				'columns'         => '3',
				'orderby'         => 'created_at',
				'show_categories' => 'no',
			),
			(array) $atts,
			'zestcart_products'
		);
		$orderby = in_array( $a['orderby'], array( 'created_at', 'name', 'price' ), true ) ? $a['orderby'] : 'created_at';
		return $this->block(
			'product-grid',
			array(
				'category'       => sanitize_title( $a['category'] ),
				'tag'            => sanitize_title( $a['tag'] ),
				'brand'          => sanitize_title( $a['brand'] ),
				'perPage'        => max( 1, min( 48, (int) $a['limit'] ) ),
				'columns'        => max( 1, min( 6, (int) $a['columns'] ) ),
				'orderBy'        => $orderby,
				'showCategories' => self::yes( $a['show_categories'] ),
				'ignorePage'     => true, // Shows what the attributes ask for, not the page it's on.
			)
		);
	}

	/**
	 * [zestcart_product]: a whole product (images, price, options, Add to cart, description).
	 *
	 * @param array<string, string>|string $atts Attributes.
	 */
	public function product( $atts ): string {
		$p = $this->find( (array) $atts, 'zestcart_product' );
		return $p ? $this->block( 'product', array( 'productId' => (int) $p['id'] ) ) : '';
	}

	/**
	 * [zestcart_add_to_cart]: price, options (for a product with variants) and the Add to cart button.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 */
	public function add_to_cart( $atts ): string {
		$atts = (array) $atts;
		$p    = $this->find( $atts, 'zestcart_add_to_cart' );
		if ( ! $p ) {
			return '';
		}
		$this->enqueue();
		$out = '';
		if ( self::yes( (string) ( $atts['show_price'] ?? 'yes' ) ) ) {
			$out .= $this->blocks->product_part( 'price', $p );
		}
		if ( 'variable' === ( $p['type'] ?? '' ) ) {
			$out .= $this->blocks->product_part( 'options', $p );
		}
		$out .= $this->blocks->product_part( 'add_to_cart', $p );
		return Html::kses( '<div class="zc-product zc-add-to-cart">' . $out . '</div>' );
	}

	/**
	 * Renders a ZestCart block the way the block editor would.
	 *
	 * @param string               $name  Block name without "zestcart/".
	 * @param array<string, mixed> $attrs Attributes.
	 */
	private function block( string $name, array $attrs = array() ): string {
		// The block's render callback escapes its output (Blocks::register()).
		return render_block(
			array(
				'blockName'    => 'zestcart/' . $name,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	/**
	 * The product an id, sku or slug attribute names, if it's on sale.
	 *
	 * @param array<string, string> $atts Attributes.
	 * @param string                $tag  Shortcode tag.
	 * @return array<string, mixed>|null
	 */
	private function find( array $atts, string $tag ): ?array {
		$a = shortcode_atts(
			array(
				'id'   => '',
				'sku'  => '',
				'slug' => '',
			),
			$atts,
			$tag
		);
		$p = null;
		if ( (int) $a['id'] > 0 ) {
			$p = $this->products->find( (int) $a['id'] );
		} elseif ( '' !== $a['sku'] ) {
			$owner = $this->products->find_by_sku( sanitize_text_field( $a['sku'] ) );
			$p     = $owner ? $this->products->find( (int) $owner['product_id'] ) : null;
		} elseif ( '' !== $a['slug'] ) {
			$p = $this->products->find_by_slug( sanitize_title( $a['slug'] ) );
		}
		return $p && 'active' === ( $p['status'] ?? '' ) ? $p : null;
	}

	/**
	 * Loads the storefront stylesheet and script (render_block does this for whole blocks).
	 */
	private function enqueue(): void {
		wp_enqueue_style( 'zestcart-store' );
		wp_enqueue_script_module( '@zestcart/store' );
	}

	/**
	 * "yes", "true", "1" or "on".
	 *
	 * @param string $value Attribute value.
	 */
	private static function yes( string $value ): bool {
		return in_array( strtolower( trim( $value ) ), array( 'yes', 'true', '1', 'on' ), true );
	}
}
