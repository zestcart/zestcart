<?php
/**
 * Checkout.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

use WP_Error;
use ZestCart\Cart\CartService;
use ZestCart\Customers\CustomerRepository;
use ZestCart\Payments\Gateways;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the shopper's cart and details into a paid (or awaiting-payment) order.
 */
final class CheckoutService {

	private const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'phone' );
	private const REQUIRED       = array( 'first_name', 'last_name', 'line1', 'city', 'postcode', 'country' );

	/**
	 * Cart.
	 *
	 * @var CartService
	 */
	private CartService $cart;

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Customers.
	 *
	 * @var CustomerRepository
	 */
	private CustomerRepository $customers;

	/**
	 * Payment gateways.
	 *
	 * @var Gateways
	 */
	private Gateways $gateways;

	/**
	 * Constructor.
	 *
	 * @param CartService        $cart      Cart.
	 * @param OrderRepository    $orders    Orders.
	 * @param CustomerRepository $customers Customers.
	 * @param Gateways           $gateways  Payment gateways.
	 */
	public function __construct( CartService $cart, OrderRepository $orders, CustomerRepository $customers, Gateways $gateways ) {
		$this->cart      = $cart;
		$this->orders    = $orders;
		$this->customers = $customers;
		$this->gateways  = $gateways;
	}

	/**
	 * Places the order.
	 *
	 * @param array<string, mixed>  $input email, billing{}, shipping{}, ship_to_billing, payment_method, customer_note.
	 * @param array<string, string> $client ip, user_agent.
	 * @return array<string, mixed>|WP_Error Confirmation data.
	 */
	public function place( array $input, array $client ) {
		if ( ! $this->cart->lock_for_checkout() ) {
			return new WP_Error( 'zestcart_checkout_busy', __( 'Your order is already being placed. Check your email or your account before trying again.', 'zestcart' ), array( 'status' => 409 ) );
		}
		try {
			$limited = $this->rate_limited( $client );
			return $limited ? $limited : $this->place_order( $input, $client );
		} finally {
			$this->cart->unlock_checkout();
		}
	}

	/**
	 * Stops one address from placing many unpaid orders: scripted checkouts that would hold all the
	 * stock (bank transfer orders keep it until paid) or make the store email order confirmations to
	 * strangers. Counts orders from the address in the last hour that still aren't paid, so customers
	 * who pay are never slowed down. Set the number with the `zestcart_checkout_unpaid_limit` filter
	 * (0 turns it off). Behind a proxy or CDN, see the `zestcart_client_ip` filter.
	 *
	 * @param array<string, string> $client Client details (ip, user_agent).
	 * @return WP_Error|null
	 */
	private function rate_limited( array $client ): ?WP_Error {
		global $wpdb;
		$ip = (string) ( $client['ip'] ?? '' );
		if ( '' === $ip || current_user_can( \ZestCart\Plugin::ORDERS_CAPABILITY ) ) {
			return null;
		}
		/**
		 * Filters how many unpaid orders one address may place in an hour. 0 turns the limit off.
		 *
		 * @param int    $limit Orders. Default 10.
		 * @param string $ip    Client address.
		 */
		$limit = (int) apply_filters( 'zestcart_checkout_unpaid_limit', 10, $ip );
		if ( $limit <= 0 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$unpaid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ip_address = %s AND paid_at IS NULL AND status IN ('pending','on-hold') AND created_at > %s", $wpdb->prefix . 'zestcart_orders', $ip, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		if ( $unpaid < $limit ) {
			return null;
		}
		return new WP_Error( 'zestcart_checkout_limit', __( 'Too many unpaid orders have been placed from your connection. Please pay for an earlier order or try again later.', 'zestcart' ), array( 'status' => 429 ) );
	}

	/**
	 * Places the order (with the cart locked; see place()).
	 *
	 * @param array<string, mixed>  $input  Checkout form.
	 * @param array<string, string> $client Client details (ip, user_agent).
	 * @return array<string, mixed>|WP_Error
	 */
	private function place_order( array $input, array $client ) {
		$needs_shipping = (bool) $this->cart->get()['needs_shipping'];
		$errors         = array();

		$email = strtolower( sanitize_email( (string) ( $input['email'] ?? '' ) ) );
		if ( ! is_email( $email ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'zestcart' );
		}

		$billing = $this->address( (array) ( $input['billing'] ?? array() ) );
		// Digital-only orders need a name and country, not a street address.
		$required = $needs_shipping ? self::REQUIRED : array( 'first_name', 'last_name', 'country' );
		foreach ( $required as $field ) {
			if ( '' === $billing[ $field ] ) {
				$errors[ "billing.$field" ] = __( 'This field is required.', 'zestcart' );
			}
		}
		if ( '' !== $billing['country'] && ! preg_match( '/^[A-Z]{2}$/', $billing['country'] ) ) {
			$errors['billing.country'] = __( 'Choose a country.', 'zestcart' );
		}

		$shipping = null;
		if ( $needs_shipping ) {
			if ( ! empty( $input['ship_to_billing'] ) || empty( $input['shipping'] ) ) {
				$shipping = $billing;
			} else {
				$shipping = $this->address( (array) $input['shipping'] );
				foreach ( self::REQUIRED as $field ) {
					if ( '' === $shipping[ $field ] ) {
						$errors[ "shipping.$field" ] = __( 'This field is required.', 'zestcart' );
					}
				}
			}
		}

		// Store-configured fields (Settings → Checkout): required, optional or hidden.
		$modes = CheckoutFields::get()['core'];
		foreach ( array( 'company', 'line2', 'state', 'phone' ) as $f ) {
			if ( 'hidden' === $modes[ $f ] ) {
				$billing[ $f ] = '';
				if ( $shipping ) {
					$shipping[ $f ] = '';
				}
				continue;
			}
			// Street-level fields are only asked when something is delivered; phone always.
			if ( 'required' === $modes[ $f ] && ( 'phone' === $f || $needs_shipping ) ) {
				if ( '' === $billing[ $f ] ) {
					$errors[ "billing.$f" ] = __( 'This field is required.', 'zestcart' );
				}
				if ( $shipping && 'phone' !== $f && empty( $input['ship_to_billing'] ) && ! empty( $input['shipping'] ) && '' === $shipping[ $f ] ) {
					$errors[ "shipping.$f" ] = __( 'This field is required.', 'zestcart' );
				}
			}
		}
		$custom = CheckoutFields::collect( (array) ( $input['fields'] ?? array() ) );
		$errors = array_merge( $errors, $custom['errors'] );

		// Shipping and tax follow the address on this form, whatever the cart had before.
		$destination = $shipping ?? $billing;
		if ( '' !== $destination['country'] ) {
			$this->cart->set_destination( $destination );
		}
		$rate_id = sanitize_text_field( (string) ( $input['shipping_rate'] ?? '' ) );
		if ( $needs_shipping && '' !== $rate_id && is_wp_error( $this->cart->choose_rate( $rate_id ) ) ) {
			$errors['shipping_rate'] = __( 'That delivery option isn’t available for this address. Please choose another.', 'zestcart' );
		}

		// A free trial already used with this email is charged today; for_checkout() tells the shopper first.
		if ( ! isset( $errors['email'] ) ) {
			$this->cart->set_checkout_email( $email );
		}
		$cart = $this->cart->for_checkout();
		if ( is_wp_error( $cart ) ) {
			return $cart;
		}
		if ( $needs_shipping && '' !== $destination['country'] && ! isset( $errors['shipping_rate'] ) ) {
			if ( $cart['shipping']['unavailable'] ) {
				$errors['shipping_rate'] = __( 'Sorry, we don’t deliver to this address yet.', 'zestcart' );
			} elseif ( null === $cart['shipping']['selected'] ) {
				$errors['shipping_rate'] = __( 'Choose a delivery option.', 'zestcart' );
			}
		}

		// Accounts: sign up during checkout, or require one when guest checkout is off.
		$signed_in = is_user_logged_in();
		$create    = ! $signed_in && ! empty( $input['create_account'] ) && zestcart()->settings->get( 'account_registration' );
		$password  = (string) ( $input['account_password'] ?? '' );
		if ( $create ) {
			$weak = \ZestCart\Customers\Accounts::password_problem( $password );
			if ( $weak ) {
				$errors['account_password'] = $weak;
			}
			if ( ! isset( $errors['email'] ) && email_exists( $email ) ) {
				$errors['email'] = __( 'An account already uses this email. Log in to continue, or untick “Create an account”.', 'zestcart' );
			}
		} elseif ( ! $signed_in && ! zestcart()->settings->get( 'guest_checkout' ) ) {
			$errors['create_account'] = __( 'Log in or create an account to check out.', 'zestcart' );
		} elseif ( ! $signed_in && ! empty( $cart['recurring'] ) ) {
			// Subscribers manage, pause and cancel from My account, so they need one.
			$errors['create_account'] = zestcart()->settings->get( 'account_registration' )
				? __( 'Subscriptions need an account so you can manage them. Tick “Create an account”, or log in.', 'zestcart' )
				: __( 'Log in to buy a subscription.', 'zestcart' );
		}

		$method  = sanitize_key( (string) ( $input['payment_method'] ?? '' ) );
		$gateway = $this->gateways->enabled( \ZestCart\Support\Currencies::current() )[ $method ] ?? null;
		// Nothing to pay today (a free trial, a 100% coupon): no payment method needed.
		$free = 0 === (int) $cart['totals']['total'];
		// …unless it's a free trial and the chosen method can save a card for the renewals: then it sets the card up.
		$save_card = ! empty( $cart['recurring'] ) && $gateway && $gateway->can_save_payment_method( (int) $cart['totals']['total'], (string) $cart['currency'] );
		if ( ! $gateway && ! $free ) {
			$errors['payment_method'] = __( 'Choose how you’d like to pay.', 'zestcart' );
		}

		/**
		 * Filters checkout field errors. Add-ons that add checkout fields validate them here.
		 * Keys are input paths (e.g. `billing.vat_number`); values are shopper-facing messages.
		 *
		 * @param array<string, string> $errors Errors so far.
		 * @param array                 $input  Raw checkout input.
		 * @param array                 $lines  Cart lines.
		 */
		$errors = (array) apply_filters( 'zestcart_checkout_errors', $errors, $input, $cart['lines'] );

		// The shopper saw a total; never charge a different one without showing it first.
		if ( ! $errors && isset( $input['expected_total'] ) && (int) $input['expected_total'] !== (int) $cart['totals']['total'] ) {
			return new WP_Error(
				'zestcart_totals_changed',
				/* translators: %s: new order total. */
				sprintf( __( 'Your total is now %s. Please check it and place your order again.', 'zestcart' ), \ZestCart\Support\Money::format( (int) $cart['totals']['total'], (string) $cart['currency'] ) ),
				array(
					'status' => 409,
					'total'  => (int) $cart['totals']['total'],
				)
			);
		}

		// Per-customer coupon limits need the email, so they're checked here rather than in the cart.
		if ( ! $errors && $cart['coupons'] ) {
			// Signed in: counted by account, whatever email was typed.
			$account = is_user_logged_in() ? (int) $this->customers->for_user( wp_get_current_user() )['id'] : 0;
			foreach ( $cart['coupons'] as $applied ) {
				$coupon = zestcart()->coupons->find( (int) $applied['id'] );
				if ( $coupon && null !== $coupon['usage_limit_per_customer'] && zestcart()->coupons->uses_by( $coupon['code'], $email, $account ) >= $coupon['usage_limit_per_customer'] ) {
					return new WP_Error(
						'zestcart_coupon_customer_limit',
						/* translators: %s: coupon code. */
						sprintf( __( 'You’ve already used coupon %s. Remove it to continue.', 'zestcart' ), $coupon['code'] ),
						array(
							'status' => 409,
							'coupon' => $coupon['code'],
						)
					);
				}
			}
		}

		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_checkout',
				__( 'Please check the highlighted fields.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		if ( $create ) {
			$registered = zestcart()->accounts->register(
				array(
					'email'      => $email,
					'password'   => $password,
					'first_name' => $billing['first_name'],
					'last_name'  => $billing['last_name'],
				)
			);
			if ( is_wp_error( $registered ) ) {
				return $registered;
			}
		}

		$profile = array(
			'first_name' => $billing['first_name'],
			'last_name'  => $billing['last_name'],
			'phone'      => $billing['phone'],
			'billing'    => $billing,
			'shipping'   => $shipping ?? array(),
		);
		if ( is_user_logged_in() ) {
			// Orders belong to the account, whatever email was typed. The address book stays current
			// once the account's address is confirmed; before that the record may be a guest's, so it
			// isn't changed.
			$linked      = $this->customers->for_user( wp_get_current_user() );
			$customer_id = (int) $linked['id'];
			if ( ! empty( $linked['claimed'] ) ) {
				$this->customers->update( $customer_id, $profile );
			}
		} else {
			$customer_id = $this->customers->upsert( $email, $profile );
		}

		$addresses = array( 'billing' => $billing + array( 'email' => $email ) );
		if ( $shipping ) {
			$addresses['shipping'] = $shipping;
		}

		/**
		 * Filters the order header just before the order is created.
		 *
		 * @param array $header Order header (customer_id, email, currency, totals, payment_method, …).
		 * @param array $input  Raw checkout input.
		 */
		$header = (array) apply_filters(
			'zestcart_checkout_order_data',
			array(
				'customer_id'     => $customer_id,
				'email'           => $email,
				'currency'        => $cart['currency'],
				'totals'          => $cart['totals'],
				'payment_method'  => $gateway ? $method : '',
				'shipping_method' => (string) $cart['shipping']['method'],
				'shipping_rate'   => (string) ( $cart['shipping']['selected'] ?? '' ),
				'tax_lines'       => $cart['tax_lines'],
				'coupons'         => $cart['coupons'],
				'customer_note'   => 'hidden' === $modes['customer_note'] ? '' : sanitize_textarea_field( (string) ( $input['customer_note'] ?? '' ) ),
				'fields'          => $custom['values'],
				'ip_address'      => $client['ip'] ?? '',
				'user_agent'      => $client['user_agent'] ?? '',
			),
			$input
		);

		$order = $this->orders->create( $header, $cart['lines'], $addresses );
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		// The delivery option chosen (method and courier service), for shipping labels later.
		foreach ( (array) ( $cart['shipping']['rates'] ?? array() ) as $rate ) {
			if ( ( $rate['id'] ?? null ) === ( $cart['shipping']['selected'] ?? '' ) ) {
				$this->orders->update_meta(
					(int) $order['id'],
					'shipping_choice',
					(string) wp_json_encode(
						array(
							'rate_id'   => (string) $rate['id'],
							'method_id' => (int) $rate['method_id'],
							'type'      => (string) $rate['type'],
							'service'   => (string) ( $rate['service'] ?? '' ),
							'label'     => (string) $rate['label'],
						)
					)
				);
			}
		}

		if ( ! empty( $cart['discounts'] ) ) {
			$this->orders->update_meta( (int) $order['id'], 'automatic_discounts', (string) wp_json_encode( $cart['discounts'] ) );
		}

		// Ticked "Email me news and offers": keep what they agreed to and when, on the order.
		if ( zestcart()->settings->get( 'marketing_opt_in' ) && ! empty( $input['marketing_opt_in'] ) ) {
			$this->orders->update_meta(
				(int) $order['id'],
				'marketing_consent',
				(string) wp_json_encode(
					array(
						'at'   => gmdate( 'c' ),
						'text' => \ZestCart\Customers\CustomerRepository::marketing_label(),
					)
				)
			);
			// Signed in: the account's customer record, whatever email was typed for this order.
			$record = $this->customers->find( $customer_id );
			$this->customers->set_marketing( $record ? (string) $record['email'] : $email, true, 'checkout' );
		}

		if ( ! empty( $cart['recurring'] ) ) {
			zestcart()->subscriptions->create_for_order( $order, $cart['lines'], $cart['recurring'], $addresses );
		}

		if ( $free && ! $save_card ) {
			$this->orders->payment_complete( (int) $order['id'], 'free' );
			$order  = (array) $this->orders->find( (int) $order['id'] );
			$result = array();
		} else {
			$started = $this->start_payment( $order, $gateway );
			if ( is_wp_error( $started ) ) {
				return $started;
			}
			$order  = $started['order'];
			$result = $started['result'];
		}

		// Paid or awaiting payment: the cart has become this order.
		$this->cart->convert( (int) $order['id'] );

		/**
		 * Fires after checkout completes and payment was started.
		 *
		 * @param array $order The order.
		 */
		do_action( 'zestcart_checkout_completed', $order );

		return array(
			'order'        => array(
				'id'                   => $order['id'],
				'number'               => $order['number'],
				'status'               => $order['status'],
				'order_key'            => $order['order_key'],
				'total'                => $order['total'],
				'currency'             => $order['currency'],
				'payment_method'       => $gateway ? $gateway->title() : __( 'Nothing to pay today', 'zestcart' ),
				'payment_instructions' => $order['payment_instructions'],
			),
			'redirect'     => $result['redirect'] ?? null,
			'received_url' => \ZestCart\Frontend\PaymentReturn::order_received_url( $order ),
		);
	}

	/**
	 * Pays for an existing order (one the team created, or one whose payment failed).
	 *
	 * @param string $key            Order key.
	 * @param string $payment_method Gateway ID.
	 * @return array<string, mixed>|WP_Error Same shape as place().
	 */
	public function pay( string $key, string $payment_method ) {
		$order = $this->orders->find_by_key( $key );
		if ( ! $order ) {
			return new WP_Error( 'zestcart_not_found', __( 'We couldn’t find that order.', 'zestcart' ), array( 'status' => 404 ) );
		}
		if ( ! self::payable( $order ) ) {
			return new WP_Error( 'zestcart_not_payable', __( 'This order doesn’t need paying.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$gateway = $this->gateways->enabled( (string) $order['currency'] )[ sanitize_key( $payment_method ) ] ?? null;
		if ( ! $gateway ) {
			return new WP_Error(
				'zestcart_invalid_checkout',
				__( 'Choose how you’d like to pay.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => array( 'payment_method' => __( 'Choose how you’d like to pay.', 'zestcart' ) ),
				)
			);
		}
		if ( 'failed' === $order['status'] ) {
			$reopened = $this->orders->set_status( (int) $order['id'], 'pending' );
			if ( is_wp_error( $reopened ) ) {
				return $reopened;
			}
		}
		$this->orders->set_payment_method( (int) $order['id'], $gateway->id() );
		$started = $this->start_payment( (array) $this->orders->find( (int) $order['id'] ), $gateway );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$order = $started['order'];
		return array(
			'order'        => array(
				'id'        => $order['id'],
				'number'    => $order['number'],
				'status'    => $order['status'],
				'order_key' => $order['order_key'],
				'total'     => $order['total'],
				'currency'  => $order['currency'],
			),
			'redirect'     => $started['result']['redirect'] ?? null,
			'received_url' => \ZestCart\Frontend\PaymentReturn::order_received_url( $order ),
		);
	}

	/**
	 * Whether a shopper can pay for this order now.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public static function payable( array $order ): bool {
		return in_array( $order['status'], array( 'pending', 'failed' ), true ) && (int) $order['total'] > 0;
	}

	/**
	 * Hands an order to a gateway and records the outcome. Shared by checkout and the
	 * pay-for-order page (orders created in the admin).
	 *
	 * @param array<string, mixed>       $order   Order.
	 * @param \ZestCart\Payments\Gateway $gateway Gateway.
	 * @return array{order: array<string, mixed>, result: array<string, mixed>}|WP_Error Declined payments are a WP_Error.
	 */
	public function start_payment( array $order, \ZestCart\Payments\Gateway $gateway ) {
		$result = $gateway->process( $order );
		$this->orders->add_note( $order['id'], $result['note'] );
		if ( ! empty( $result['instructions'] ) ) {
			$this->orders->set_payment_instructions( $order['id'], $result['instructions'] );
		}
		if ( 'processing' === $result['status'] && ! empty( $result['reference'] ) ) {
			$this->orders->payment_complete( $order['id'], (string) $result['reference'] );
		} elseif ( $result['status'] !== $order['status'] ) {
			$this->orders->set_status( $order['id'], $result['status'] );
		}

		$order = (array) $this->orders->find( $order['id'] );

		// Declined: the failed order keeps a record (and gave its stock back); the shopper keeps their cart to try again.
		if ( 'failed' === $order['status'] ) {
			return new WP_Error(
				'zestcart_payment_failed',
				! empty( $result['message'] ) ? (string) $result['message'] : __( 'Your payment didn’t go through and you haven’t been charged. Try again or choose another payment method.', 'zestcart' ),
				array(
					'status' => 402,
					'order'  => $order['number'],
				)
			);
		}

		return array(
			'order'  => $order,
			'result' => $result,
		);
	}

	/**
	 * Cleans one address.
	 *
	 * @param array<string, mixed> $raw Raw input.
	 * @return array<string, string>
	 */
	private function address( array $raw ): array {
		$clean = array();
		foreach ( self::ADDRESS_FIELDS as $field ) {
			$value           = trim( sanitize_text_field( (string) ( $raw[ $field ] ?? '' ) ) );
			$clean[ $field ] = mb_substr( 'country' === $field ? strtoupper( $value ) : $value, 0, 'line1' === $field || 'line2' === $field ? 255 : 100 );
		}
		return $clean;
	}
}
