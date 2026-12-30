<?php
/**
 * Product reviews: zestcart_reviews, plus each product's average rating and review count
 * (kept on zestcart_products so lists can show and sort by them without a join).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use ZestCart\Support\Sql;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, writes and moderates reviews. Available to add-ons as zestcart()->reviews.
 */
final class ReviewRepository {

	public const STATUSES = array( 'pending', 'approved', 'rejected' );

	/** Order statuses that count as having bought a product. */
	public const BOUGHT = array( 'processing', 'completed' );

	/**
	 * Prefixed table name.
	 *
	 * @param string $name Name without the prefixes, such as "products".
	 */
	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'zestcart_' . $name;
	}

	// ── Reading ────────────────────────────────────────────────────────

	/**
	 * One review, or null.
	 *
	 * @param int $id Review ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$t = self::table( 'reviews' );
		$p = self::table( 'products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT r.*, p.name AS product_name, p.slug AS product_slug FROM {$t} r LEFT JOIN {$p} p ON p.id = r.product_id WHERE r.id = %d", $id ), ARRAY_A );
		return $row ? $this->hydrate( $row, true ) : null;
	}

	/**
	 * Paged reviews.
	 *
	 * @param array<string, mixed> $args product_id, status ('any' or one of STATUSES), rating, verified, search, page, per_page, order (newest|oldest|highest|lowest).
	 * @return array{items: array<int, array<string, mixed>>, total: int, counts: array<string, int>}
	 */
	public function list( array $args ): array {
		global $wpdb;
		$t      = self::table( 'reviews' );
		$p      = self::table( 'products' );
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['product_id'] ) ) {
			$where[]  = 'r.product_id = %d';
			$params[] = (int) $args['product_id'];
		}
		$base_where  = $where;
		$base_params = $params;

		$status = (string) ( $args['status'] ?? 'any' );
		if ( in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'r.status = %s';
			$params[] = $status;
		}
		$rating = (int) ( $args['rating'] ?? 0 );
		if ( $rating >= 1 && $rating <= 5 ) {
			$where[]  = 'r.rating = %d';
			$params[] = $rating;
		}
		if ( ! empty( $args['verified'] ) ) {
			$where[] = 'r.verified = 1';
		}
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(r.title LIKE %s OR r.body LIKE %s OR r.author_name LIKE %s OR r.author_email LIKE %s OR p.name LIKE %s)';
			$params  = array_merge( $params, array( $like, $like, $like, $like, $like ) );
		}

		$orders   = array(
			'newest'  => 'r.created_at DESC, r.id DESC',
			'oldest'  => 'r.created_at ASC, r.id ASC',
			'highest' => 'r.rating DESC, r.created_at DESC',
			'lowest'  => 'r.rating ASC, r.created_at DESC',
		);
		$order    = $orders[ (string) ( $args['order'] ?? 'newest' ) ] ?? $orders['newest'];
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$sql_w    = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names and ORDER BY are whitelisted; values are prepared (the placeholders vary with the filters).
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, p.name AS product_name, p.slug AS product_slug FROM {$t} r LEFT JOIN {$p} p ON p.id = r.product_id WHERE {$sql_w} ORDER BY {$order} LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			),
			ARRAY_A
		);
		$count = "SELECT COUNT(*) FROM {$t} r LEFT JOIN {$p} p ON p.id = r.product_id WHERE {$sql_w}";
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count, $params ) ) : $wpdb->get_var( $count ) );
		$cw    = implode( ' AND ', $base_where );
		$csql  = "SELECT r.status, COUNT(*) AS n FROM {$t} r WHERE {$cw} GROUP BY r.status";
		$crows = $base_params ? $wpdb->get_results( $wpdb->prepare( $csql, $base_params ), ARRAY_A ) : $wpdb->get_results( $csql, ARRAY_A );
		// phpcs:enable

		$counts = array_fill_keys( self::STATUSES, 0 );
		foreach ( $crows ?: array() as $c ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$counts[ $c['status'] ] = (int) $c['n'];
		}
		$counts['any'] = array_sum( $counts );

		return array(
			'items'  => array_map( fn( $r ) => $this->hydrate( $r, true ), $rows ?: array() ), // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			'total'  => $total,
			'counts' => $counts,
		);
	}

	/**
	 * Approved reviews of a product for shoppers: no email addresses.
	 *
	 * @param int $product_id Product.
	 * @param int $page       Page.
	 * @param int $per_page   Per page.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public function published( int $product_id, int $page = 1, int $per_page = 10 ): array {
		$list = $this->list(
			array(
				'product_id' => $product_id,
				'status'     => 'approved',
				'page'       => $page,
				'per_page'   => $per_page,
			)
		);
		return array(
			'items' => array_map( fn( $r ) => $this->public_view( $r ), $list['items'] ),
			'total' => $list['total'],
		);
	}

	/**
	 * Average, count and how many reviews gave each star (approved only).
	 *
	 * @param int $product_id Product.
	 * @return array{average: float|null, count: int, stars: array<int, int>}
	 */
	public function summary( int $product_id ): array {
		global $wpdb;
		$t = self::table( 'reviews' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT rating, COUNT(*) AS n FROM {$t} WHERE product_id = %d AND status = 'approved' GROUP BY rating", $product_id ), ARRAY_A );
		$stars = array_fill_keys( array( 5, 4, 3, 2, 1 ), 0 );
		$sum   = 0;
		foreach ( $rows ?: array() as $r ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			$stars[ (int) $r['rating'] ] = (int) $r['n'];
			$sum                        += (int) $r['rating'] * (int) $r['n'];
		}
		$count = array_sum( $stars );
		return array(
			'average' => $count ? round( $sum / $count, 2 ) : null,
			'count'   => $count,
			'stars'   => $stars,
		);
	}

	/**
	 * Whether this person bought the product (a paid order with it, by their account or email).
	 *
	 * @param int    $product_id Product.
	 * @param string $email      Email.
	 * @param int    $user_id    WordPress user, or 0.
	 */
	public function has_bought( int $product_id, string $email, int $user_id = 0 ): bool {
		global $wpdb;
		$orders    = self::table( 'orders' );
		$items     = self::table( 'order_items' );
		$customers = self::table( 'customers' );
		$statuses  = Sql::marks( self::BOUGHT, '%s' );
		// For a signed-in reviewer the orders must belong to the customer record they own *and have
		// confirmed*. Matching `o.email` here would hand the badge back to whoever registered with
		// the buyer's address; `claimed_at` is what says the address was actually proved.
		$who = $user_id
			? $wpdb->prepare( "o.customer_id IN (SELECT id FROM {$customers} WHERE user_id = %d AND claimed_at IS NOT NULL)", $user_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->prepare( 'o.email = %s', $email );
		if ( '' === $email && ! $user_id ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $who is prepared above; the statuses are placeholders.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$orders} o JOIN {$items} i ON i.order_id = o.id WHERE i.product_id = %d AND o.status IN ({$statuses}) AND {$who} LIMIT 1", array_merge( array( $product_id ), Sql::values( self::BOUGHT, '%s' ) ) ) );
	}

	// ── Writing ────────────────────────────────────────────────────────

	/**
	 * A shopper's review: checks who may review, whether they already did, and whether it's
	 * published straight away (Settings → Reviews).
	 *
	 * @param int                  $product_id Product.
	 * @param array<string, mixed> $input      rating, title, body, and name + email for guests.
	 * @param int                  $user_id    Signed-in user, or 0.
	 * @return array<string, mixed>|WP_Error The saved review (status tells whether it's live).
	 */
	public function submit( int $product_id, array $input, int $user_id = 0 ) {
		$settings = zestcart()->settings;
		$product  = zestcart()->products->find( $product_id );
		if ( ! $settings->get( 'reviews_enabled' ) || ! $product || 'active' !== $product['status'] ) {
			return new WP_Error( 'zestcart_reviews_closed', __( 'Reviews are closed for this product.', 'zestcart' ), array( 'status' => 403 ) );
		}

		$errors = array();
		$user   = $user_id ? get_userdata( $user_id ) : false;
		$name   = $user ? (string) $user->display_name : trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
		$email  = $user ? (string) $user->user_email : sanitize_email( (string) ( $input['email'] ?? '' ) );
		$rating = (int) ( $input['rating'] ?? 0 );
		$title  = trim( sanitize_text_field( (string) ( $input['title'] ?? '' ) ) );
		$body   = trim( sanitize_textarea_field( (string) ( $input['body'] ?? '' ) ) );

		if ( $rating < 1 || $rating > 5 ) {
			$errors['rating'] = __( 'Choose a rating from 1 to 5 stars.', 'zestcart' );
		}
		if ( mb_strlen( $body ) < 10 ) {
			$errors['body'] = __( 'Write a few words about the product (at least 10 characters).', 'zestcart' );
		} elseif ( mb_strlen( $body ) > 5000 ) {
			$errors['body'] = __( 'Keep your review under 5,000 characters.', 'zestcart' );
		}
		if ( '' === $name ) {
			$errors['name'] = __( 'Enter your name.', 'zestcart' );
		}
		if ( ! is_email( $email ) ) {
			$errors['email'] = __( 'Enter a valid email address. It isn’t shown with your review.', 'zestcart' );
		}
		if ( $errors ) {
			return self::invalid( $errors );
		}

		// A guest types the email themselves, and an email address proves nothing: anyone who knows
		// a buyer's address could otherwise take their "verified buyer" badge, skip the buyers-only
		// rule and — with approval set to "verified" — publish a review in their name. Verified
		// status needs a signed-in account whose confirmed record holds the order.
		$verified = $user_id ? $this->has_bought( $product_id, $email, $user_id ) : false;
		if ( 'buyers' === $settings->get( 'reviews_who' ) && ! $verified ) {
			return new WP_Error( 'zestcart_reviews_buyers_only', __( 'Only customers who bought this product can review it. Log in with the account you ordered with, and confirm its email address if asked.', 'zestcart' ), array( 'status' => 403 ) );
		}
		if ( $this->already_reviewed( $product_id, $email, $user_id, $verified ) ) {
			return new WP_Error( 'zestcart_review_exists', __( 'You’ve already reviewed this product. Thank you!', 'zestcart' ), array( 'status' => 409 ) );
		}

		$approval = (string) $settings->get( 'reviews_approval' );
		$status   = ( 'auto' === $approval || ( 'verified' === $approval && $verified ) ) ? 'approved' : 'pending';
		/**
		 * Filters a new review's status before it's saved ('pending' holds it for you to check).
		 *
		 * @param string $status     'approved' or 'pending'.
		 * @param array  $review     rating, title, body, author_name, author_email, verified.
		 * @param int    $product_id Product.
		 */
		$status = (string) apply_filters(
			'zestcart_review_status',
			$status,
			compact( 'rating', 'title', 'body', 'verified' ) + array(
				'author_name'  => $name,
				'author_email' => $email,
			),
			$product_id
		);
		$status = in_array( $status, self::STATUSES, true ) ? $status : 'pending';

		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert(
			self::table( 'reviews' ),
			array(
				'product_id'   => $product_id,
				'user_id'      => $user_id ? $user_id : null,
				'author_name'  => mb_substr( $name, 0, 100 ),
				'author_email' => mb_substr( strtolower( $email ), 0, 190 ),
				'rating'       => $rating,
				'title'        => mb_substr( $title, 0, 150 ),
				'body'         => $body,
				'status'       => $status,
				'verified'     => (int) $verified,
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		if ( ! $ok ) {
			return new WP_Error( 'zestcart_db_error', __( 'Your review could not be saved. Please try again.', 'zestcart' ), array( 'status' => 500 ) );
		}
		$id = (int) $wpdb->insert_id;
		if ( 'approved' === $status ) {
			$this->refresh_rating( $product_id );
		}
		$review = (array) $this->find( $id );

		/**
		 * Fires after a shopper submits a review.
		 *
		 * @param array $review  Review (status 'approved' or 'pending').
		 * @param array $product Product.
		 */
		do_action( 'zestcart_review_submitted', $review, $product );
		return $review;
	}

	/**
	 * Saves a review from another system as it was (no checks, no emails). Call
	 * refresh_rating() for the product afterwards.
	 *
	 * @param array<string, mixed> $r product_id, user_id, author_name, author_email, rating, title, body, status, verified, reply, created_at.
	 * @return int Review ID, or 0.
	 */
	public function import( array $r ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert(
			self::table( 'reviews' ),
			array(
				'product_id'   => (int) $r['product_id'],
				'user_id'      => ! empty( $r['user_id'] ) ? (int) $r['user_id'] : null,
				'author_name'  => mb_substr( (string) $r['author_name'], 0, 100 ),
				'author_email' => mb_substr( strtolower( (string) $r['author_email'] ), 0, 190 ),
				'rating'       => max( 1, min( 5, (int) $r['rating'] ) ),
				'title'        => mb_substr( (string) ( $r['title'] ?? '' ), 0, 150 ),
				'body'         => (string) $r['body'],
				'status'       => in_array( $r['status'] ?? '', self::STATUSES, true ) ? $r['status'] : 'pending',
				'verified'     => (int) ! empty( $r['verified'] ),
				'reply'        => '' !== (string) ( $r['reply'] ?? '' ) ? (string) $r['reply'] : null,
				'replied_at'   => '' !== (string) ( $r['reply'] ?? '' ) ? (string) ( $r['created_at'] ?? $now ) : null,
				'created_at'   => (string) ( $r['created_at'] ?? $now ),
				'updated_at'   => $now,
			)
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Store changes: status (approve / reject) and your public reply.
	 *
	 * @param int                  $id     Review ID.
	 * @param array<string, mixed> $fields status, reply.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update( int $id, array $fields ) {
		global $wpdb;
		$review = $this->find( $id );
		if ( ! $review ) {
			return new WP_Error( 'zestcart_not_found', __( 'Review not found.', 'zestcart' ), array( 'status' => 404 ) );
		}
		$row = array();
		if ( array_key_exists( 'status', $fields ) ) {
			if ( ! in_array( $fields['status'], self::STATUSES, true ) ) {
				return self::invalid( array( 'status' => __( 'Choose approved, pending or rejected.', 'zestcart' ) ) );
			}
			$row['status'] = (string) $fields['status'];
		}
		if ( array_key_exists( 'reply', $fields ) ) {
			$reply             = trim( sanitize_textarea_field( (string) $fields['reply'] ) );
			$row['reply']      = '' === $reply ? null : $reply;
			$row['replied_at'] = '' === $reply ? null : current_time( 'mysql', true );
		}
		if ( ! $row ) {
			return $review;
		}
		$row['updated_at'] = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table( 'reviews' ), $row, array( 'id' => $id ) );
		if ( isset( $row['status'] ) && $row['status'] !== $review['status'] ) {
			$this->refresh_rating( (int) $review['product_id'] );
			/**
			 * Fires when a review is approved, held or rejected.
			 *
			 * @param int    $id   Review ID.
			 * @param string $from Old status.
			 * @param string $to   New status.
			 */
			do_action( 'zestcart_review_status_changed', $id, $review['status'], $row['status'] );
		}
		return (array) $this->find( $id );
	}

	/**
	 * Deletes a review for good.
	 *
	 * @param int $id Review ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$review = $this->find( $id );
		if ( ! $review ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = (bool) $wpdb->delete( self::table( 'reviews' ), array( 'id' => $id ), array( '%d' ) );
		if ( $ok ) {
			$this->refresh_rating( (int) $review['product_id'] );
			/**
			 * Fires after a review is deleted.
			 *
			 * @param int $id Review ID.
			 */
			do_action( 'zestcart_review_deleted', $id );
		}
		return $ok;
	}

	/**
	 * Deletes every review of a product (when the product is deleted).
	 *
	 * @param int $product_id Product.
	 */
	public function delete_for_product( int $product_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table( 'reviews' ), array( 'product_id' => $product_id ), array( '%d' ) );
	}

	/**
	 * Recalculates a product's average rating and review count from its approved reviews.
	 *
	 * @param int $product_id Product.
	 */
	public function refresh_rating( int $product_id ): void {
		global $wpdb;
		$s = $this->summary( $product_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table( 'products' ),
			array(
				'rating_average' => $s['average'],
				'rating_count'   => $s['count'],
			),
			array( 'id' => $product_id )
		);
	}

	// ── Privacy ────────────────────────────────────────────────────────

	/**
	 * Every review written with an email address (for personal data exports).
	 *
	 * @param string $email Email.
	 * @return array<int, array<string, mixed>>
	 */
	public function by_email( string $email ): array {
		global $wpdb;
		$t = self::table( 'reviews' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE author_email = %s ORDER BY id", strtolower( $email ) ), ARRAY_A );
		return array_map( fn( $r ) => $this->hydrate( $r, true ), $rows ?: array() ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
	}

	/**
	 * Removes a person's name and email from their reviews (for personal data erasure). The
	 * reviews stay, shown as "Anonymous", so the product's rating doesn't change.
	 *
	 * @param string $email Email.
	 * @return int Reviews anonymised.
	 */
	public function anonymise( string $email ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = $wpdb->update(
			self::table( 'reviews' ),
			array(
				'author_name'  => __( 'Anonymous', 'zestcart' ),
				'author_email' => '',
				'user_id'      => null,
			),
			array( 'author_email' => strtolower( $email ) )
		);
		return (int) $n;
	}

	// ── Helpers ────────────────────────────────────────────────────────

	/**
	 * Whether this person already reviewed the product (rejected reviews don't count).
	 *
	 * @param int    $product_id Product.
	 * @param string $email      Email.
	 * @param int    $user_id    User, or 0.
	 * @param bool   $verified   Confirmed buyer: matched on their account, not on a typed email.
	 */
	private function already_reviewed( int $product_id, string $email, int $user_id, bool $verified = false ): bool {
		global $wpdb;
		$t = self::table( 'reviews' );
		// A guest's review is only tied to an email they typed, so an existing one must not stop the
		// buyer that address really belongs to from writing their own. A verified buyer is therefore
		// matched on their account only.
		if ( $verified ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t} WHERE product_id = %d AND status <> 'rejected' AND user_id = %d LIMIT 1", $product_id, $user_id ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t} WHERE product_id = %d AND status <> 'rejected' AND (author_email = %s OR (user_id IS NOT NULL AND user_id = %d)) LIMIT 1", $product_id, strtolower( $email ), $user_id ) );
	}

	/**
	 * A review for shoppers: first name and last initial, no email.
	 *
	 * @param array<string, mixed> $r Review.
	 * @return array<string, mixed>
	 */
	public function public_view( array $r ): array {
		$parts = preg_split( '/\s+/', trim( (string) $r['author_name'] ) ) ?: array( '' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
		$name  = $parts[0] . ( count( $parts ) > 1 ? ' ' . mb_substr( (string) end( $parts ), 0, 1 ) . '.' : '' );
		return array(
			'id'         => $r['id'],
			'rating'     => $r['rating'],
			'title'      => $r['title'],
			'body'       => $r['body'],
			'author'     => '' !== $name ? $name : __( 'Anonymous', 'zestcart' ),
			'verified'   => $r['verified'],
			'reply'      => $r['reply'],
			'created_at' => $r['created_at'],
		);
	}

	/**
	 * Casts a row.
	 *
	 * @param array<string, mixed> $row      Row.
	 * @param bool                 $personal Include the email address.
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row, bool $personal ): array {
		$out = array(
			'id'           => (int) $row['id'],
			'product_id'   => (int) $row['product_id'],
			'product_name' => (string) ( $row['product_name'] ?? '' ),
			'product_slug' => (string) ( $row['product_slug'] ?? '' ),
			'user_id'      => null === $row['user_id'] ? null : (int) $row['user_id'],
			'author_name'  => (string) $row['author_name'],
			'rating'       => (int) $row['rating'],
			'title'        => (string) $row['title'],
			'body'         => (string) $row['body'],
			'status'       => (string) $row['status'],
			'verified'     => (bool) $row['verified'],
			'reply'        => null === $row['reply'] ? null : (string) $row['reply'],
			'replied_at'   => null === $row['replied_at'] ? null : \ZestCart\Support\Time::iso( $row['replied_at'] ),
			'created_at'   => \ZestCart\Support\Time::iso( $row['created_at'] ),
		);
		if ( $personal ) {
			$out['author_email'] = (string) $row['author_email'];
		}
		return $out;
	}

	/**
	 * Field errors.
	 *
	 * @param array<string, string> $errors Errors.
	 */
	private static function invalid( array $errors ): WP_Error {
		return new WP_Error(
			'zestcart_invalid_review',
			__( 'Please fix the highlighted fields.', 'zestcart' ),
			array(
				'status' => 422,
				'fields' => $errors,
			)
		);
	}
}
