<?php
/**
 * Razorpay gateway.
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
 * Razorpay Payment Links (hosted page with UPI, cards, net banking, wallets).
 * No Razorpay script loads on the storefront.
 *
 * Flow: create a payment link → shopper pays on Razorpay → redirected back with
 * a signed callback, which we verify → webhook `payment_link.paid` confirms too.
 *
 * Subscriptions (cards, INR): the first order is paid through a Registration Link
 * (`subscription_registration/auth_links`), which saves a recurring card token. It
 * has no return URL, so the `invoice.paid` webhook confirms it. Each renewal creates
 * an order and a recurring payment (`payments/create/recurring`); Razorpay debits it
 * after its pre-debit window (about 36 hours) and reports `payment.captured` or
 * `payment.failed` by webhook.
 */
final class Razorpay extends Gateway {

	private const API        = 'https://api.razorpay.com/v1/';
	private const LINK_META  = 'razorpay_link_id';
	private const REF_META   = 'razorpay_reference_id';
	private const AUTH_META  = 'razorpay_auth_invoice';
	private const ORDER_META = 'razorpay_renewal_order';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'razorpay';
	}

	/**
	 * Default title.
	 */
	protected function default_title(): string {
		return __( 'Razorpay', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'UPI, cards, net banking and wallets, on Razorpay’s secure page.', 'zestcart' );
	}

	/**
	 * Settings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'key_id'         => array(
				'type'     => 'text',
				'label'    => __( 'Key ID', 'zestcart' ),
				'required' => true,
				'help'     => __( 'Razorpay Dashboard → Account & Settings → API keys. Starts with rzp_test_ for testing or rzp_live_.', 'zestcart' ),
			),
			'key_secret'     => array(
				'type'     => 'password',
				'label'    => __( 'Key secret', 'zestcart' ),
				'required' => true,
			),
			'webhook_secret' => array(
				'type'  => 'password',
				'label' => __( 'Webhook secret', 'zestcart' ),
				'help'  => __( 'Add the webhook URL below in Razorpay (events: payment_link.paid, and for subscriptions invoice.paid, payment.captured, payment.failed) with a secret of your choice, and paste the same secret here.', 'zestcart' ),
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
		return 0 === strpos( (string) $this->option( 'key_id' ), 'rzp_test_' );
	}

	/**
	 * Key format checks.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return array<string, string>
	 */
	public function validate_settings( array $values ): array {
		$key = (string) ( $values['key_id'] ?? '' );
		if ( '' !== $key && ! preg_match( '/^rzp_(test|live)_[A-Za-z0-9]+$/', $key ) ) {
			return array( 'key_id' => __( 'Razorpay Key IDs start with rzp_test_ or rzp_live_.', 'zestcart' ) );
		}
		return array();
	}

	/**
	 * Creates a payment link and sends the shopper to it.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	public function process( array $order ): array {
		if ( $this->wants_card_token( $order ) ) {
			$started = $this->registration_link( $order );
			if ( $started ) {
				return $started;
			}
		}
		// Unique per attempt (Razorpay rejects reused reference IDs), max 40 characters.
		$reference = mb_substr( $order['number'] . '-' . substr( (string) $order['order_key'], 3, 8 ), 0, 40 );
		$billing   = (array) ( $order['billing'] ?? array() );
		$customer  = array_filter(
			array(
				'name'    => trim( ( $billing['first_name'] ?? '' ) . ' ' . ( $billing['last_name'] ?? '' ) ),
				'email'   => $order['email'],
				'contact' => preg_replace( '/[^0-9+]/', '', (string) ( $billing['phone'] ?? '' ) ),
			)
		);

		$response = $this->api(
			'POST',
			'payment_links',
			array(
				'amount'          => (int) $order['total'],
				'currency'        => $order['currency'],
				'accept_partial'  => false,
				'reference_id'    => $reference,
				/* translators: 1: order number, 2: store name. */
				'description'     => mb_substr( sprintf( __( 'Order #%1$s – %2$s', 'zestcart' ), $order['number'], zestcart()->settings->get( 'store_name' ) ), 0, 2048 ),
				'customer'        => (object) $customer,
				'notify'          => array(
					'sms'   => false,
					'email' => false,
				),
				'reminder_enable' => false,
				// Unpaid orders are cancelled after the hold time, so the link stops taking money then too
				// (Razorpay's minimum is 15 minutes ahead). Otherwise a shopper could pay a cancelled order.
				'expire_by'       => time() + 60 * max( 16, (int) zestcart()->settings->get( 'hold_unpaid_minutes' ) ),
				'callback_url'    => $this->return_url( $order ),
				'callback_method' => 'get',
				'notes'           => array( 'order_id' => (string) $order['id'] ),
			)
		);

		if ( ! Http::ok( $response ) || empty( $response['body']['short_url'] ) ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: Razorpay error. */
				'note'    => sprintf( __( 'Razorpay couldn’t start the payment: %s', 'zestcart' ), $this->error_text( $response ) ),
				'message' => __( 'We couldn’t start the payment. You haven’t been charged. Please try again.', 'zestcart' ),
			);
		}

		zestcart()->orders->update_meta( $order['id'], self::LINK_META, (string) $response['body']['id'] );
		zestcart()->orders->update_meta( $order['id'], self::REF_META, $reference );
		return array(
			'status'   => 'pending',
			/* translators: %s: Razorpay payment link ID. */
			'note'     => sprintf( __( 'Sent to Razorpay (payment link %s).', 'zestcart' ), $response['body']['id'] ),
			'redirect' => (string) $response['body']['short_url'],
		);
	}

	/**
	 * Shopper is back with Razorpay's signed callback parameters.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $query Query.
	 */
	public function handle_return( array $order, array $query ): void {
		$payment_id = (string) ( $query['razorpay_payment_id'] ?? '' );
		$link_id    = (string) ( $query['razorpay_payment_link_id'] ?? '' );
		$reference  = (string) ( $query['razorpay_payment_link_reference_id'] ?? '' );
		$status     = (string) ( $query['razorpay_payment_link_status'] ?? '' );
		$signature  = (string) ( $query['razorpay_signature'] ?? '' );

		if ( zestcart()->orders->meta( $order['id'], self::LINK_META ) !== $link_id ) {
			return;
		}
		$expected = hash_hmac( 'sha256', $link_id . '|' . $reference . '|' . $status . '|' . $payment_id, (string) $this->option( 'key_secret' ) );
		if ( '' === $signature || ! hash_equals( $expected, $signature ) ) {
			zestcart()->orders->add_note( $order['id'], __( 'Ignored a Razorpay return with an invalid signature.', 'zestcart' ) );
			return;
		}
		if ( 'paid' === $status ) {
			zestcart()->orders->payment_complete( $order['id'], $payment_id );
		}
	}

	/**
	 * Webhook: verify X-Razorpay-Signature (HMAC-SHA256 of the raw body).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		$secret  = (string) $this->option( 'webhook_secret' );
		$payload = (string) $request->get_body();
		if ( '' === $secret ) {
			return new WP_Error( 'zestcart_razorpay_no_secret', 'Webhook secret not set.', array( 'status' => 400 ) );
		}
		if ( ! hash_equals( hash_hmac( 'sha256', $payload, $secret ), (string) $request->get_header( 'x_razorpay_signature' ) ) ) {
			return new WP_Error( 'zestcart_razorpay_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$event = json_decode( $payload, true );
		$type  = (string) ( $event['event'] ?? '' );

		// Subscriptions: the registration link was paid (card token saved).
		if ( 'invoice.paid' === $type ) {
			$invoice = (array) ( $event['payload']['invoice']['entity'] ?? array() );
			$payment = (array) ( $event['payload']['payment']['entity'] ?? array() );
			$id      = (int) ( $invoice['notes']['order_id'] ?? 0 );
			if ( ! $id || zestcart()->orders->meta( $id, self::AUTH_META ) !== ( $invoice['id'] ?? '' ) ) {
				return new WP_REST_Response( array( 'ignored' => true ) );
			}
			zestcart()->orders->payment_complete( $id, (string) ( $payment['id'] ?? $invoice['payment_id'] ?? '' ) );
			$this->save_token( $id, $payment );
			return new WP_REST_Response( array( 'received' => true ) );
		}
		// Or a renewal debit settled.
		if ( in_array( $type, array( 'payment.captured', 'payment.failed' ), true ) ) {
			$payment = (array) ( $event['payload']['payment']['entity'] ?? array() );
			$id      = (int) ( $payment['notes']['order_id'] ?? 0 );
			if ( ! $id || '' === (string) ( $payment['order_id'] ?? '' ) || zestcart()->orders->meta( $id, self::ORDER_META ) !== $payment['order_id'] ) {
				return new WP_REST_Response( array( 'ignored' => true ) );
			}
			if ( 'payment.captured' === $type ) {
				zestcart()->orders->payment_complete( $id, (string) $payment['id'] );
			} else {
				$order = zestcart()->orders->find( $id );
				if ( $order && 'pending' === $order['status'] ) {
					/* translators: %s: Razorpay's reason. */
					zestcart()->orders->set_status( $id, 'failed', sprintf( __( 'Razorpay couldn’t debit the saved card: %s', 'zestcart' ), (string) ( $payment['error_description'] ?? '' ) ) );
				}
			}
			return new WP_REST_Response( array( 'received' => true ) );
		}

		$link = (array) ( $event['payload']['payment_link']['entity'] ?? array() );
		$id   = (int) ( $link['notes']['order_id'] ?? 0 );
		if ( ! $id || zestcart()->orders->meta( $id, self::LINK_META ) !== ( $link['id'] ?? '' ) ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		if ( 'payment_link.paid' === $type ) {
			zestcart()->orders->payment_complete( $id, (string) ( $event['payload']['payment']['entity']['id'] ?? '' ) );
		} elseif ( in_array( $type, array( 'payment_link.expired', 'payment_link.cancelled' ), true ) ) {
			$order = zestcart()->orders->find( $id );
			if ( $order && 'pending' === $order['status'] ) {
				zestcart()->orders->set_status( $id, 'failed', __( 'The Razorpay payment link expired or was cancelled.', 'zestcart' ) );
			}
		}
		return new WP_REST_Response( array( 'received' => true ) );
	}

	/**
	 * Card tokens: INR only, and Razorpay's minimum ₹1 for the authorisation payment, so a
	 * free trial on Razorpay renews by payment link instead.
	 *
	 * @param int    $total    Order total.
	 * @param string $currency ISO code.
	 */
	public function can_save_payment_method( int $total, string $currency ): bool {
		return $this->is_configured() && 'INR' === $currency && $total >= 100;
	}

	/**
	 * Whether this order should save a card token (it starts or renews a subscription).
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function wants_card_token( array $order ): bool {
		$starts = '' !== (string) zestcart()->orders->meta( (int) $order['id'], \ZestCart\Subscriptions\Subscriptions::PARENT_META );
		$renews = '' !== (string) zestcart()->orders->meta( (int) $order['id'], \ZestCart\Subscriptions\Subscriptions::RENEWAL_META );
		$phone  = preg_replace( '/[^0-9+]/', '', (string) ( $order['billing']['phone'] ?? '' ) );
		return ( $starts || $renews ) && '' !== $phone && $this->can_save_payment_method( (int) $order['total'], (string) $order['currency'] );
	}

	/**
	 * Starts a Registration Link: the shopper pays this order and authorises later debits.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>|null Null to fall back to a plain payment link.
	 */
	private function registration_link( array $order ): ?array {
		$billing = (array) ( $order['billing'] ?? array() );
		$subs    = array();
		$ids     = json_decode( (string) zestcart()->orders->meta( (int) $order['id'], \ZestCart\Subscriptions\Subscriptions::PARENT_META ), true );
		$ids     = is_array( $ids ) ? $ids : array( (int) zestcart()->orders->meta( (int) $order['id'], \ZestCart\Subscriptions\Subscriptions::RENEWAL_META ) );
		foreach ( $ids as $sid ) {
			$sub = zestcart()->subscriptions->find( (int) $sid );
			if ( $sub ) {
				$subs[] = $sub;
			}
		}
		// The most one renewal may debit, with room for a little growth (tax changes, quantity).
		$max = 100;
		foreach ( $subs as $sub ) {
			$max = max( $max, (int) ceil( $sub['recurring_total'] * 1.5 ) );
		}
		$frequency = 'as_presented';
		if ( 1 === count( $subs ) && 1 === (int) $subs[0]['plan']['interval'] ) {
			$frequency = array(
				'week'  => 'weekly',
				'month' => 'monthly',
				'year'  => 'yearly',
			)[ $subs[0]['plan']['period'] ] ?? 'as_presented';
		}
		$response = $this->api(
			'POST',
			'subscription_registration/auth_links',
			array(
				'customer'                  => array(
					'name'    => trim( ( $billing['first_name'] ?? '' ) . ' ' . ( $billing['last_name'] ?? '' ) ),
					'email'   => $order['email'],
					'contact' => preg_replace( '/[^0-9+]/', '', (string) ( $billing['phone'] ?? '' ) ),
				),
				'type'                      => 'link',
				'amount'                    => (int) $order['total'],
				'currency'                  => 'INR',
				/* translators: 1: order number, 2: store name. */
				'description'               => mb_substr( sprintf( __( 'Order #%1$s – %2$s (saves your card for renewals)', 'zestcart' ), $order['number'], zestcart()->settings->get( 'store_name' ) ), 0, 2048 ),
				'subscription_registration' => array(
					'method'     => 'card',
					'max_amount' => $max,
					'frequency'  => $frequency,
				),
				'receipt'                   => mb_substr( 'zc-' . $order['number'] . '-' . substr( (string) $order['order_key'], 3, 6 ), 0, 40 ),
				'email_notify'              => false,
				'sms_notify'                => false,
				'notes'                     => array( 'order_id' => (string) $order['id'] ),
			)
		);
		if ( ! Http::ok( $response ) || empty( $response['body']['short_url'] ) ) {
			/* translators: %s: Razorpay error. */
			zestcart()->orders->add_note( (int) $order['id'], sprintf( __( 'Razorpay couldn’t start a card registration (%s); using a payment link, so renewals will be paid by link.', 'zestcart' ), $this->error_text( $response ) ) );
			return null;
		}
		zestcart()->orders->update_meta( (int) $order['id'], self::AUTH_META, (string) $response['body']['id'] );
		return array(
			'status'   => 'pending',
			/* translators: %s: Razorpay invoice ID. */
			'note'     => sprintf( __( 'Sent to Razorpay to pay and save the card for renewals (registration %s). Razorpay confirms by webhook.', 'zestcart' ), $response['body']['id'] ),
			'redirect' => (string) $response['body']['short_url'],
		);
	}

	/**
	 * Saves the recurring card token from the authorisation payment.
	 *
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $payment  Payment entity.
	 */
	private function save_token( int $order_id, array $payment ): void {
		$token    = (string) ( $payment['token_id'] ?? '' );
		$customer = (string) ( $payment['customer_id'] ?? '' );
		if ( '' === $token || '' === $customer || '' !== (string) zestcart()->orders->meta( $order_id, '_razorpay_token_saved' ) ) {
			return;
		}
		zestcart()->orders->update_meta( $order_id, '_razorpay_token_saved', $token );
		$label    = __( 'Card', 'zestcart' );
		$response = $this->api( 'GET', 'customers/' . rawurlencode( $customer ) . '/tokens/' . rawurlencode( $token ) );
		if ( Http::ok( $response ) && ! empty( $response['body']['card']['last4'] ) ) {
			$label = trim( (string) ( $response['body']['card']['network'] ?? 'Card' ) . ' •••• ' . $response['body']['card']['last4'] );
		}
		$order = zestcart()->orders->find( $order_id );
		zestcart()->subscriptions->save_payment_token(
			$order_id,
			$this->id(),
			array(
				'customer_id' => $customer,
				'token'       => $token,
				'email'       => (string) ( $payment['email'] ?? $order['email'] ?? '' ),
				'contact'     => (string) ( $payment['contact'] ?? '' ),
			),
			$label
		);
	}

	/**
	 * Starts a renewal debit on the saved token. Razorpay settles it later (webhook).
	 *
	 * @param array<string, mixed> $order   Renewal order.
	 * @param array<string, mixed> $token   { customer_id, token, email, contact }.
	 * @param int                  $attempt Attempt number.
	 * @return array{status: string, reference?: string, message?: string}
	 */
	public function charge_renewal( array $order, array $token, int $attempt ): array {
		$created = $this->api(
			'POST',
			'orders',
			array(
				'amount'          => (int) $order['total'],
				'currency'        => 'INR',
				'payment_capture' => true,
				'receipt'         => mb_substr( 'zc-' . $order['number'] . '-r' . $attempt, 0, 40 ),
				'notes'           => array( 'order_id' => (string) $order['id'] ),
			)
		);
		if ( ! Http::ok( $created ) || empty( $created['body']['id'] ) ) {
			return array(
				'status'  => 'failed',
				'message' => $this->error_text( $created ),
			);
		}
		$rzp_order = (string) $created['body']['id'];
		zestcart()->orders->update_meta( (int) $order['id'], self::ORDER_META, $rzp_order );
		$paid = $this->api(
			'POST',
			'payments/create/recurring',
			array(
				'email'       => (string) ( $token['email'] ?? $order['email'] ),
				'contact'     => (string) ( $token['contact'] ?? '' ),
				'amount'      => (int) $order['total'],
				'currency'    => 'INR',
				'order_id'    => $rzp_order,
				'customer_id' => (string) ( $token['customer_id'] ?? '' ),
				'token'       => (string) ( $token['token'] ?? '' ),
				'recurring'   => true,
				/* translators: %s: order number. */
				'description' => sprintf( __( 'Renewal order #%s', 'zestcart' ), $order['number'] ),
				'notes'       => array( 'order_id' => (string) $order['id'] ),
			)
		);
		if ( ! Http::ok( $paid ) || empty( $paid['body']['razorpay_payment_id'] ) ) {
			return array(
				'status'  => 'failed',
				'message' => $this->error_text( $paid ),
			);
		}
		return array(
			'status'    => 'pending',
			'reference' => (string) $paid['body']['razorpay_payment_id'],
		);
	}

	/**
	 * Refund a payment.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param int                  $amount Minor units.
	 * @param string               $reason Reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) {
		$payment = (string) $order['payment_reference'];
		if ( 0 !== strpos( $payment, 'pay_' ) ) {
			return new WP_Error( 'zestcart_razorpay_no_payment', __( 'This order has no Razorpay payment to refund.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$response = $this->api(
			'POST',
			'payments/' . rawurlencode( $payment ) . '/refund',
			array(
				'amount'  => $amount,
				'receipt' => mb_substr( 'zc-' . $order['id'] . '-' . $order['refunded_total'], 0, 40 ),
				'notes'   => array( 'reason' => mb_substr( $reason, 0, 256 ) ),
			)
		);
		if ( ! Http::ok( $response ) ) {
			/* translators: %s: Razorpay error. */
			return new WP_Error( 'zestcart_razorpay_refund_failed', sprintf( __( 'Razorpay refused the refund: %s', 'zestcart' ), $this->error_text( $response ) ), array( 'status' => 502 ) );
		}
		return true;
	}

	/**
	 * Calls the Razorpay API.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under /v1/.
	 * @param array<string, mixed> $json   JSON body.
	 * @return array{status: int, body: array<mixed>}|WP_Error
	 */
	private function api( string $method, string $path, array $json = array() ) {
		$args = array( 'basic' => array( (string) $this->option( 'key_id' ), (string) $this->option( 'key_secret' ) ) );
		if ( $json ) {
			$args['json'] = $json;
		}
		return Http::request( $method, self::API . $path, $args );
	}

	/**
	 * Human-readable error.
	 *
	 * @param array{status: int, body: array<mixed>}|WP_Error $response Response.
	 */
	private function error_text( $response ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}
		return (string) ( $response['body']['error']['description'] ?? 'HTTP ' . $response['status'] );
	}
}
