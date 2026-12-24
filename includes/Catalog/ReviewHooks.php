<?php
/**
 * Review housekeeping: deleting a product's reviews with it, the "new review" email,
 * and WordPress's personal data export and erase tools (Tools → Export/Erase Personal Data).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks for reviews.
 */
final class ReviewHooks {

	/**
	 * Reviews.
	 *
	 * @var ReviewRepository
	 */
	private ReviewRepository $reviews;

	/**
	 * Constructor.
	 *
	 * @param ReviewRepository $reviews Reviews.
	 */
	public function __construct( ReviewRepository $reviews ) {
		$this->reviews = $reviews;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'zestcart_product_deleted', array( $this->reviews, 'delete_for_product' ) );
		add_action( 'zestcart_review_submitted', array( $this, 'notify' ), 10, 2 );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'eraser' ) );
	}

	/**
	 * Emails the store about a new review.
	 *
	 * @param array<string, mixed> $review  Review.
	 * @param array<string, mixed> $product Product.
	 */
	public function notify( array $review, array $product ): void {
		$email = zestcart()->emails->get( 'new_review' );
		if ( ! $email || ! $email->enabled() ) {
			return;
		}
		$args = array(
			'review'  => $review,
			'product' => $product,
		);
		$send = static function () use ( $email, $args ): void {
			zestcart()->emails->send( $email->recipients( array() ), $email->build( array(), $args ), (string) $args['review']['author_email'] );
		};
		if ( apply_filters( 'zestcart_defer_emails', true ) ) {
			add_action( 'shutdown', $send, 2 );
		} else {
			$send();
		}
	}

	/**
	 * Registers the reviews exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function exporter( array $exporters ): array {
		$exporters['zestcart-reviews'] = array(
			'exporter_friendly_name' => __( 'ZestCart product reviews', 'zestcart' ),
			'callback'               => function ( string $email ): array {
				$data = array();
				foreach ( $this->reviews->by_email( $email ) as $r ) {
					$data[] = array(
						'group_id'    => 'zestcart-reviews',
						'group_label' => __( 'Product reviews', 'zestcart' ),
						'item_id'     => 'zestcart-review-' . $r['id'],
						'data'        => array(
							array(
								'name'  => __( 'Product', 'zestcart' ),
								'value' => $r['product_name'],
							),
							array(
								'name'  => __( 'Rating', 'zestcart' ),
								'value' => $r['rating'] . '/5',
							),
							array(
								'name'  => __( 'Title', 'zestcart' ),
								'value' => $r['title'],
							),
							array(
								'name'  => __( 'Review', 'zestcart' ),
								'value' => $r['body'],
							),
							array(
								'name'  => __( 'Name shown', 'zestcart' ),
								'value' => $r['author_name'],
							),
							array(
								'name'  => __( 'Written', 'zestcart' ),
								'value' => $r['created_at'],
							),
						),
					);
				}
				return array(
					'data' => $data,
					'done' => true,
				);
			},
		);
		return $exporters;
	}

	/**
	 * Registers the reviews eraser: the reviews stay, without the name and email.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function eraser( array $erasers ): array {
		$erasers['zestcart-reviews'] = array(
			'eraser_friendly_name' => __( 'ZestCart product reviews', 'zestcart' ),
			'callback'             => function ( string $email ): array {
				$n = $this->reviews->anonymise( $email );
				return array(
					'items_removed'  => $n > 0,
					'items_retained' => false,
					/* translators: %d: number of reviews. */
					'messages'       => $n ? array( sprintf( _n( '%d review kept, shown as Anonymous.', '%d reviews kept, shown as Anonymous.', $n, 'zestcart' ), $n ) ) : array(),
					'done'           => true,
				);
			},
		);
		return $erasers;
	}
}
