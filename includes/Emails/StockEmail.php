<?php
/**
 * Base for stock alerts (about a product, not an order).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Stock alerts go to the store. Placeholders: {store_name}, {product_name}, {stock}.
 * Trigger details ($args): product_name, sku, stock, edit_url.
 */
abstract class StockEmail extends Email {

	/**
	 * To the store.
	 */
	public function to_admin(): bool {
		return true;
	}

	/**
	 * Fields, with this email's placeholders in the help text.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		return array_map(
			static function ( array $f ): array {
				if ( 'subject' === $f['key'] ) {
					/* translators: %s: placeholders. */
					$f['help'] = sprintf( __( 'You can use %s.', 'zestcart' ), '{store_name}, {product_name}, {stock}' );
				}
				if ( 'intro' === $f['key'] ) {
					$f['help'] = '';
				}
				return $f;
			},
			parent::fields()
		);
	}

	/**
	 * Builds the alert. The order argument is unused (stock alerts aren't about an order).
	 *
	 * @param array<string, mixed> $order Unused.
	 * @param array<string, mixed> $args  product_name, sku, stock, edit_url.
	 * @return array{subject: string, html: string, text: string}
	 */
	public function build( array $order, array $args = array() ): array {
		$s     = $this->settings();
		$t     = new Template();
		$fill  = fn( string $text ): string => strtr(
			$text,
			array(
				'{store_name}'   => (string) zestcart()->settings->get( 'store_name' ),
				'{product_name}' => (string) ( $args['product_name'] ?? '' ),
				'{stock}'        => (string) (int) ( $args['stock'] ?? 0 ),
			)
		);
		$intro = $fill( (string) $s['intro'] );
		$body  = $t->paragraph( $intro );
		if ( '' !== (string) ( $args['sku'] ?? '' ) ) {
			/* translators: %s: SKU. */
			$body .= $t->paragraph( sprintf( __( 'SKU: %s', 'zestcart' ), (string) $args['sku'] ) );
		}
		$body .= $t->button( (string) ( $args['edit_url'] ?? admin_url( 'admin.php?page=zestcart-products' ) ), __( 'Update stock', 'zestcart' ) );
		$html  = $t->layout( $fill( (string) $s['heading'] ), $body, $intro );
		return array(
			'subject' => $fill( (string) $s['subject'] ),
			'html'    => $html,
			'text'    => Template::to_text( $html ),
		);
	}
}
