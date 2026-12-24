<?php
/**
 * Shopper returning from a provider's payment page.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Frontend;

use ZestCart\Cart\CartService;
use ZestCart\Orders\OrderRepository;
use ZestCart\Payments\Gateways;

use ZestCart\Support\QueryArg;

defined( 'ABSPATH' ) || exit;

/**
 * Handles  /?zestcart_return={gateway}&zestcart_order={order_key}[&zestcart_cancel=1][&provider args]
 * (the zc_… names of earlier versions are read too)
 *
 * - Paid: the gateway verifies with the provider and marks the order paid,
 *   then the shopper goes to the order-received page.
 * - Cancelled: the order is cancelled (stock released) and the cart refilled,
 *   then the shopper goes back to their cart.
 *
 * The order key in the URL is the secret; without it nothing happens.
 */
final class PaymentReturn {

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
	 * Cart (lazy, so plain page views never build one).
	 *
	 * @var callable(): CartService
	 */
	private $cart;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository         $orders   Orders.
	 * @param Gateways                $gateways Gateways.
	 * @param callable(): CartService $cart     Cart factory.
	 */
	public function __construct( OrderRepository $orders, Gateways $gateways, callable $cart ) {
		$this->orders   = $orders;
		$this->gateways = $gateways;
		$this->cart     = $cart;
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'template_redirect', array( $this, 'maybe_handle' ), 1 );
	}

	/**
	 * Runs only when the return parameters are present.
	 */
	public function maybe_handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the order key is the secret; providers can't send our nonce.
		if ( ! QueryArg::has( 'return' ) || ! QueryArg::has( 'order' ) ) {
			return;
		}
		$gateway_id = sanitize_key( QueryArg::get( 'return' ) );
		$key        = QueryArg::get( 'order' );
		$cancelled  = '' !== QueryArg::get( 'cancel' ) && '0' !== QueryArg::get( 'cancel' );
		$signature  = QueryArg::get( 'sig' );
		// phpcs:enable

		$order   = \ZestCart\Orders\OrderRepository::is_key( $key ) ? $this->orders->find_by_key( $key ) : null;
		$gateway = $this->gateways->get( $gateway_id );
		if ( ! $order || ! $gateway || $order['payment_method'] !== $gateway_id ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		if ( $cancelled ) {
			// Only the signed link from cancel_url() cancels. Anyone else holding the order key is
			// sent to the pay page, where the order can still be paid.
			if ( ! hash_equals( self::cancel_signature( $key ), $signature ) ) {
				wp_safe_redirect( 'pending' === $order['status'] ? self::pay_url( $order ) : self::order_received_url( $order ) );
				exit;
			}
			if ( 'pending' === $order['status'] ) {
				/* translators: %s: payment method name. */
				$this->orders->set_status( $order['id'], 'cancelled', sprintf( __( 'The customer cancelled on the %s payment page.', 'zestcart' ), $gateway->title() ) );
				$this->refill_cart( $order );
			}
			wp_safe_redirect( self::cart_url() );
			exit;
		}

		if ( 'pending' === $order['status'] ) {
			// Only the arguments this provider sends back (Gateway::return_args()).
			$query = array();
			foreach ( $gateway->return_args() as $arg ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the gateway verifies these with the provider.
				if ( isset( $_GET[ $arg ] ) && is_string( $_GET[ $arg ] ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$query[ $arg ] = sanitize_text_field( wp_unslash( $_GET[ $arg ] ) );
				}
			}
			$gateway->handle_return( $order, $query );
		}
		wp_safe_redirect( self::order_received_url( (array) $this->orders->find( $order['id'] ) ) );
		exit;
	}

	/**
	 * Signature for an order's cancel link (Gateway::cancel_url()).
	 *
	 * @param string $order_key Order key.
	 */
	public static function cancel_signature( string $order_key ): string {
		return substr( hash_hmac( 'sha256', 'zestcart-cancel|' . $order_key, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Puts a cancelled order's items back in the cart.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function refill_cart( array $order ): void {
		$cart = ( $this->cart )();
		foreach ( $order['items'] as $item ) {
			if ( $item['product_id'] ) {
				$cart->add( (int) $item['product_id'], $item['variant_id'] ? (int) $item['variant_id'] : null, (int) $item['quantity'] ); // Items that sold out meanwhile are skipped.
			}
		}
	}

	/**
	 * Link a customer uses to pay for an order the team created (or retry a failed one).
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public static function pay_url( array $order ): string {
		return add_query_arg( 'pay', $order['order_key'], Pages::url( 'checkout' ) );
	}

	/**
	 * Where shoppers land after paying.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public static function order_received_url( array $order ): string {
		/**
		 * Filters the order-received URL.
		 *
		 * @param string $url   URL.
		 * @param array  $order Order.
		 */
		return (string) apply_filters( 'zestcart_order_received_url', add_query_arg( QueryArg::name( 'order_received' ), $order['order_key'], home_url( '/' ) ), $order );
	}

	/**
	 * The cart page URL. The storefront (slice 4) provides the page.
	 */
	public static function cart_url(): string {
		/**
		 * Filters the cart page URL.
		 *
		 * @param string $url URL.
		 */
		return (string) apply_filters( 'zestcart_cart_url', home_url( '/' ) );
	}
}
