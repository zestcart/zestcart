<?php
/**
 * Stripe gateway.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Payments;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use ZestCart\Support\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Stripe Checkout (hosted page). Card details are entered on Stripe, never on
 * the store, and the storefront loads no Stripe scripts.
 *
 * Flow: create a Checkout Session → shopper pays on Stripe → back to the store,
 * where the session is checked with Stripe → webhook confirms too (covers
 * shoppers who close the tab). Refunds go through the Refunds API.
 *
 * Subscriptions: orders that start or renew a subscription get a Stripe Customer and
 * save the card (`setup_future_usage=off_session`; a free trial uses a set-up session
 * instead of a payment). Renewals are charged off-session with a PaymentIntent.
 */
final class StripeCheckout extends Gateway {

	private const API              = 'https://api.stripe.com/v1/';
	private const SESSION_META     = 'stripe_session_id';
	private const SIGNATURE_LEEWAY = 300;

	/**
	 * ID.
	 */
	public function id(): string {
		return 'stripe';
	}

	/**
	 * Default title.
	 */
	protected function default_title(): string {
		return __( 'Card (Stripe)', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Pay securely by card on Stripe’s checkout page.', 'zestcart' );
	}

	/**
	 * Settings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'secret_key'     => array(
				'type'     => 'password',
				'label'    => __( 'Secret key', 'zestcart' ),
				'required' => true,
				'help'     => __( 'Stripe Dashboard → Developers → API keys. Starts with sk_test_ for testing or sk_live_ for real payments.', 'zestcart' ),
			),
			'webhook_secret' => array(
				'type'  => 'password',
				'label' => __( 'Webhook signing secret', 'zestcart' ),
				'help'  => __( 'Starts with whsec_. Add the webhook URL below in Stripe (events: checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.expired, payment_intent.succeeded, payment_intent.payment_failed) and paste its signing secret here.', 'zestcart' ),
			),
		);
	}

	/**
	 * Capabilities.
	 *
	 * @return array<int, string>
	 */
	public function supports(): array {
		return array( 'refunds', 'webhooks', 'subscriptions' );
	}

	/**
	 * Test keys.
	 */
	public function test_mode(): bool {
		return 0 === strpos( (string) $this->option( 'secret_key' ), 'sk_test_' ) || 0 === strpos( (string) $this->option( 'secret_key' ), 'rk_test_' );
	}

	/**
	 * Key format checks.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return array<string, string>
	 */
	public function validate_settings( array $values ): array {
		$errors = array();
		$key    = (string) ( $values['secret_key'] ?? '' );
		if ( '' !== $key && ! preg_match( '/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/', $key ) ) {
			$errors['secret_key'] = __( 'This doesn’t look like a Stripe secret key. It starts with sk_test_ or sk_live_.', 'zestcart' );
		}
		$hook = (string) ( $values['webhook_secret'] ?? '' );
		if ( '' !== $hook && 0 !== strpos( $hook, 'whsec_' ) ) {
			$errors['webhook_secret'] = __( 'Webhook signing secrets start with whsec_.', 'zestcart' );
		}
		return $errors;
	}

	/**
	 * Creates a Checkout Session and sends the shopper to it.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	public function process( array $order ): array {
		$store = (string) zestcart()->settings->get( 'store_name' );
		$form  = array(
			'mode'                   => 'payment',
			'client_reference_id'    => (string) $order['id'],
			'customer_email'         => $order['email'],
			// {CHECKOUT_SESSION_ID} is filled in by Stripe; it must stay unencoded.
			'success_url'            => $this->return_url( $order ) . '&session_id={CHECKOUT_SESSION_ID}',
			'cancel_url'             => $this->cancel_url( $order ),
			'metadata[order_id]'     => (string) $order['id'],
			'metadata[order_number]' => (string) $order['number'],
		);
		if ( (int) $order['total'] > 0 ) {
			$form += array(
				'line_items[0][quantity]'                 => 1,
				'line_items[0][price_data][currency]'     => strtolower( $order['currency'] ),
				'line_items[0][price_data][unit_amount]'  => $order['total'],
				/* translators: 1: order number, 2: store name. */
				'line_items[0][price_data][product_data][name]' => sprintf( __( 'Order #%1$s – %2$s', 'zestcart' ), $order['number'], $store ),
				'payment_intent_data[metadata][order_id]' => (string) $order['id'],
				/* translators: %s: order number. */
				'payment_intent_data[description]'        => sprintf( __( 'Order #%s', 'zestcart' ), $order['number'] ),
			);
		}

		// Subscriptions: save the card for renewals, on a Stripe Customer.
		if ( self::for_subscription( (int) $order['id'] ) ) {
			$customer = $this->customer_for( $order );
			if ( '' !== $customer ) {
				unset( $form['customer_email'] );
				$form['customer'] = $customer;
				if ( (int) $order['total'] > 0 ) {
					$form['payment_intent_data[setup_future_usage]'] = 'off_session';
				} else {
					// A free trial: nothing to pay today, just set the card up.
					$form['mode']                                  = 'setup';
					$form['currency']                              = strtolower( $order['currency'] );
					$form['setup_intent_data[metadata][order_id]'] = (string) $order['id'];
				}
			}
		}

		$response = $this->api( 'POST', 'checkout/sessions', $form, 'zc-session-' . $order['order_key'] . '-' . $order['total'] );

		if ( ! Http::ok( $response ) || empty( $response['body']['url'] ) ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: Stripe error. */
				'note'    => sprintf( __( 'Stripe couldn’t start the payment: %s', 'zestcart' ), $this->error_text( $response ) ),
				'message' => __( 'We couldn’t start the card payment. You haven’t been charged. Please try again.', 'zestcart' ),
			);
		}

		zestcart()->orders->update_meta( $order['id'], self::SESSION_META, (string) $response['body']['id'] );
		return array(
			'status'   => 'pending',
			/* translators: %s: Stripe Checkout Session ID. */
			'note'     => sprintf( __( 'Sent to Stripe Checkout (session %s).', 'zestcart' ), $response['body']['id'] ),
			'redirect' => (string) $response['body']['url'],
		);
	}

	/**
	 * Shopper is back: ask Stripe whether the session was paid.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $query Query.
	 */
	public function handle_return( array $order, array $query ): void {
		$session_id = (string) ( $query['session_id'] ?? '' );
		if ( '' === $session_id || zestcart()->orders->meta( $order['id'], self::SESSION_META ) !== $session_id ) {
			return;
		}
		$response = $this->api( 'GET', 'checkout/sessions/' . rawurlencode( $session_id ) );
		if ( Http::ok( $response ) ) {
			$this->apply_session( $order['id'], $response['body'] );
		}
	}

	/**
	 * When an unpaid Stripe order is cancelled (by the shopper, the unpaid-order timer or an admin),
	 * close its Checkout page too. Stripe keeps a session open for 24 hours, so without this a shopper
	 * could still pay for an order that was already cancelled.
	 *
	 * @param mixed $id   Order ID.
	 * @param mixed $from Old status.
	 * @param mixed $to   New status.
	 */
	public static function on_order_status( $id, $from, $to ): void {
		if ( 'pending' !== $from || 'cancelled' !== $to ) {
			return;
		}
		$order = zestcart()->orders->find( (int) $id );
		if ( ! $order || 'stripe' !== $order['payment_method'] ) {
			return;
		}
		$session = (string) zestcart()->orders->meta( (int) $id, self::SESSION_META );
		$gateway = zestcart()->gateways->get( 'stripe' );
		if ( '' === $session || ! $gateway instanceof self || ! $gateway->is_configured() ) {
			return;
		}
		// Fails harmlessly if the session already ended (paid or expired).
		$gateway->api( 'POST', 'checkout/sessions/' . rawurlencode( $session ) . '/expire' );
	}

	/**
	 * Webhook: verify the Stripe-Signature header, then act on Checkout events.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		$secret  = (string) $this->option( 'webhook_secret' );
		$payload = (string) $request->get_body();
		if ( '' === $secret ) {
			return new WP_Error( 'zestcart_stripe_no_secret', 'Webhook signing secret not set.', array( 'status' => 400 ) );
		}
		if ( ! self::verify_signature( $payload, (string) $request->get_header( 'stripe_signature' ), $secret, time() ) ) {
			return new WP_Error( 'zestcart_stripe_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$event   = json_decode( $payload, true );
		$type    = (string) ( $event['type'] ?? '' );
		$session = (array) ( $event['data']['object'] ?? array() );

		// Renewal charges that Stripe settled later (e.g. still processing when we asked).
		if ( in_array( $type, array( 'payment_intent.succeeded', 'payment_intent.payment_failed' ), true ) ) {
			$id    = (int) ( $session['metadata']['order_id'] ?? 0 );
			$order = $id ? zestcart()->orders->find( $id ) : null;
			if ( ! $order || zestcart()->orders->meta( $id, '_renewal_charge' ) !== ( $session['id'] ?? '' ) ) {
				return new WP_REST_Response( array( 'ignored' => true ) );
			}
			if ( 'payment_intent.succeeded' === $type ) {
				zestcart()->orders->payment_complete( $id, (string) $session['id'] );
			} elseif ( in_array( $order['status'], array( 'pending' ), true ) ) {
				zestcart()->orders->set_status( $id, 'failed', __( 'Stripe declined the renewal charge.', 'zestcart' ) );
			}
			return new WP_REST_Response( array( 'received' => true ) );
		}
		$id    = (int) ( $session['client_reference_id'] ?? 0 );
		$order = $id ? zestcart()->orders->find( $id ) : null;

		// Only sessions this store created for this order.
		if ( ! $order || 'stripe' !== $order['payment_method'] || zestcart()->orders->meta( $id, self::SESSION_META ) !== ( $session['id'] ?? '' ) ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		if ( in_array( $type, array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' ), true ) ) {
			$this->apply_session( $id, $session );
		} elseif ( in_array( $type, array( 'checkout.session.expired', 'checkout.session.async_payment_failed' ), true ) && 'pending' === $order['status'] ) {
			zestcart()->orders->set_status( $id, 'failed', __( 'Stripe reports the payment did not complete.', 'zestcart' ) );
		}
		return new WP_REST_Response( array( 'received' => true ) );
	}

	/**
	 * Refund through Stripe.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param int                  $amount Minor units.
	 * @param string               $reason Reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) {
		$intent = (string) $order['payment_reference'];
		if ( 0 !== strpos( $intent, 'pi_' ) ) {
			return new WP_Error( 'zestcart_stripe_no_payment', __( 'This order has no Stripe payment to refund.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$response = $this->api(
			'POST',
			'refunds',
			array(
				'payment_intent'     => $intent,
				'amount'             => $amount,
				'metadata[order_id]' => (string) $order['id'],
				'metadata[reason]'   => mb_substr( $reason, 0, 500 ),
			),
			'zc-refund-' . $order['id'] . '-' . $order['refunded_total'] . '-' . $amount
		);
		if ( ! Http::ok( $response ) ) {
			/* translators: %s: Stripe error. */
			return new WP_Error( 'zestcart_stripe_refund_failed', sprintf( __( 'Stripe refused the refund: %s', 'zestcart' ), $this->error_text( $response ) ), array( 'status' => 502 ) );
		}
		return true;
	}

	/**
	 * Verifies a Stripe-Signature header ("t=…,v1=…,v1=…") against the raw payload.
	 *
	 * @param string $payload Raw body.
	 * @param string $header  Header value.
	 * @param string $secret  whsec_… signing secret.
	 * @param int    $now     Current time (injectable for tests).
	 */
	public static function verify_signature( string $payload, string $header, string $secret, int $now ): bool {
		$timestamp  = 0;
		$signatures = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			if ( 't' === $pair[0] ) {
				$timestamp = (int) $pair[1];
			} elseif ( 'v1' === $pair[0] ) {
				$signatures[] = $pair[1];
			}
		}
		if ( ! $timestamp || ! $signatures || abs( $now - $timestamp ) > self::SIGNATURE_LEEWAY ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Marks the order paid when a session says so.
	 *
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $session  Checkout Session object.
	 */
	private function apply_session( int $order_id, array $session ): void {
		if ( 'setup' === ( $session['mode'] ?? '' ) ) {
			if ( 'complete' === ( $session['status'] ?? '' ) && ! empty( $session['setup_intent'] ) ) {
				zestcart()->orders->payment_complete( $order_id, (string) $session['setup_intent'] );
				$this->save_card( $order_id, 'setup_intents/' . rawurlencode( (string) $session['setup_intent'] ) );
			}
			return;
		}
		if ( 'paid' === ( $session['payment_status'] ?? '' ) ) {
			zestcart()->orders->payment_complete( $order_id, (string) ( $session['payment_intent'] ?? '' ) );
			if ( self::for_subscription( $order_id ) && ! empty( $session['payment_intent'] ) ) {
				$this->save_card( $order_id, 'payment_intents/' . rawurlencode( (string) $session['payment_intent'] ) );
			}
		}
	}

	/**
	 * Whether an order starts or renews a subscription (so its card should be saved).
	 *
	 * @param int $order_id Order ID.
	 */
	private static function for_subscription( int $order_id ): bool {
		return '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::PARENT_META )
			|| '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::RENEWAL_META );
	}

	/**
	 * The Stripe Customer for this shopper: one saved on an earlier subscription, or a new one.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function customer_for( array $order ): string {
		if ( $order['customer_id'] ) {
			foreach ( zestcart()->subscriptions->list(
				array(
					'customer_id' => (int) $order['customer_id'],
					'per_page'    => 100,
				)
			)['items'] as $sub ) {
				if ( 'stripe' === ( $sub['_token']['gateway'] ?? '' ) && ! empty( $sub['_token']['data']['customer'] ) ) {
					return (string) $sub['_token']['data']['customer'];
				}
			}
		}
		$billing  = (array) ( $order['billing'] ?? array() );
		$response = $this->api(
			'POST',
			'customers',
			array_filter(
				array(
					'email'                 => $order['email'],
					'name'                  => trim( ( $billing['first_name'] ?? '' ) . ' ' . ( $billing['last_name'] ?? '' ) ),
					'metadata[customer_id]' => (string) ( $order['customer_id'] ?? '' ),
				)
			),
			'zc-customer-' . $order['order_key']
		);
		if ( ! Http::ok( $response ) || empty( $response['body']['id'] ) ) {
			/* translators: %s: Stripe error. */
			zestcart()->orders->add_note( (int) $order['id'], sprintf( __( 'Couldn’t create a Stripe customer to save the card (%s); renewals will be paid by link.', 'zestcart' ), $this->error_text( $response ) ) );
			return '';
		}
		return (string) $response['body']['id'];
	}

	/**
	 * Reads the card from a PaymentIntent or SetupIntent and saves it on the order's subscriptions.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $path     payment_intents/pi_… or setup_intents/seti_….
	 */
	private function save_card( int $order_id, string $path ): void {
		if ( '' !== (string) zestcart()->orders->meta( $order_id, '_stripe_card_saved' ) ) {
			return; // The return page and the webhook can both get here.
		}
		$response = $this->api( 'GET', $path . '?expand[]=payment_method' );
		$intent   = Http::ok( $response ) ? (array) $response['body'] : array();
		$method   = (array) ( $intent['payment_method'] ?? array() );
		if ( empty( $intent['customer'] ) || empty( $method['id'] ) ) {
			zestcart()->orders->add_note( $order_id, __( 'Stripe didn’t return a saved card; renewals will be paid by link.', 'zestcart' ) );
			return;
		}
		zestcart()->orders->update_meta( $order_id, '_stripe_card_saved', (string) $method['id'] );
		$card  = (array) ( $method['card'] ?? array() );
		$label = isset( $card['last4'] ) ? trim( ucfirst( (string) ( $card['brand'] ?? 'card' ) ) . ' •••• ' . $card['last4'] ) : __( 'Card', 'zestcart' );
		zestcart()->subscriptions->save_payment_token(
			$order_id,
			$this->id(),
			array(
				'customer'       => (string) $intent['customer'],
				'payment_method' => (string) $method['id'],
			),
			$label
		);
	}

	/**
	 * Saves cards on Stripe: yes, whenever Stripe is set up.
	 *
	 * @param int    $total    Order total.
	 * @param string $currency ISO code.
	 */
	public function can_save_payment_method( int $total, string $currency ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		return $this->is_configured();
	}

	/**
	 * Charges the saved card for a renewal, off-session.
	 *
	 * @param array<string, mixed> $order   Renewal order.
	 * @param array<string, mixed> $token   { customer, payment_method }.
	 * @param int                  $attempt Attempt number.
	 * @return array{status: string, reference?: string, message?: string}
	 */
	public function charge_renewal( array $order, array $token, int $attempt ): array {
		$response = $this->api(
			'POST',
			'payment_intents',
			array(
				'amount'             => (int) $order['total'],
				'currency'           => strtolower( (string) $order['currency'] ),
				'customer'           => (string) ( $token['customer'] ?? '' ),
				'payment_method'     => (string) ( $token['payment_method'] ?? '' ),
				'off_session'        => 'true',
				'confirm'            => 'true',
				/* translators: %s: order number. */
				'description'        => sprintf( __( 'Renewal order #%s', 'zestcart' ), $order['number'] ),
				'metadata[order_id]' => (string) $order['id'],
			),
			'zc-renewal-' . $order['id'] . '-' . $attempt
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'We couldn’t reach the card network.', 'zestcart' ),
			);
		}
		$body = (array) $response['body'];
		if ( Http::ok( $response ) ) {
			$id = (string) ( $body['id'] ?? '' );
			zestcart()->orders->update_meta( (int) $order['id'], '_renewal_charge', $id );
			if ( 'succeeded' === ( $body['status'] ?? '' ) ) {
				return array(
					'status'    => 'paid',
					'reference' => $id,
				);
			}
			if ( 'processing' === ( $body['status'] ?? '' ) ) {
				return array(
					'status'    => 'pending',
					'reference' => $id,
				);
			}
			return array(
				'status'  => 'failed',
				'message' => __( 'Your bank asked you to confirm this payment.', 'zestcart' ),
			);
		}
		$error = (array) ( $body['error'] ?? array() );
		return array(
			'status'  => 'failed',
			'message' => 'authentication_required' === ( $error['code'] ?? '' ) || 'authentication_required' === ( $error['decline_code'] ?? '' )
				? __( 'Your bank asked you to confirm this payment.', 'zestcart' )
				: (string) ( $error['message'] ?? __( 'Your card was declined.', 'zestcart' ) ),
		);
	}

	/**
	 * Calls the Stripe API.
	 *
	 * @param string               $method      Method.
	 * @param string               $path        Path under /v1/.
	 * @param array<string, mixed> $form        Form fields.
	 * @param string               $idempotency Idempotency key for POSTs.
	 * @return array{status: int, body: array<mixed>}|WP_Error
	 */
	private function api( string $method, string $path, array $form = array(), string $idempotency = '' ) {
		$args = array(
			'bearer'  => (string) $this->option( 'secret_key' ),
			'headers' => array( 'Stripe-Version' => '2024-06-20' ),
		);
		if ( $form ) {
			$args['form'] = $form;
		}
		if ( '' !== $idempotency ) {
			$args['headers']['Idempotency-Key'] = $idempotency;
		}
		return Http::request( $method, self::API . $path, $args );
	}

	/**
	 * Human-readable error from a Stripe response.
	 *
	 * @param array{status: int, body: array<mixed>}|WP_Error $response Response.
	 */
	private function error_text( $response ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}
		return (string) ( $response['body']['error']['message'] ?? 'HTTP ' . $response['status'] );
	}
}
