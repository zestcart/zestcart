<?php
/**
 * Email: Low stock.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To you, when a product’s stock drops to its low-stock level (default 5).
 */
final class LowStock extends StockEmail {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'low_stock';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Low stock', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To you, when a product’s stock drops to its low-stock level (default 5).', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Low stock: {product_name} ({stock} left)', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( '{product_name} is running low', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Only {stock} left of {product_name}. Restock soon so it doesn’t sell out.', 'zestcart' );
	}
}
