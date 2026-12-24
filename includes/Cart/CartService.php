<?php
/**
 * Shopping cart.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Cart;

use WP_Error;
use ZestCart\Catalog\Purchasable;
use ZestCart\Catalog\QuantityRules;
use ZestCart\Coupons\CouponRepository;
use ZestCart\Coupons\Discounts;
use ZestCart\Shipping\ShippingService;
use ZestCart\Support\Address;
use ZestCart\Support\Currencies;
use ZestCart\Support\Money;
use ZestCart\Tax\TaxService;

defined( 'ABSPATH' ) || exit;

/**
 * Carts live in zestcart_carts, found by a random token in an HttpOnly cookie.
 * Nothing is loaded on pages that don't touch the cart.
 *
 * Stored items are only { product_id, variant_id, quantity }. Names, prices
 * and stock limits are re-resolved on every read, so a price change or a
 * sold-out item is reflected immediately.
 */
final class CartService {

	public const COOKIE = 'zestcart_cart';

	public const COUNT_COOKIE = 'zestcart_items';

	private const LIFETIME  = 30 * DAY_IN_SECONDS;
	private const MAX_LINES = 100;
	private const MAX_QTY   = 999;
	private const MAX_CODES = 5;

	/**
	 * Line resolver.
	 *
	 * @var Purchasable
	 */
	private Purchasable $purchasable;

	/**
	 * Shipping.
	 *
	 * @var ShippingService
	 */
	private ShippingService $shipping;

	/**
	 * Tax.
	 *
	 * @var TaxService
	 */
	private TaxService $tax;

	/**
	 * Coupons.
	 *
	 * @var CouponRepository
	 */
	private CouponRepository $coupons;

	/**
	 * Loaded cart row for this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $row = null;

	/**
	 * Messages for the shopper about changes made on load (sold out, price changed).
	 *
	 * @var array<int, string>
	 */
	private array $notices = array();

	/**
	 * The email typed on the checkout form, so a free trial is checked against it too.
	 *
	 * @var string
	 */
	private string $checkout_email = '';

	/**
	 * Constructor.
	 *
	 * @param Purchasable      $purchasable Line resolver.
	 * @param ShippingService  $shipping    Shipping.
	 * @param TaxService       $tax         Tax.
	 * @param CouponRepository $coupons     Coupons.
	 */
	public function __construct( Purchasable $purchasable, ShippingService $shipping, TaxService $tax, CouponRepository $coupons ) {
		$this->purchasable = $purchasable;
		$this->shipping    = $shipping;
		$this->tax         = $tax;
		$this->coupons     = $coupons;
	}

	/**
	 * The email on the checkout form being placed. Free trials are checked against it as well as
	 * the account and the cart's saved email.
	 *
	 * @param string $email Email.
	 */
	public function set_checkout_email( string $email ): void {
		$this->checkout_email = strtolower( trim( $email ) );
	}

	/**
	 * Whether this shopper may still have a product's free trial (see Subscriptions::trial_allowed()).
	 *
	 * @param int $product_id Product ID.
	 */
	private function trial_allowed( int $product_id ): bool {
		global $wpdb;
		$customer_id = 0;
		$emails      = array( (string) ( $this->row['email'] ?? '' ), $this->checkout_email );
		if ( is_user_logged_in() ) {
			$user     = wp_get_current_user();
			$emails[] = (string) $user->user_email;
			// Read only: the customer record is created at checkout, not when the cart is shown.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$customer_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d ORDER BY id LIMIT 1', $wpdb->prefix . 'zestcart_customers', $user->ID ) );
		}
		return zestcart()->subscriptions->trial_allowed( $product_id, $customer_id, $emails );
	}

