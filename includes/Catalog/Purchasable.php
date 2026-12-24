<?php
/**
 * What exactly a shopper can buy.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a product (and variant) into a buyable line: current price, name,
 * stock limit. The cart and checkout both use this, so a shopper can never
 * buy something the store wouldn't sell at the price shown.
 */
final class Purchasable {

	/**
	 * Product storage.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * Per-request cache of loaded products.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param ProductRepository $products Storage.
	 */
	public function __construct( ProductRepository $products ) {
		$this->products = $products;
		// A product edited during this request (by an add-on, a test) is read again.
		add_action( 'zestcart_product_saved', array( $this, 'flush' ), 10, 0 );
	}

	/**
	 * Resolves one line.
	 *
	 * @param int      $product_id Product ID.
	 * @param int|null $variant_id Variant ID for variable products.
	 * @return array<string, mixed> Line data. `error` is a shopper-facing message when it can't be bought.
	 */
	public function resolve( int $product_id, ?int $variant_id ): array {
		if ( ! array_key_exists( $product_id, $this->cache ) ) {
			$this->cache[ $product_id ] = $this->products->find( $product_id );
		}
		$p = $this->cache[ $product_id ];

		$line = array(
			'product_id'     => $product_id,
			'variant_id'     => null,
			'name'           => $p['name'] ?? __( 'Unavailable product', 'zestcart' ),
			'slug'           => $p['slug'] ?? '',
			'variant_label'  => '',
			'sku'            => $p['sku'] ?? null,
			'unit_price'     => 0,
			'max_quantity'   => null,
			// Minimum, maximum per order and pack size: see QuantityRules.
			'quantity'       => QuantityRules::normalise( null, null, null ),
			// Left out of the store's order amount and item count limits.
			'limits_exempt'  => ! empty( $p['order_limits_exempt'] ),
			'needs_shipping' => false,
			'tax_class'      => $p['tax_class'] ?? 'standard',
			'weight'         => (float) ( $p['weight'] ?? 0 ),
			// Length, width, height of one unit in the store's dimension unit; 0 when not set.
			'dimensions'     => array( (float) ( $p['length'] ?? 0 ), (float) ( $p['width'] ?? 0 ), (float) ( $p['height'] ?? 0 ) ),
			'shipping_class' => (string) ( $p['shipping_class'] ?? '' ),
			'image'          => $p['image']['url'] ?? null,
			'subscription'   => ! empty( $p['subscription']['enabled'] ) ? $p['subscription'] : null,
			'error'          => null,
		);

		if ( ! $p || 'active' !== $p['status'] ) {
			$line['error'] = __( 'This product is no longer available.', 'zestcart' );
			return $line;
		}
		if ( 'external' === $p['type'] ) {
			$line['error'] = __( 'This product is sold on another site.', 'zestcart' );
			return $line;
		}

		$line['needs_shipping'] = empty( $p['digital'] ); // Digital products, and variants delivered as downloads, don't ship.

		if ( 'variable' === $p['type'] ) {
			$variant = null;
			foreach ( $p['variants'] as $v ) {
				if ( $v['id'] === $variant_id ) {
					$variant = $v;
					break;
				}
			}
			if ( ! $variant ) {
				$line['error'] = __( 'Choose an option for this product.', 'zestcart' );
				return $line;
			}
			$line['variant_id'] = $variant['id'];
			// Shown as the shopper sees the options: a translation plugin may set `option_labels`.
			$labels                = (array) ( $p['option_labels'] ?? array() );
			$line['variant_label'] = implode( ' / ', array_map( static fn( $v ) => (string) ( $labels[ (string) $v ] ?? $v ), array_values( $variant['attributes'] ) ) );
			$line['sku']           = $variant['sku'] ?? $p['sku'];
			$line['unit_price']    = (int) $variant['price'];
			if ( null !== ( $variant['weight'] ?? null ) ) {
				$line['weight'] = (float) $variant['weight']; // A variant's own weight wins (a bigger size weighs more).
			}
			$stock_owner      = $variant + array( 'allow_backorders' => $p['allow_backorders'] );
			$line['quantity'] = QuantityRules::for( $p, $variant );
		} else {
			if ( null === $p['price'] ) {
				$line['error'] = __( 'This product has no price yet.', 'zestcart' );
				return $line;
			}
			$line['unit_price'] = (int) $p['price'];
			$stock_owner        = $p;
			$line['quantity']   = QuantityRules::for( $p );
		}

		if ( $stock_owner['manage_stock'] ) {
			if ( ! $stock_owner['allow_backorders'] ) {
				$line['max_quantity'] = max( 0, (int) $stock_owner['stock_quantity'] );
				if ( 0 === $line['max_quantity'] ) {
					$line['error'] = __( 'Out of stock.', 'zestcart' );
				}
			}
		} elseif ( 'out_of_stock' === $stock_owner['stock_status'] ) {
			$line['error'] = __( 'Out of stock.', 'zestcart' );
		}
		// Fewer left than the smallest quantity it's sold in.
		if ( ! $line['error'] && null !== $line['max_quantity'] && null === QuantityRules::fit( 0, $line['quantity'], QuantityRules::ceiling( $line['quantity'], $line['max_quantity'] ) ) ) {
			$line['error'] = __( 'Not enough left in stock.', 'zestcart' );
		}

		/**
		 * Filters a resolved cart line (e.g. to apply member pricing).
		 *
		 * @param array $line Line data.
		 * @param array $p    Product.
		 */
		return apply_filters( 'zestcart_purchasable_line', $line, $p );
	}

	/**
	 * Forgets cached products (after stock changes).
	 */
	public function flush(): void {
		$this->cache = array();
	}
}
