<?php
/**
 * Email: New review.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To you, when a customer reviews a product. Placeholders: {store_name}, {product_name}, {rating}.
 * Trigger details ($args): review, product.
 */
final class NewReview extends Email {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'new_review';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'New review', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To you, when a customer reviews a product. Says whether it’s waiting for you to approve it.', 'zestcart' );
	}

	/**
	 * To the store.
	 */
	public function to_admin(): bool {
		return true;
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'New {rating}-star review of {product_name}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'New review of {product_name}', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return '';
	}

	/**
	 * Fields, with this email's placeholders in the help text.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		return array_values(
			array_filter(
				array_map(
					static function ( array $f ): array {
						if ( 'subject' === $f['key'] ) {
							/* translators: %s: placeholders. */
							$f['help'] = sprintf( __( 'You can use %s.', 'zestcart' ), '{store_name}, {product_name}, {rating}' );
						}
						return $f;
					},
					parent::fields()
				),
				static fn( array $f ): bool => 'intro' !== $f['key']
			)
		);
	}

	/**
	 * Builds the message. The order argument is unused (a review isn't about an order).
	 *
	 * @param array<string, mixed> $order Unused.
	 * @param array<string, mixed> $args  review, product.
	 * @return array{subject: string, html: string, text: string}
	 */
	public function build( array $order, array $args = array() ): array {
		$s       = $this->settings();
		$t       = new Template();
		$review  = (array) ( $args['review'] ?? array() );
		$product = (array) ( $args['product'] ?? array() );
		$rating  = (int) ( $review['rating'] ?? 0 );
		$fill    = fn( string $text ): string => strtr(
			$text,
			array(
				'{store_name}'   => (string) zestcart()->settings->get( 'store_name' ),
				'{product_name}' => (string) ( $product['name'] ?? '' ),
				'{rating}'       => (string) $rating,
			)
		);
		$stars   = str_repeat( '★', $rating ) . str_repeat( '☆', 5 - $rating );
		$waiting = 'pending' === ( $review['status'] ?? '' );
		/* translators: 1: reviewer name, 2: their email. */
		$by    = sprintf( __( 'By %1$s (%2$s)', 'zestcart' ), (string) ( $review['author_name'] ?? '' ), (string) ( $review['author_email'] ?? '' ) );
		$by   .= ! empty( $review['verified'] ) ? ' · ' . __( 'Verified buyer', 'zestcart' ) : '';
		$body  = $t->paragraph( $waiting ? __( 'It’s waiting for you to approve it before it shows in your store.', 'zestcart' ) : __( 'It’s already showing in your store.', 'zestcart' ) );
		$body .= $t->paragraph( $stars . ( '' !== (string) ( $review['title'] ?? '' ) ? ' — ' . (string) $review['title'] : '' ) );
		$body .= $t->paragraph( (string) ( $review['body'] ?? '' ) );
		$body .= $t->paragraph( $by );
		$body .= $t->button( admin_url( 'admin.php?page=zestcart-products&section=reviews' . ( $waiting ? '&status=pending' : '' ) ), $waiting ? __( 'Review it', 'zestcart' ) : __( 'See reviews', 'zestcart' ) );
		$html  = $t->layout( $fill( (string) $s['heading'] ), $body, $waiting ? __( 'A review is waiting for approval.', 'zestcart' ) : '' );
		return array(
			'subject' => $fill( (string) $s['subject'] ),
			'html'    => $html,
			'text'    => Template::to_text( $html ),
		);
	}
}