	/**
	 * Remembers the shopper's email on their cart (typed at checkout), so a reminder can
	 * bring them back if they leave. Consent is recorded when the store asks for it.
	 *
	 * @param string $email   Email.
	 * @param bool   $consent The shopper ticked "email me a reminder" (when the store asks).
	 * @return array<string, mixed>|WP_Error
	 */
	public function set_email( string $email, bool $consent ) {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( ! is_email( $email ) ) {
			return $this->error( 'zestcart_bad_email', __( 'Enter a valid email address.', 'zestcart' ), 422 );
		}
		$row = $this->load( false );
		if ( ! $row ) {
			return $this->error( 'zestcart_cart_empty', __( 'Your cart is empty.', 'zestcart' ), 409 );
		}
		$data = array(
			'email'         => $email,
			'email_consent' => $consent ? 1 : 0,
		);
		// A reminder link works only for the address it was sent to: a new address gets a new
		// token, so links already emailed to the old one stop working (see AbandonedCarts).
		if ( '' === (string) ( $row['recovery_token'] ?? '' ) || strtolower( (string) ( $row['email'] ?? '' ) ) !== $email ) {
			$data['recovery_token'] = bin2hex( random_bytes( 16 ) );
		}
		$wpdb->update( $wpdb->prefix . 'zestcart_carts', $data, array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->row = array_merge( $row, $data );
		return array( 'saved' => true );
	}

	/**
	 * Re-opens a cart from a reminder link: this browser takes over that cart.
	 *
	 * Each reminder's link hands the cart over once. Used again (a forwarded email, a shared
	 * computer), it no longer moves the cart, with its email and address, to another browser,
	 * until a newer reminder is sent. The browser that already holds the cart can always use it.
	 *
	 * @param string $recovery_token Token from the email.
	 * @return array<string, mixed>|null Cart row, or null if the link is no longer valid.
	 */
	public function restore( string $recovery_token ): ?array {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $recovery_token ) ) {
			return null;
		}
		$table = $wpdb->prefix . 'zestcart_carts';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE recovery_token = %s", $recovery_token ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		if ( 'active' === $row['status'] ) {
			$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) : '';
			$holder = '' !== $cookie && hash_equals( (string) $row['token'], $cookie );
			$used   = null !== $row['recovered_at'] && ( null === $row['last_reminder_at'] || (string) $row['recovered_at'] >= (string) $row['last_reminder_at'] );
			if ( $used && ! $holder ) {
				return null;
			}
			$data = array(
				'updated_at' => current_time( 'mysql', true ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::LIFETIME ),
			);
			if ( ! $holder || null === $row['recovered_at'] ) {
				$data['recovered_at'] = $data['updated_at'];
			}
			$wpdb->update( $table, $data, array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$row       = array_merge( $row, $data );
			$this->row = $row;
			$this->set_cookie( (string) $row['token'], time() + self::LIFETIME );
			$items = json_decode( (string) $row['items'], true );
			$this->set_count_cookie( is_array( $items ) ? self::count_items( $items ) : 0 );
		}
		return $row;
	}

	/**
	 * Applies a coupon code.
	 *
	 * @param string $code Code as typed.
	 * @return array<string, mixed>|WP_Error Cart, or why the code can't be used.
	 */
	public function add_coupon( string $code ) {
		$code = CouponRepository::normalise( $code );
		$row  = $this->load( false );
		$cart = $this->get();
		if ( ! $row || ! $cart['items'] ) {
			return $this->error( 'zestcart_cart_empty', __( 'Add something to your cart first.', 'zestcart' ), 409 );
		}
		$coupon = '' === $code ? null : $this->coupons->find_by_code( $code );
		if ( ! $coupon ) {
			return $this->error( 'zestcart_coupon_invalid', __( 'That coupon code isn’t valid.', 'zestcart' ), 404 );
		}
		$codes = $this->codes();
		if ( in_array( $coupon['code'], $codes, true ) ) {
			return $this->error( 'zestcart_coupon_applied', __( 'That coupon is already applied.', 'zestcart' ), 409 );
		}
		if ( count( $codes ) >= self::MAX_CODES ) {
			return $this->error( 'zestcart_coupon_limit', __( 'You can’t add any more coupons.', 'zestcart' ), 409 );
		}
		$problem = Discounts::problem( Discounts::in_currency( $coupon, (string) $cart['currency'] ), $cart['items'], (string) $cart['currency'] );

		/**
		 * Filters whether a coupon can be applied. Return a shopper-facing message to refuse.
		 *
		 * @param string|null $problem Why it can't be used, or null.
		 * @param array       $coupon  Coupon.
		 * @param array       $cart    Cart.
		 */
		$problem = apply_filters( 'zestcart_coupon_problem', $problem, $coupon, $cart );
		if ( $problem ) {
			return $this->error( 'zestcart_coupon_invalid', (string) $problem, 409 );
		}
		$codes[] = $coupon['code'];
		$this->save_codes( $codes );
		return $this->get();
	}

	/**
	 * Removes a coupon code.
	 *
	 * @param string $code Code.
	 * @return array<string, mixed>
	 */
	public function remove_coupon( string $code ): array {
		$code = CouponRepository::normalise( $code );
		if ( $this->load( false ) ) {
			$this->save_codes( array_values( array_diff( $this->codes(), array( $code ) ) ) );
		}
		return $this->get();
	}

	/**
	 * Sets where the cart is going (for shipping options and tax).
	 *
	 * @param array<string, mixed> $raw country, state, postcode, city.
	 * @return array<string, mixed> Cart.
	 */
	public function set_destination( array $raw ): array {
		global $wpdb;
		$row         = $this->load( true );
		$destination = Address::destination( $raw );
		$data        = array( 'shipping_destination' => wp_json_encode( $destination ) );
		$wpdb->update( $wpdb->prefix . 'zestcart_carts', $data, array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->row = array_merge( (array) $row, $data );
		return $this->get();
	}

	/**
	 * Picks a shipping option.
	 *
	 * @param string $rate_id Rate ID from cart.shipping.rates.
	 * @return array<string, mixed>|WP_Error Cart.
	 */
	public function choose_rate( string $rate_id ) {
		global $wpdb;
		$row  = $this->load( false );
		$cart = $this->get();
		if ( ! $row || ! in_array( $rate_id, array_column( $cart['shipping']['rates'], 'id' ), true ) ) {
			return $this->error( 'zestcart_bad_rate', __( 'That shipping option isn’t available for this address.', 'zestcart' ), 409 );
		}
		$wpdb->update( $wpdb->prefix . 'zestcart_carts', array( 'shipping_rate' => $rate_id ), array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->row['shipping_rate'] = $rate_id;
		return $this->get();
	}

	/**
	 * Current cart as the Store API returns it.
	 *
	 * @return array<string, mixed>
	 */
	public function get(): array {
		$row = $this->load( false );
		return $this->present( $row ? $this->items( $row ) : array() );
	}

	/**
	 * Adds units of a product, merging with an existing line.
	 *
	 * @param int                  $product_id Product ID.
	 * @param int|null             $variant_id Variant ID.
	 * @param int                  $quantity   Units to add.
	 * @param array<string, mixed> $data       Extra data for add-ons (see zestcart_cart_item_data).
	 * @return array<string, mixed>|WP_Error Cart, or why it couldn't be added.
	 */
	public function add( int $product_id, ?int $variant_id, int $quantity, array $data = array() ) {
		if ( $quantity < 1 || $quantity > self::MAX_QTY ) {
			return $this->error( 'zestcart_bad_quantity', __( 'Choose a quantity of at least 1.', 'zestcart' ) );
		}

		$line = $this->purchasable->resolve( $product_id, $variant_id );
		if ( $line['error'] ) {
			return $this->error( 'zestcart_not_purchasable', $line['error'], 409 );
		}

		/**
		 * Cleans the extra data an add to cart carries (a chosen amount, an engraving text…),
		 * stored on the cart item. Core keeps none: return only what your add-on understands, or
		 * a WP_Error with a shopper-facing message to refuse. Items with different data are
		 * separate cart lines.
		 *
		 * @param array|WP_Error $clean      Data to keep (starts empty).
		 * @param array          $data       What the shopper sent (the `data` object), or [] for none.
		 * @param int            $product_id Product ID.
		 * @param int|null       $variant_id Variant ID.
		 * @param array          $line       Resolved line.
		 */
		$data = apply_filters( 'zestcart_cart_item_data', array(), $data, $product_id, $line['variant_id'], $line );
		if ( is_wp_error( $data ) ) {
			$info = (array) $data->get_error_data();
			return $this->error( $data->get_error_code() ? (string) $data->get_error_code() : 'zestcart_refused', $data->get_error_message(), (int) ( $info['status'] ?? 400 ) );
		}
		$data = (array) $data;

		$row   = $this->load( true );
		$items = $this->items( $row );
		$key   = self::key( $product_id, $line['variant_id'], $data );

		$current = isset( $items[ $key ] ) ? $items[ $key ]['quantity'] : 0;
		$wanted  = $current + $quantity;

		$problem = QuantityRules::problem( $wanted, $line['quantity'], $line['name'] );
		if ( $problem ) {
			if ( $current > 0 ) {
				/* translators: %d: units already in the cart. */
				$problem .= ' ' . sprintf( _n( 'You already have %d in your cart.', 'You already have %d in your cart.', $current, 'zestcart' ), $current );
			}
			return $this->error( 'zestcart_quantity_rule', $problem, 409 );
		}
		if ( null !== $line['max_quantity'] && $wanted > $line['max_quantity'] ) {
			$message = $current > 0
				/* translators: 1: units available, 2: units already in cart. */
				? sprintf( __( 'Only %1$d left in stock, and %2$d are already in your cart.', 'zestcart' ), $line['max_quantity'], $current )
				/* translators: %d: units available. */
				: sprintf( _n( 'Only %d left in stock.', 'Only %d left in stock.', $line['max_quantity'], 'zestcart' ), $line['max_quantity'] );
			return $this->error( 'zestcart_insufficient_stock', $message, 409 );
		}
		if ( ! isset( $items[ $key ] ) && count( $items ) >= self::MAX_LINES ) {
			return $this->error( 'zestcart_cart_full', __( 'Your cart is full.', 'zestcart' ), 409 );
		}

		/**
		 * Lets add-ons refuse an add to cart (minimum quantities, region limits, age checks…).
		 * Return a WP_Error with a shopper-facing message to refuse.
		 *
		 * @param true|WP_Error $valid      True to allow.
		 * @param int           $product_id Product ID.
		 * @param int|null      $variant_id Variant ID.
		 * @param int           $wanted     Total units the line would have.
		 * @param array         $line       Resolved line.
		 */
		$valid = apply_filters( 'zestcart_add_to_cart_validation', true, $product_id, $line['variant_id'], $wanted, $line );
		if ( is_wp_error( $valid ) ) {
			$data = (array) $valid->get_error_data();
			return $this->error( $valid->get_error_code() ? (string) $valid->get_error_code() : 'zestcart_refused', $valid->get_error_message(), (int) ( $data['status'] ?? 409 ) );
		}

		// Keeps anything else stored on the line (a checkout offer it came from).
		$items[ $key ] = array_merge(
			$items[ $key ] ?? array(),
			array(
				'product_id' => $product_id,
				'variant_id' => $line['variant_id'],
				'quantity'   => $wanted,
			),
			$data ? array( 'data' => $data ) : array()
		);
		$this->save( $items );

		/**
		 * Fires after units are added to the cart.
		 *
		 * @param string   $key        Line key.
		 * @param int      $product_id Product ID.
		 * @param int|null $variant_id Variant ID.
		 * @param int      $quantity   Units added.
		 */
		do_action( 'zestcart_cart_item_added', $key, $product_id, $line['variant_id'], $quantity );
		return $this->get();
	}

	/**
	 * Sets a line's quantity (0 removes it).
	 *
	 * @param string $key      Line key.
	 * @param int    $quantity New quantity.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update( string $key, int $quantity ) {
		$row   = $this->load( false );
		$items = $row ? $this->items( $row ) : array();
		if ( ! isset( $items[ $key ] ) ) {
			return $this->error( 'zestcart_line_not_found', __( 'That item is no longer in your cart.', 'zestcart' ), 404 );
		}
		if ( $quantity <= 0 ) {
			unset( $items[ $key ] );
			$this->save( $items );

			/**
			 * Fires after a line is removed from the cart.
			 *
			 * @param string $key Line key.
			 */
			do_action( 'zestcart_cart_item_removed', $key );
			return $this->get();
		}
		if ( $quantity > self::MAX_QTY ) {
			return $this->error( 'zestcart_bad_quantity', __( 'That quantity is too large.', 'zestcart' ) );
		}

		$line    = $this->purchasable->resolve( $items[ $key ]['product_id'], $items[ $key ]['variant_id'] );
		$problem = QuantityRules::problem( $quantity, $line['quantity'], $line['name'] );
		if ( $problem ) {
			return $this->error( 'zestcart_quantity_rule', $problem, 409 );
		}
		if ( null !== $line['max_quantity'] && $quantity > $line['max_quantity'] ) {
			return $this->error(
				'zestcart_insufficient_stock',
				/* translators: %d: units available. */
				sprintf( _n( 'Only %d left in stock.', 'Only %d left in stock.', $line['max_quantity'], 'zestcart' ), $line['max_quantity'] ),
				409
			);
		}

		$items[ $key ]['quantity'] = $quantity;
		$this->save( $items );

		/**
		 * Fires after a cart line's quantity changes.
		 *
		 * @param string $key      Line key.
		 * @param int    $quantity New quantity.
		 */
		do_action( 'zestcart_cart_item_updated', $key, $quantity );
		return $this->get();
	}

	/**
	 * Removes a line.
	 *
	 * @param string $key Line key.
	 * @return array<string, mixed>|WP_Error
	 */
	public function remove( string $key ) {
		return $this->update( $key, 0 );
	}

	/**
	 * Lines ready for checkout, or the first problem.
	 *
	 * @return array{row: array<string, mixed>, lines: array<int, array<string, mixed>>, totals: array<string, int>, currency: string, needs_shipping: bool, shipping: array<string, mixed>, tax_lines: array<int, array<string, mixed>>, coupons: array<int, array<string, mixed>>, discounts: array<int, array{label: string, discount: int}>, recurring: array<string, array<string, mixed>>}|WP_Error
	 */
	public function for_checkout() {
		$row = $this->load( false );
		if ( ! $row ) {
			return $this->error( 'zestcart_cart_empty', __( 'Your cart is empty.', 'zestcart' ), 409 );
		}
		$this->notices = array();
		$cart          = $this->present( $this->items( $row ) );
		if ( ! $cart['items'] ) {
			return $this->error( 'zestcart_cart_empty', __( 'Your cart is empty.', 'zestcart' ), 409 );
		}
		if ( $cart['notices'] ) {
			// Something changed since the shopper last looked: make them review.
			return new WP_Error(
				'zestcart_cart_changed',
				implode( ' ', $cart['notices'] ),
				array(
					'status' => 409,
					'cart'   => $cart,
				)
			);
		}
		if ( $cart['order_limits'] ) {
			return new WP_Error(
				'zestcart_order_limits',
				implode( ' ', $cart['order_limits'] ),
				array(
					'status' => 409,
					'cart'   => $cart,
				)
			);
		}
		return array(
			'row'            => $row,
			'lines'          => $cart['items'],
			'totals'         => $cart['totals'],
			'currency'       => $cart['currency'],
			'needs_shipping' => $cart['needs_shipping'],
			'shipping'       => $cart['shipping'],
			'tax_lines'      => $cart['tax_lines'],
			'coupons'        => $cart['coupons'],
			'discounts'      => $cart['automatic_discounts'],
			'recurring'      => $cart['has_subscription'] ? $this->recurring( $cart ) : array(),
		);
	}

	/**
	 * Name of the database lock held while this cart is being checked out.
	 *
	 * @var string
	 */
	private string $checkout_lock = '';

	/**
	 * Takes the cart for one checkout at a time. "Place order" clicked several times, or sent from
	 * two tabs, would otherwise create several orders (and take the stock several times) from one
	 * cart. Uses a MySQL named lock, which the database frees by itself if the request dies, so a
	 * cart can't stay stuck. Once the lock is held the cart must still be active: a request that
	 * waited behind a finished checkout finds the cart already ordered.
	 *
	 * @return bool False when another checkout of this cart is running or the cart was just ordered.
	 */
	public function lock_for_checkout(): bool {
		global $wpdb;
		$row = $this->load( false );
		if ( ! $row ) {
			return true; // No cart: checkout reports the empty cart itself.
		}
		$name     = 'zestcart_checkout_' . md5( $wpdb->dbname . '|' . $wpdb->prefix . '|' . $row['id'] );
		$suppress = $wpdb->suppress_errors( true );
		$got      = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );
		if ( null !== $got && 1 !== (int) $got ) {
			return false; // Another checkout of this cart holds it.
		}
		// null: the database doesn't offer named locks; carry on with the status check alone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$status = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $wpdb->prefix . 'zestcart_carts', (int) $row['id'] ) );
		if ( 'active' !== $status ) {
			if ( null !== $got ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return false;
		}
		$this->checkout_lock = null !== $got ? $name : '';
		return true;
	}

	/**
	 * Lets the cart be checked out again (after an order was placed or checkout stopped).
	 */
	public function unlock_checkout(): void {
		global $wpdb;
		if ( '' !== $this->checkout_lock ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->checkout_lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->checkout_lock = '';
		}
	}

	/**
	 * Marks the cart as ordered and forgets the cookie.
	 *
	 * @param int|null $order_id The order it became.
	 */
	public function convert( ?int $order_id = null ): void {
		global $wpdb;
		$row = $this->load( false );
		if ( $row ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'zestcart_carts',
				array(
					'status'     => 'converted',
					'order_id'   => $order_id,
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => $row['id'] )
			);

			/**
			 * Fires when a cart becomes an order (abandoned-cart recovery listens).
			 *
			 * @param array    $row      Cart row as it was.
			 * @param int|null $order_id Order ID.
			 */
			do_action( 'zestcart_cart_converted', $row, $order_id );
		}
		$this->row = null;
		$this->set_cookie( '', time() - YEAR_IN_SECONDS );
		$this->set_count_cookie( 0 );
	}

	/**
	 * Stable key for a product/variant line.
	 *
	 * @param int                  $product_id Product ID.
	 * @param int|null             $variant_id Variant ID.
	 * @param array<string, mixed> $data       Add-on data on the item (different data, different line).
	 */
	public static function key( int $product_id, ?int $variant_id, array $data = array() ): string {
		if ( $data ) {
			ksort( $data );
			return substr( md5( $product_id . ':' . (int) $variant_id . ':' . wp_json_encode( $data ) ), 0, 12 );
		}
		return substr( md5( $product_id . ':' . (int) $variant_id ), 0, 12 );
	}

	/**
	 * Builds the Store API shape, dropping or capping lines that can no longer be bought.
	 *
	 * @param array<string, array{product_id: int, variant_id: int|null, quantity: int, data?: array<string, mixed>, trial_used?: bool}> $items Stored items.
	 * @return array<string, mixed>
	 */
	private function present( array $items ): array {
		$currency = Currencies::current();
		$this->sync_currency( $currency );
		$lines   = array();
		$changed = false;
		$exempt  = array(); // Line keys left out of the order limits.

		foreach ( $items as $key => $item ) {
			$line = $this->purchasable->resolve( (int) $item['product_id'], $item['variant_id'] ? (int) $item['variant_id'] : null );
			$name = trim( $line['name'] . ( $line['variant_label'] ? ' – ' . $line['variant_label'] : '' ) );

			if ( $line['error'] ) {
				/* translators: 1: product name, 2: reason. */
				$this->notices[] = sprintf( __( '%1$s was removed from your cart: %2$s', 'zestcart' ), $name, $line['error'] );
				unset( $items[ $key ] );
				$changed = true;
				continue;
			}

			// The quantity must fit the stock and the product's quantity rules (which may have
			// changed since it was added): move it to the nearest quantity that does.
			$qty     = (int) $item['quantity'];
			$rules   = $line['quantity'];
			$ceiling = QuantityRules::ceiling( $rules, $line['max_quantity'] );
			$fit     = QuantityRules::fit( $qty, $rules, $ceiling ) ?? $qty;
			if ( $fit !== $qty ) {
				$this->notices[] = null !== $line['max_quantity'] && $qty > $line['max_quantity']
					/* translators: 1: product name, 2: units. */
					? sprintf( __( 'Only %2$d of %1$s are left, so we updated your cart.', 'zestcart' ), $name, $fit )
					/* translators: 1: product name, 2: new quantity. */
					: sprintf( __( 'We changed %1$s to %2$d to match how it’s sold.', 'zestcart' ), $name, $fit ) . ' ' . QuantityRules::problem( $qty, $rules, $line['name'] );
				$qty                       = $fit;
				$items[ $key ]['quantity'] = $qty;
				$changed                   = true;
			}
			if ( $line['limits_exempt'] ) {
				$exempt[ $key ] = true;
			}

			// Subscriptions: what's charged today is the first period (nothing during a trial) plus any sign-up fee.
			$price = Currencies::convert( $line['unit_price'], $currency, true );
			/**
			 * Sets a cart line's unit price from its add-on data (a chosen amount…), in the shopper's
			 * currency. For a subscription it's the price of each period.
			 *
			 * @param int    $price    Unit price, minor units of $currency.
			 * @param array  $item     Stored cart item: product_id, variant_id, quantity, data.
			 * @param array  $line     Resolved line (unit_price in the store currency).
			 * @param string $currency Shopper's currency.
			 */
			$price        = max( 0, (int) apply_filters( 'zestcart_cart_item_price', $price, $item, $line, $currency ) );
			$subscription = null;
			$label        = $line['variant_label'];
			if ( ! empty( $line['subscription'] ) ) {
				$plan = $line['subscription'];
				// One free trial per product and customer: a returning subscriber pays the first period today.
				if ( $plan['trial_days'] > 0 && ! $this->trial_allowed( (int) $line['product_id'] ) ) {
					$plan['trial_days'] = 0;
					if ( empty( $item['trial_used'] ) ) {
						/* translators: %s: product name. */
						$this->notices[]             = sprintf( __( 'You’ve already had the free trial of %s, so its first payment is due today.', 'zestcart' ), $line['name'] );
						$items[ $key ]['trial_used'] = true;
						$changed                     = true;
					}
				}
				$fee          = null === $plan['signup_fee'] ? 0 : Currencies::convert( (int) $plan['signup_fee'], $currency );
				$subscription = array(
					'plan'          => $plan,
					'price'         => $price,
					'signup_fee'    => $fee,
					'variant_label' => $line['variant_label'],
					'text'          => \ZestCart\Subscriptions\Plan::describe( $plan, $price, $currency, $fee ),
				);
				$label        = trim( $label . ( '' !== $label ? ' · ' : '' ) . $subscription['text'] );
				$price        = ( $plan['trial_days'] > 0 ? 0 : $price ) + $fee;
			}

			$built = array(
				'key'            => $key,
				'product_id'     => $line['product_id'],
				'variant_id'     => $line['variant_id'],
				'name'           => $line['name'],
				'url'            => '' !== $line['slug'] ? \ZestCart\Frontend\Storefront::product_url( $line['slug'] ) : '',
				'variant_label'  => $label,
				'sku'            => $line['sku'],
				'image'          => $line['image'],
				'quantity'       => $qty,
				// What the quantity box allows: the lower of the stock and the product's maximum,
				// in steps of quantity_step from quantity_min.
				'max_quantity'   => $ceiling,
				'quantity_min'   => $rules['min'],
				'quantity_step'  => $rules['step'],
				'unit_price'     => $price,
				'line_total'     => $price * $qty,
				'subscription'   => $subscription,
				'needs_shipping' => $line['needs_shipping'],
				'tax_class'      => $line['tax_class'],
				'weight'         => $line['weight'] * $qty,
				'unit_weight'    => (float) $line['weight'],
				'dimensions'     => $line['dimensions'] ?? array( 0.0, 0.0, 0.0 ),
				'shipping_class' => (string) ( $line['shipping_class'] ?? '' ),
				'discount'       => 0,
				'tax'            => 0,
			);
			if ( ! empty( $item['data'] ) ) {
				// Add-on data travels with the line (and on to the order line, for the add-on to use later).
				$built['data'] = (array) $item['data'];
				/**
				 * Adjusts a cart line built from an item with add-on data (its label, say).
				 * Keep unit_price, line_total and quantity as they are: use zestcart_cart_item_price.
				 *
				 * @param array $line Cart line.
				 * @param array $item Stored cart item, with `data`.
				 */
				$built = (array) apply_filters( 'zestcart_cart_line', $built, $item );
			}
			// The page binds these to href and src, which the Interactivity API doesn't check: only
			// http(s) addresses, whatever an add-on set.
			foreach ( array( 'url', 'image' ) as $key ) {
				if ( isset( $built[ $key ] ) ) {
					$built[ $key ] = esc_url_raw( (string) $built[ $key ], array( 'http', 'https' ) );
				}
			}
			$lines[] = $built;
		}

		$lines = $this->price_offers( $lines, $items, $currency );

		if ( $changed ) {
			$this->save( $items );
		}

		// Coupons: drop any that no longer apply (expired, minimum no longer met…) and tell the shopper.
		$codes   = $this->codes();
		$applied = array();
		foreach ( $codes as $code ) {
			$coupon  = $lines ? $this->coupons->find_by_code( $code ) : null;
			$coupon  = $coupon ? Discounts::in_currency( $coupon, $currency ) : null;
			$problem = $coupon ? Discounts::problem( $coupon, $lines, $currency ) : __( 'This coupon isn’t valid.', 'zestcart' );
			if ( $problem ) {
				if ( $lines ) {
					/* translators: 1: coupon code, 2: reason. */
					$this->notices[] = sprintf( __( 'Coupon %1$s was removed: %2$s', 'zestcart' ), $code, $problem );
				}
				continue;
			}
			$applied[] = $coupon;
		}
		if ( count( $applied ) !== count( $codes ) ) {
			$this->save_codes( array_column( $applied, 'code' ) );
		}
		$discounts = Discounts::apply( $applied, $lines );

		/**
		 * Filters computed discounts before they are applied to cart lines and tax.
		 *
		 * Add-ons add to `lines` (per line key) and `coupons` (per label), and may set
		 * `free_shipping`. Discounts are clamped to the line total below, so a listener
		 * cannot push a line below zero.
		 *
		 * @param array $discounts lines: discount per line key; coupons: discount per label; free_shipping: bool.
		 * @param array $lines     Cart lines (key, product_id, quantity, line_total).
		 * @param array $coupons   Coupons already applied.
		 */
		$discounts = apply_filters( 'zestcart_cart_discounts', $discounts, $lines, $applied );

		// Discounts an add-on added under its own label (not a coupon code): shown by name.
		$codes     = array_column( $applied, 'code' );
		$automatic = array();
		foreach ( (array) ( $discounts['coupons'] ?? array() ) as $label => $amount ) {
			if ( (int) $amount > 0 && ! in_array( (string) $label, $codes, true ) ) {
				$automatic[] = array(
					'label'    => (string) $label,
					'discount' => (int) $amount,
				);
			}
		}

		foreach ( $lines as $i => $l ) {
			$discount                = (int) ( $discounts['lines'][ $l['key'] ] ?? 0 );
			$lines[ $i ]['discount'] = max( 0, min( $discount, (int) $l['line_total'] ) );
		}

		$subtotal       = array_sum( array_column( $lines, 'line_total' ) );
		$discount       = (int) array_sum( array_column( $lines, 'discount' ) );
		$needs_shipping = in_array( true, array_column( $lines, 'needs_shipping' ), true );
		$destination    = $this->destination();
		$inclusive      = (bool) zestcart()->settings->get( 'prices_include_tax' );

		// Shipping options for where the cart is going.
		$rates    = array();
		$selected = null;
		if ( $needs_shipping && $destination ) {
			$rates = $this->shipping->rates(
				array(
					'lines'       => $lines,
					// Thresholds and costs are set in the store currency.
					'subtotal'    => Currencies::to_base( $subtotal - $discount, $currency ),
					'currency'    => $currency,
					'quantity'    => array_sum( array_column( array_filter( $lines, static fn( $l ) => $l['needs_shipping'] ), 'quantity' ) ),
					'weight'      => array_sum( array_column( $lines, 'weight' ) ),
					'destination' => $destination,
				)
			);
			foreach ( $rates as $i => $r ) {
				$rates[ $i ]['cost'] = Currencies::convert( (int) $r['cost'], $currency );
			}
			if ( $discounts['free_shipping'] ) {
				$rates = array_map(
					static fn( $r ) => array_merge(
						$r,
						array(
							'cost'           => 0,
							'original_cost'  => $r['cost'],
							'coupon_applied' => $r['cost'] > 0,
						)
					),
					$rates
				);
			}
			$chosen   = (string) ( $this->row['shipping_rate'] ?? '' );
			$selected = in_array( $chosen, array_column( $rates, 'id' ), true ) ? $chosen : ( $rates[0]['id'] ?? null );
		}
		$shipping_cost = 0;
		foreach ( $rates as $rate ) {
			if ( $rate['id'] === $selected ) {
				$shipping_cost = $rate['cost'];
			}
		}

		// Tax on lines (after discounts) and shipping.
		$tax = $destination
			? $this->tax->calculate(
				array_map(
					static fn( $l ) => array(
						'key'       => $l['key'],
						'amount'    => $l['line_total'] - $l['discount'],
						'tax_class' => $l['tax_class'],
					),
					$lines
				),
				$shipping_cost,
				$destination,
				$inclusive
			)
			: array(
				'lines'     => array(),
				'shipping'  => 0,
				'total'     => 0,
				'breakdown' => array(),
			);
		foreach ( $lines as $i => $l ) {
			$lines[ $i ]['tax'] = (int) ( $tax['lines'][ $l['key'] ] ?? 0 );
		}

		$totals = array(
			'subtotal'     => $subtotal,
			'discount'     => $discount,
			'shipping'     => $shipping_cost,
			'shipping_tax' => (int) $tax['shipping'],
			'tax'          => (int) $tax['total'],
			'total'        => $subtotal - $discount + $shipping_cost + ( $inclusive ? 0 : (int) $tax['total'] ),
		);

		/**
		 * Filters cart totals (minor units). Coupons and fees hook in here.
		 *
		 * @param array $totals Totals in minor units.
		 * @param array $lines  Cart lines.
		 */
		$totals = apply_filters( 'zestcart_cart_totals', $totals, $lines );

		$selected_rate = null;
		foreach ( $rates as $rate ) {
			if ( $rate['id'] === $selected ) {
				$selected_rate = $rate;
			}
		}

		/**
		 * Filters the cart as the Store API returns it (e.g. to add fields for the storefront).
		 *
		 * @param array $cart Cart data.
		 */
		return apply_filters(
			'zestcart_store_cart',
			array(
				'items'               => $lines,
				'item_count'          => self::count_items( $lines ),
				'needs_shipping'      => $needs_shipping,
				'has_subscription'    => in_array( true, array_map( static fn( $l ) => null !== $l['subscription'], $lines ), true ),
				'currency'            => $currency,
				'totals'              => $totals,
				'prices_include_tax'  => $inclusive,
				'tax_lines'           => $tax['breakdown'],
				'free_shipping'       => $needs_shipping && ! $discounts['free_shipping'] ? $this->free_shipping_progress( $destination, $subtotal - $discount ) : null,
				'bump'                => $this->bump( $lines ),
				'checkout_offer'      => $this->checkout_offer( $lines, $currency ),
				'automatic_discounts' => $automatic,
				'coupons'             => array_map(
					static fn( $c ) => array(
						'id'            => $c['id'],
						'code'          => $c['code'],
						'type'          => $c['type'],
						'discount'      => (int) ( $discounts['coupons'][ $c['code'] ] ?? 0 ),
						'free_shipping' => $c['free_shipping'],
					),
					$applied
				),
				'shipping'            => array(
					'destination' => $destination,
					'rates'       => $rates,
					'selected'    => $selected,
					'method'      => $selected_rate['label'] ?? '',
					// Physical goods, an address given, and no option covers it.
					'unavailable' => $needs_shipping && $destination && ! $rates,
				),
				'notices'             => array_values( array_unique( $this->notices ) ),
				// Why the order can't be placed yet (minimum order amount…); empty when it can.
				'order_limits'        => self::order_limits( array_filter( $lines, static fn( $l ) => ! isset( $exempt[ $l['key'] ] ) ), $currency ),
			)
		);
	}

	/**
	 * Checks the store's minimum and maximum order amount and item count (Settings → Checkout)
	 * against the lines that count towards them. Nothing to check when every line is exempt.
	 *
	 * @param array<int, array<string, mixed>> $lines    Cart lines that count.
	 * @param string                           $currency Shopper's currency.
	 * @return array<int, string> Shopper-facing messages; empty when the order can be placed.
	 */
	public static function order_limits( array $lines, string $currency ): array {
		if ( ! $lines ) {
			return array();
		}
		$settings = zestcart()->settings;
		$amount   = (int) array_sum( array_column( $lines, 'line_total' ) );
		$count    = (int) array_sum( array_column( $lines, 'quantity' ) );
		$min      = (int) $settings->get( 'order_min_amount' );
		$max      = (int) $settings->get( 'order_max_amount' );
		$messages = array();

		if ( $min > 0 ) {
			$min = Currencies::convert( $min, $currency );
			if ( $amount < $min ) {
				/* translators: 1: amount still needed, 2: minimum order amount. */
				$messages[] = sprintf( __( 'Add %1$s more to place your order. The minimum order is %2$s.', 'zestcart' ), Money::format( $min - $amount, $currency ), Money::format( $min, $currency ) );
			}
		}
		if ( $max > 0 ) {
			$max = Currencies::convert( $max, $currency );
			if ( $amount > $max ) {
				/* translators: 1: maximum order amount, 2: amount over it. */
				$messages[] = sprintf( __( 'Orders can be up to %1$s. Remove %2$s to place your order.', 'zestcart' ), Money::format( $max, $currency ), Money::format( $amount - $max, $currency ) );
			}
		}
		$min_items = (int) $settings->get( 'order_min_items' );
		$max_items = (int) $settings->get( 'order_max_items' );
		if ( $min_items > 0 && $count < $min_items ) {
			/* translators: 1: items still needed, 2: minimum number of items. */
			$messages[] = sprintf( _n( 'Add %1$d more item to place your order. The minimum is %2$d items.', 'Add %1$d more items to place your order. The minimum is %2$d items.', $min_items - $count, 'zestcart' ), $min_items - $count, $min_items );
		}
		if ( $max_items > 0 && $count > $max_items ) {
			/* translators: 1: maximum number of items, 2: items over it. */
			$messages[] = sprintf( _n( 'Orders can have up to %1$d items. Remove %2$d to place your order.', 'Orders can have up to %1$d items. Remove %2$d to place your order.', $count - $max_items, 'zestcart' ), $max_items, $count - $max_items );
		}

		/**
		 * Filters why an order can't be placed yet (minimum order amount, item count…).
		 * Return an empty list to allow it.
		 *
		 * @param array<int, string>               $messages Shopper-facing messages.
		 * @param array<int, array<string, mixed>> $lines    Cart lines that count towards the limits.
		 * @param string                           $currency Shopper's currency.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'zestcart_order_limits', $messages, $lines, $currency ) ) );
	}

	/**
	 * What each subscription line will cost at every renewal: its price, its own delivery
	 * (the same option the shopper chose, priced for that line alone) and tax. Fixed at
	 * sign-up, so later price changes don't affect existing subscribers.
	 *
	 * @param array<string, mixed> $cart Presented cart.
	 * @return array<string, array<string, mixed>> Keyed by line key.
	 */
	public function recurring( array $cart ): array {
		$currency    = (string) $cart['currency'];
		$destination = $this->destination();
		$inclusive   = (bool) zestcart()->settings->get( 'prices_include_tax' );
		$chosen      = (string) ( $cart['shipping']['selected'] ?? '' );
		$out         = array();
		foreach ( $cart['items'] as $line ) {
			if ( empty( $line['subscription'] ) ) {
				continue;
			}
			$amount   = (int) $line['subscription']['price'] * (int) $line['quantity'];
			$shipping = 0;
			$method   = '';
			if ( $line['needs_shipping'] && $destination ) {
				$rates = $this->shipping->rates(
					array(
						'lines'       => array( $line ),
						'subtotal'    => Currencies::to_base( $amount, $currency ),
						'currency'    => $currency,
						'quantity'    => (int) $line['quantity'],
						'weight'      => (float) $line['weight'],
						'destination' => $destination,
					)
				);
				$pick  = null;
				foreach ( $rates as $r ) {
					if ( $r['id'] === $chosen ) {
						$pick = $r;
					}
				}
				$pick     = $pick ?? ( $rates[0] ?? null );
				$shipping = $pick ? Currencies::convert( (int) $pick['cost'], $currency ) : 0;
				$method   = $pick ? (string) $pick['label'] : '';
			}
			$tax                 = $destination
				? $this->tax->calculate(
					array(
						array(
							'key'       => $line['key'],
							'amount'    => $amount,
							'tax_class' => $line['tax_class'],
						),
					),
					$shipping,
					$destination,
					$inclusive
				)
				: array(
					'lines'     => array(),
					'total'     => 0,
					'breakdown' => array(),
				);
			$out[ $line['key'] ] = array(
				'subtotal'        => $amount,
				'shipping'        => $shipping,
				'shipping_method' => $method,
				'tax'             => (int) $tax['total'],
				'line_tax'        => (int) ( $tax['lines'][ $line['key'] ] ?? 0 ),
				'tax_lines'       => $tax['breakdown'],
				'total'           => $amount + $shipping + ( $inclusive ? 0 : (int) $tax['total'] ),
			);
		}
		return $out;
	}

	/**
	 * The cart's saved destination, or null.
	 *
	 * @return array{country: string, state: string, postcode: string, city: string}|null
	 */
	private function destination(): ?array {
		$raw = json_decode( (string) ( $this->row['shipping_destination'] ?? '' ), true );
		if ( ! is_array( $raw ) || '' === ( $raw['country'] ?? '' ) ) {
			return null;
		}
		return Address::destination( $raw );
	}

	/**
	 * "Add ₹X more for free delivery": the free-delivery threshold for where the cart is going
	 * (or the store's own country before an address is entered), and what's left to reach it.
	 *
	 * @param array<string, string>|null $destination Destination.
	 * @param int                        $goods       Goods value after discounts.
	 * @return array{threshold: int, remaining: int}|null
	 */
	private function free_shipping_progress( ?array $destination, int $goods ): ?array {
		if ( ! $destination ) {
			$country = (string) zestcart()->settings->get( 'store_country' );
			if ( '' === $country ) {
				return null;
			}
			$destination = Address::destination(
				array(
					'country' => $country,
					'state'   => (string) zestcart()->settings->get( 'store_state' ),
				)
			);
		}
		$threshold = null;
		foreach ( $this->shipping->zone_for( $destination )['methods'] as $m ) {
			$min = (int) ( $m['settings']['min_amount'] ?? 0 );
			if ( $m['enabled'] && 'free_shipping' === $m['type'] && $min > 0 ) {
				$threshold = null === $threshold ? $min : min( $threshold, $min );
			}
		}
		if ( null === $threshold ) {
			return null;
		}
		$threshold = Currencies::convert( $threshold, Currencies::current() );
		return array(
			'threshold' => $threshold,
			'remaining' => max( 0, $threshold - $goods ),
		);
	}

	/**
	 * Checkout offers: an item added from an offer gets the offer's discount while the cart
	 * still meets the offer's condition (otherwise it's charged at its normal price).
	 *
	 * @param array<int, array<string, mixed>>    $lines    Lines.
	 * @param array<string, array<string, mixed>> $items Stored items.
	 * @param string                              $currency Shopper's currency.
	 * @return array<int, array<string, mixed>>
	 */
	private function price_offers( array $lines, array $items, string $currency ): array {
		$others   = array();
		$subtotal = 0;
		foreach ( $lines as $l ) {
			if ( empty( $items[ $l['key'] ]['offer'] ) ) {
				$others[]  = (int) $l['product_id'];
				$subtotal += (int) $l['line_total'];
			}
		}
		foreach ( $lines as &$l ) {
			$offer = empty( $items[ $l['key'] ]['offer'] ) ? null : CheckoutOffers::find( (string) $items[ $l['key'] ]['offer'] );
			if ( ! $offer || $offer['discount'] <= 0 || null !== $l['subscription'] || ! CheckoutOffers::matches( $offer, $others, $this->to_base( $subtotal, $currency ) ) ) {
				continue;
			}
			$l['unit_price'] = (int) round( $l['unit_price'] * ( 100 - (int) $offer['discount'] ) / 100 );
			$l['line_total'] = $l['unit_price'] * (int) $l['quantity'];
			/* translators: %d: percent off. */
			$l['variant_label'] = trim( $l['variant_label'] . ( '' !== $l['variant_label'] ? ' · ' : '' ) . sprintf( __( 'Checkout offer: %d%% off', 'zestcart' ), $offer['discount'] ) );
		}
		unset( $l );
		return $lines;
	}

	/**
	 * A shopper-currency amount in the store currency (offer thresholds are set in it).
	 *
	 * @param int    $minor    Amount.
	 * @param string $currency Its currency.
	 */
	private function to_base( int $minor, string $currency ): int {
		$base = Currencies::base();
		if ( $currency === $base ) {
			return $minor;
		}
		$rate = Currencies::rate( $currency );
		return $rate > 0 ? (int) round( $minor / ( 10 ** Currencies::decimals( $currency ) ) / $rate * ( 10 ** Currencies::decimals( $base ) ) ) : $minor;
	}

	/**
	 * The first checkout offer this cart qualifies for, with its price, or null.
	 *
	 * @param array<int, array<string, mixed>> $lines    Cart lines.
	 * @param string                           $currency Shopper's currency.
	 * @return array<string, mixed>|null
	 */
	private function checkout_offer( array $lines, string $currency ): ?array {
		if ( ! $lines ) {
			return null;
		}
		$ids      = array_map( 'intval', array_column( $lines, 'product_id' ) );
		$subtotal = $this->to_base( (int) array_sum( array_column( $lines, 'line_total' ) ), $currency );
		foreach ( CheckoutOffers::all() as $offer ) {
			if ( in_array( (int) $offer['product_id'], $ids, true ) || ! CheckoutOffers::matches( $offer, $ids, $subtotal ) ) {
				continue;
			}
			$line = $this->purchasable->resolve( (int) $offer['product_id'], null );
			// It adds one: skip products sold in larger quantities.
			if ( $line['error'] || ! empty( $line['subscription'] ) || 1 !== $line['quantity']['min'] || ( null !== $line['max_quantity'] && $line['max_quantity'] < 1 ) ) {
				continue;
			}
			$regular = Currencies::convert( $line['unit_price'], $currency, true );
			return array(
				'id'            => $offer['id'],
				'product_id'    => (int) $offer['product_id'],
				'name'          => $line['name'],
				'image'         => $line['image'],
				'regular_price' => $regular,
				'unit_price'    => (int) round( $regular * ( 100 - (int) $offer['discount'] ) / 100 ),
				'discount'      => (int) $offer['discount'],
				'headline'      => '' !== $offer['headline'] ? $offer['headline'] : __( 'Add this to your order?', 'zestcart' ),
			);
		}
		return null;
	}

	/**
	 * Adds a checkout offer's product to the cart, marked so it gets the offer's price.
	 *
	 * @param string $offer_id Offer.
	 * @return array<string, mixed>|WP_Error The cart.
	 */
	public function add_offer( string $offer_id ) {
		$current = $this->get();
		$offer   = $current['checkout_offer'] ?? null;
		if ( ! $offer || $offer['id'] !== $offer_id ) {
			return $this->error( 'zestcart_offer_gone', __( 'This offer isn’t available for your cart any more.', 'zestcart' ), 409 );
		}
		$added = $this->add( (int) $offer['product_id'], null, 1 );
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		$row   = $this->load( true );
		$items = $this->items( $row );
		$key   = self::key( (int) $offer['product_id'], null );
		if ( isset( $items[ $key ] ) ) {
			$items[ $key ]['offer'] = $offer_id;
			$this->save( $items );
		}
		return $this->get();
	}

	/**
	 * The product the slide-out cart suggests ("You might also like"), unless it's already in the cart.
	 *
	 * @param array<int, array<string, mixed>> $lines Cart lines.
	 * @return array<string, mixed>|null
	 */
	private function bump( array $lines ): ?array {
		$settings = \ZestCart\Frontend\CartDrawer::settings();
		if ( ! $settings['enabled'] || ! $lines ) {
			return null;
		}
		/**
		 * Filters which product the slide-out cart suggests (0 for none). The product
		 * must have no options and be in stock, or nothing is shown.
		 *
		 * @param int                              $id    Product ID from Settings → Checkout.
		 * @param array<int, array<string, mixed>> $lines Cart lines.
		 */
		$id = (int) apply_filters( 'zestcart_cart_bump_product_id', (int) $settings['bump_product_id'], $lines );
		if ( ! $id || in_array( $id, array_map( 'intval', array_column( $lines, 'product_id' ) ), true ) ) {
			return null;
		}
		$line = $this->purchasable->resolve( $id, null );
		if ( $line['error'] || 1 !== $line['quantity']['min'] || ( null !== $line['max_quantity'] && $line['max_quantity'] < 1 ) ) {
			return null; // Variable products need an option picked, sold-out ones can't be added, and it adds one.
		}
		return array(
			'product_id' => $id,
			'name'       => $line['name'],
			'unit_price' => Currencies::convert( $line['unit_price'], null, true ),
			'image'      => esc_url_raw( (string) $line['image'], array( 'http', 'https' ) ),
			'url'        => '' !== $line['slug'] ? esc_url_raw( \ZestCart\Frontend\Storefront::product_url( $line['slug'] ), array( 'http', 'https' ) ) : '',
			'text'       => (string) $settings['bump_text'],
		);
	}

	/**
	 * Applied coupon codes, in the order they were added.
	 *
	 * @return array<int, string>
	 */
	private function codes(): array {
		$codes = json_decode( (string) ( $this->row['coupon_codes'] ?? '' ), true );
		return is_array( $codes ) ? array_values( array_filter( $codes, 'is_string' ) ) : array();
	}

	/**
	 * Stores applied codes.
	 *
	 * @param array<int, string> $codes Codes.
	 */
	private function save_codes( array $codes ): void {
		global $wpdb;
		$row = $this->load( false );
		if ( ! $row ) {
			return;
		}
		$data = array( 'coupon_codes' => wp_json_encode( array_values( $codes ) ) );
		$wpdb->update( $wpdb->prefix . 'zestcart_carts', $data, array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->row = array_merge( $row, $data );
	}

	/**
	 * Decoded stored items keyed by line key.
	 *
	 * @param array<string, mixed> $row Cart row.
	 * @return array<string, array{product_id: int, variant_id: int|null, quantity: int}>
	 */
	private function items( array $row ): array {
		$items = json_decode( (string) $row['items'], true );
		return is_array( $items ) ? $items : array();
	}

	/**
	 * Finds the cart for this visitor's cookie, optionally creating one.
	 *
	 * @param bool $create Create when missing.
	 * @return array<string, mixed>|null
	 */
	private function load( bool $create ): ?array {
		global $wpdb;
		if ( $this->row ) {
			return $this->row;
		}
		$table = $wpdb->prefix . 'zestcart_carts';
		$token = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';

		if ( 32 === strlen( $token ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s AND status = 'active' AND expires_at > UTC_TIMESTAMP()", $token ), ARRAY_A );
			if ( $row ) {
				$this->row = $row;
				return $row;
			}
		}
		if ( ! $create ) {
			return null;
		}

		$now   = current_time( 'mysql', true );
		$token = bin2hex( random_bytes( 16 ) );
		$row   = array(
			'token'      => $token,
			'currency'   => Currencies::current(),
			'items'      => '{}',
			'status'     => 'active',
			'created_at' => $now,
			'updated_at' => $now,
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::LIFETIME ),
		);
		$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row['id'] = (int) $wpdb->insert_id;
		$this->set_cookie( $token, time() + self::LIFETIME );
		$this->row = $row;
		return $row;
	}

	/**
	 * Records the shopper's currency on the cart when they switch.
	 *
	 * @param string $currency ISO code.
	 */
	private function sync_currency( string $currency ): void {
		global $wpdb;
		if ( ! $this->row || (string) $this->row['currency'] === $currency ) {
			return;
		}
		$wpdb->update( $wpdb->prefix . 'zestcart_carts', array( 'currency' => $currency ), array( 'id' => $this->row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->row['currency'] = $currency;
	}

	/**
	 * Writes items and slides the expiry forward.
	 *
	 * @param array<string, mixed> $items Items keyed by line key.
	 */
	private function save( array $items ): void {
		global $wpdb;
		$row = $this->load( true );
		if ( ! $row ) {
			return;
		}
		// A snapshot for the abandoned-carts list (value at catalogue prices, before discounts).
		$subtotal = 0;
		foreach ( $items as $item ) {
			$line      = $this->purchasable->resolve( (int) $item['product_id'], $item['variant_id'] ? (int) $item['variant_id'] : null );
			$subtotal += $line['error'] ? 0 : Currencies::convert( $line['unit_price'], null, true ) * (int) $item['quantity'];
		}
		$data = array(
			'currency'   => Currencies::current(),
			'items'      => wp_json_encode( (object) $items ),
			'item_count' => self::count_items( $items ),
			'subtotal'   => $subtotal,
			'updated_at' => current_time( 'mysql', true ),
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::LIFETIME ),
		);
		$wpdb->update( $wpdb->prefix . 'zestcart_carts', $data, array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->row = array_merge( $row, $data );
		$this->set_count_cookie( self::count_items( $items ) );
	}

	/**
	 * Sets or clears the cart cookie.
	 *
	 * @param string $value   Token, or '' to clear.
	 * @param int    $expires Unix time.
	 */
	private function set_cookie( string $value, int $expires ): void {
		$_COOKIE[ self::COOKIE ] = $value;
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * How many items the cart holds, for the mini cart's count: the sum of the quantities.
	 *
	 * @param array<int|string, array<string, mixed>> $items Cart items or lines (each with `quantity`, and `data` when it has any).
	 */
	private static function count_items( array $items ): int {
		$count = (int) array_sum( array_column( $items, 'quantity' ) );
		/**
		 * Filters the cart's item count, shown on the mini cart. A store that sells by weight, say,
		 * can count a line of 9 × 100 g as one item.
		 *
		 * @param int   $count Sum of the quantities.
		 * @param array $items Cart items or lines.
		 */
		return max( 0, (int) apply_filters( 'zestcart_cart_item_count', $count, $items ) );
	}

	/**
	 * Item count for the mini cart. Not HttpOnly on purpose: it holds only a number,
	 * so cached pages can show the right count without a request.
	 *
	 * @param int $count Units in the cart.
	 */
	private function set_count_cookie( int $count ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COUNT_COOKIE,
			(string) $count,
			array(
				'expires'  => $count ? time() + self::LIFETIME : time() - YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Store API error.
	 *
	 * @param string $code    Code.
	 * @param string $message Shopper-facing message.
	 * @param int    $status  HTTP status.
	 */
	private function error( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
