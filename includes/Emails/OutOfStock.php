<?php
/**
 * Email: Out of stock.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To you, when a product sells out.
 */
final class OutOfStock extends StockEmail {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'out_of_stock';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Out of stock', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To you, when a product sells out.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Sold out: {product_name}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( '{product_name} is sold out', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( '{product_name} just sold out and can’t be bought until you add stock.', 'zestcart' );
	}
}
