<?php
/**
 * PayPal gateway.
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
 * PayPal Orders v2 with PayPal's hosted approval page.
 *
 * Flow: create a PayPal order → shopper approves on PayPal → back to the store,
 * where we capture → webhook confirms too. Refunds use the capture ID.
 *
 * Subscriptions renew automatically in one of two ways ("Automatic renewals"):
 *
 * - PayPal Subscriptions (PayPalBilling): the order becomes a PayPal subscription and
 *   PayPal bills each renewal itself. Needs only the Subscriptions feature on the app.
 * - Saved PayPal account (PayPal Vault): the shopper agrees once on PayPal to future
 *   payments and PayPal gives us a payment token. A paid first order saves it as part of
 *   the purchase; a free trial saves it through a set-up token with nothing charged.
 *   Renewals are then charged to the token without the shopper.
 *
 * Off: subscribers get an email with a link to pay each renewal.
 */
final class PayPal extends Gateway {

	private const ORDER_META = 'paypal_order_id';
	private const SETUP_META = 'paypal_setup_token';
	private const SAVED_META = '_paypal_vault_saved';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'paypal';
	}

	/**
	 * PayPal's supported currencies.
	 *
	 * @return array<int, string>
	 */
	public function currencies(): array {
		// PayPal's supported currencies (INR only for PayPal India accounts).
		return array( 'AUD', 'BRL', 'CAD', 'CNY', 'CZK', 'DKK', 'EUR', 'HKD', 'HUF', 'ILS', 'INR', 'JPY', 'MYR', 'MXN', 'TWD', 'NZD', 'NOK', 'PHP', 'PLN', 'GBP', 'SGD', 'SEK', 'CHF', 'THB', 'USD' );
	}

	/**
	 * Default title.
	 */
	protected function default_title(): string {
		return __( 'PayPal', 'zestcart' );
	}

	/**
	 * Description.
	 */
	public function description(): string {
		return __( 'Pay with your PayPal account, or a card through PayPal.', 'zestcart' );
	}

	/**
	 * Settings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'mode'          => array(
				'type'    => 'select',
				'label'   => __( 'Environment', 'zestcart' ),
				'default' => 'sandbox',
				'options' => array(
					'sandbox' => __( 'Sandbox (testing, no real money)', 'zestcart' ),
					'live'    => __( 'Live', 'zestcart' ),
				),
			),
			'client_id'     => array(
				'type'     => 'text',
				'label'    => __( 'Client ID', 'zestcart' ),
				'required' => true,
				'help'     => __( 'PayPal Developer Dashboard → Apps & Credentials. Use the app that matches the environment above.', 'zestcart' ),
			),
			'client_secret' => array(
				'type'     => 'password',
				'label'    => __( 'Secret', 'zestcart' ),
				'required' => true,
			),
			'webhook_id'    => array(
				'type'  => 'text',
				'label' => __( 'Webhook ID', 'zestcart' ),
				'help'  => __( 'Add the webhook URL below in your PayPal app (events: Checkout order approved, Payment capture completed, and for PayPal Subscriptions: Payment sale completed and the Billing subscription events; or simply All events), then paste the webhook’s ID here.', 'zestcart' ),
			),
			'renewals'      => array(
				'type'    => 'select',
				'label'   => __( 'Automatic renewals', 'zestcart' ),
				'default' => 'off',
				'options' => array(
					'off'           => __( 'Off: email subscribers a link to pay each renewal', 'zestcart' ),
					'subscriptions' => __( 'PayPal Subscriptions: PayPal charges each renewal', 'zestcart' ),
					'vault'         => __( 'Saved PayPal account: the store charges each renewal (PayPal Vault)', 'zestcart' ),
				),
				'help'    => __( 'Subscribers approve once on PayPal, free trials included, and renewals are charged without them. PayPal Subscriptions needs the Subscriptions feature on your PayPal app; a saved PayPal account needs the “Save payment methods” (Vault) feature, which PayPal doesn’t give every account. Set up the webhook too, so payments are recorded straight away.', 'zestcart' ),
			),
		);
	}

	/**
	 * Saves PayPal for renewals when "Automatic renewals" is on.
	 *
	 * @param int    $total    Order total.
	 * @param string $currency ISO code.
	 */
	public function can_save_payment_method( int $total, string $currency ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return 'off' !== $this->renewals() && $this->is_configured() && $this->supports_currency( $currency );
	}

	/**
	 * How subscriptions renew: off | subscriptions | vault.
	 */
	private function renewals(): string {
		$mode = (string) $this->option( 'renewals' );
		return in_array( $mode, array( 'subscriptions', 'vault' ), true ) ? $mode : 'off';
	}

	/**
	 * PayPal Subscriptions support, when it's the renewal method (or, with $any, whenever the
	 * gateway is set up: subscriptions made earlier keep billing after the setting changes).
	 *
	 * @param bool $any Regardless of the setting.
	 */
	public function billing( bool $any = false ): ?PayPalBilling {
		if ( ! $any && 'subscriptions' !== $this->renewals() ) {
			return null;
		}
		return new PayPalBilling( $this, \Closure::fromCallable( array( $this, 'api' ) ) );
	}

	/**
	 * Whether an order starts or renews a subscription.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function for_subscription( int $order_id ): bool {
		return '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::PARENT_META )
			|| '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::RENEWAL_META );
	}

	/**
	 * What PayPal shows the shopper on its pages.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	private function experience( array $order ): array {
		return array(
			'brand_name'          => mb_substr( (string) zestcart()->settings->get( 'store_name' ), 0, 127 ),
			'shipping_preference' => 'NO_SHIPPING',
			'return_url'          => $this->return_url( $order ),
			'cancel_url'          => $this->cancel_url( $order ),
		);
	}

	/**
	 * A free trial: nothing to pay today. The shopper approves future payments on PayPal
	 * (a set-up token); back at the store it becomes a payment token for the renewals.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	private function start_setup( array $order ): array {
		$response = $this->api(
			'POST',
			'/v3/vault/setup-tokens',
			array(
				'payment_source' => array(
					'paypal' => array(
						/* translators: %s: store name. */
						'description'        => mb_substr( sprintf( __( 'Subscription at %s', 'zestcart' ), (string) zestcart()->settings->get( 'store_name' ) ), 0, 127 ),
						'usage_type'         => 'MERCHANT',
						'customer_type'      => 'CONSUMER',
						'experience_context' => $this->experience( $order ) + array( 'vault_instruction' => 'ON_PAYER_APPROVAL' ),
					),
				),
			),
			'zc-setup-' . $order['order_key']
		);

		$approve = null;
		if ( Http::ok( $response ) ) {
			foreach ( (array) ( $response['body']['links'] ?? array() ) as $link ) {
				if ( 'approve' === ( $link['rel'] ?? '' ) ) {
					$approve = (string) $link['href'];
				}
			}
		}
		if ( ! $approve || empty( $response['body']['id'] ) ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: PayPal error. */
				'note'    => sprintf( __( 'PayPal couldn’t set up automatic payments: %s. If your PayPal app doesn’t have the Vault feature, turn off “Automatic renewals” in the PayPal settings.', 'zestcart' ), rtrim( $this->error_text( $response ), '. ' ) ),
				'message' => __( 'We couldn’t connect to PayPal. You haven’t been charged. Please try again.', 'zestcart' ),
			);
		}

		zestcart()->orders->update_meta( $order['id'], self::SETUP_META, (string) $response['body']['id'] );
		return array(
			'status'   => 'pending',
			'note'     => __( 'Sent to PayPal to approve automatic payments for the subscription.', 'zestcart' ),
			'redirect' => $approve,
		);
	}

	/**
	 * Back from approving a set-up token: turn it into a payment token, save it on the
	 * subscription, and the free order is paid.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function finish_setup( array $order ): void {
		$setup = (string) zestcart()->orders->meta( (int) $order['id'], self::SETUP_META );
		if ( '' === $setup || 'pending' !== $order['status'] ) {
			return;
		}
		$response = $this->api(
			'POST',
			'/v3/vault/payment-tokens',
			array(
				'payment_source' => array(
					'token' => array(
						'id'   => $setup,
						'type' => 'SETUP_TOKEN',
					),
				),
			),
			'zc-token-' . $setup
		);
		if ( ! Http::ok( $response ) || empty( $response['body']['id'] ) ) {
			/* translators: %s: PayPal error. */
			zestcart()->orders->add_note( (int) $order['id'], sprintf( __( 'PayPal didn’t save the payment method: %s', 'zestcart' ), $this->error_text( $response ) ) );
			return;
		}
		$body = (array) $response['body'];
		zestcart()->orders->payment_complete( (int) $order['id'], $setup );
		$this->save_token( (int) $order['id'], (string) $body['id'], (string) ( $body['customer']['id'] ?? '' ), (string) ( $body['payment_source']['paypal']['email_address'] ?? '' ) );
	}

	/**
	 * Saves a PayPal payment token on the order's subscriptions.
	 *
	 * @param int    $order_id Order.
	 * @param string $vault_id Payment token ID.
	 * @param string $customer PayPal customer ID.
	 * @param string $email    Payer's PayPal email, for the label.
	 */
	private function save_token( int $order_id, string $vault_id, string $customer, string $email ): void {
		if ( '' === $vault_id || '' !== (string) zestcart()->orders->meta( $order_id, self::SAVED_META ) ) {
			return; // The return page and the webhook can both get here.
		}
		zestcart()->orders->update_meta( $order_id, self::SAVED_META, $vault_id );
		zestcart()->subscriptions->save_payment_token(
			$order_id,
			$this->id(),
			array(
				'vault_id' => $vault_id,
				'customer' => $customer,
			),
			'' !== $email ? sprintf( 'PayPal (%s)', $email ) : 'PayPal'
		);
	}

	/**
	 * Charges the saved PayPal payment token for a renewal.
	 *
	 * @param array<string, mixed> $order   Renewal order.
	 * @param array<string, mixed> $token   { vault_id, customer }.
	 * @param int                  $attempt Attempt number.
	 * @return array{status: string, reference?: string, message?: string}
	 */
	public function charge_renewal( array $order, array $token, int $attempt ): array {
		if ( ! empty( $token['paypal_subscription'] ) ) {
			return (array) $this->billing( true )?->charge( $order, (string) $token['paypal_subscription'] );
		}
		$vault_id = (string) ( $token['vault_id'] ?? '' );
		if ( '' === $vault_id ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'No PayPal account is saved for this subscription.', 'zestcart' ),
			);
		}
		$response = $this->api(
			'POST',
			'/v2/checkout/orders',
			array(
				'intent'         => 'CAPTURE',
				'purchase_units' => array(
					array(
						'reference_id' => (string) $order['number'],
						'custom_id'    => (string) $order['id'],
						/* translators: %s: order number. */
						'description'  => mb_substr( sprintf( __( 'Renewal order #%s', 'zestcart' ), $order['number'] ), 0, 127 ),
						'amount'       => array(
							'currency_code' => $order['currency'],
							'value'         => $this->decimal_amount( (int) $order['total'], (string) $order['currency'] ),
						),
					),
				),
				'payment_source' => array( 'paypal' => array( 'vault_id' => $vault_id ) ),
			),
			'zc-renewal-' . $order['id'] . '-' . $attempt
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'We couldn’t reach PayPal.', 'zestcart' ),
			);
		}
		if ( ! Http::ok( $response ) ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: PayPal error. */
				'message' => sprintf( __( 'PayPal declined the payment: %s', 'zestcart' ), $this->error_text( $response ) ),
			);
		}

		$body = (array) $response['body'];
		zestcart()->orders->update_meta( (int) $order['id'], self::ORDER_META, (string) ( $body['id'] ?? '' ) );

		// A vaulted order is usually captured on creation; if PayPal left it approved, capture it now.
		if ( in_array( $body['status'] ?? '', array( 'CREATED', 'APPROVED' ), true ) && ! empty( $body['id'] ) ) {
			$captured = $this->api( 'POST', '/v2/checkout/orders/' . rawurlencode( (string) $body['id'] ) . '/capture', array(), 'zc-capture-' . $body['id'] );
			$body     = Http::ok( $captured ) ? (array) $captured['body'] : $body;
		}

		$capture = (array) ( $body['purchase_units'][0]['payments']['captures'][0] ?? array() );
		$status  = (string) ( $capture['status'] ?? '' );
		if ( 'COMPLETED' === $status && $this->amount_matches( $order, (array) ( $capture['amount'] ?? array() ) ) ) {
			return array(
				'status'    => 'paid',
				'reference' => (string) $capture['id'],
			);
		}
		if ( 'PENDING' === $status ) {
			zestcart()->orders->update_meta( (int) $order['id'], self::ORDER_META . '_capture', (string) ( $capture['id'] ?? '' ) );
			return array(
				'status'    => 'pending',
				'reference' => (string) ( $capture['id'] ?? '' ),
			);
		}
		return array(
			'status'  => 'failed',
			'message' => __( 'PayPal declined the payment.', 'zestcart' ),
		);
	}

	/**
	 * Capabilities.
	 *
	 * @return array<int, string>
	 */
	public function supports(): array {
		return 'off' !== $this->renewals() ? array( 'refunds', 'webhooks', 'subscriptions' ) : array( 'refunds', 'webhooks' );
	}

	/**
	 * Sandbox.
	 */
	public function test_mode(): bool {
		return 'live' !== $this->option( 'mode' );
	}

	/**
	 * Creates a PayPal order and sends the shopper to approve it.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	public function process( array $order ): array {
		$save = self::for_subscription( (int) $order['id'] ) && $this->can_save_payment_method( (int) $order['total'], (string) $order['currency'] );
		if ( $save && 'subscriptions' === $this->renewals() ) {
			$billing = $this->billing();
			if ( $billing && $billing->qualifies( $order ) ) {
				return $billing->start( $order );
			}
			// Several subscriptions in one order, or a renewal paid by link: a one-time payment.
			$save = false;
			if ( (int) $order['total'] <= 0 ) {
				return array(
					'status'    => 'processing',
					'reference' => 'free',
					'note'      => __( 'Nothing to pay today. PayPal can’t bill several subscriptions from one order, so renewals are paid by link.', 'zestcart' ),
				);
			}
		}
		if ( $save && (int) $order['total'] <= 0 ) {
			return $this->start_setup( $order );
		}

		$source = array(
			'experience_context' => $this->experience( $order ) + array( 'user_action' => 'PAY_NOW' ),
		);
		if ( $save ) {
			// Pay now and save PayPal for the renewals, in one approval.
			$source['attributes'] = array(
				'vault' => array(
					'store_in_vault' => 'ON_SUCCESS',
					'usage_type'     => 'MERCHANT',
					'customer_type'  => 'CONSUMER',
				),
			);
		}

		$response = $this->api(
			'POST',
			'/v2/checkout/orders',
			array(
				'intent'         => 'CAPTURE',
				'purchase_units' => array(
					array(
						'reference_id' => (string) $order['number'],
						'custom_id'    => (string) $order['id'],
						/* translators: %s: order number. */
						'description'  => mb_substr( sprintf( __( 'Order #%s', 'zestcart' ), $order['number'] ), 0, 127 ),
						'amount'       => array(
							'currency_code' => $order['currency'],
							'value'         => $this->decimal_amount( (int) $order['total'], (string) $order['currency'] ),
						),
					),
				),
				'payment_source' => array( 'paypal' => $source ),
			),
			'zc-order-' . $order['order_key'] . ( $save ? '-v' : '' )
		);

		$approve = null;
		if ( Http::ok( $response ) ) {
			foreach ( (array) ( $response['body']['links'] ?? array() ) as $link ) {
				if ( in_array( $link['rel'] ?? '', array( 'payer-action', 'approve' ), true ) ) {
					$approve = (string) $link['href'];
				}
			}
		}
		if ( ! $approve ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: PayPal error. */
				'note'    => sprintf( __( 'PayPal couldn’t start the payment: %s', 'zestcart' ), $this->error_text( $response ) ),
				'message' => __( 'We couldn’t start the PayPal payment. You haven’t been charged. Please try again.', 'zestcart' ),
			);
		}

		zestcart()->orders->update_meta( $order['id'], self::ORDER_META, (string) $response['body']['id'] );
		return array(
			'status'   => 'pending',
			/* translators: %s: PayPal order ID. */
			'note'     => sprintf( __( 'Sent to PayPal (PayPal order %s).', 'zestcart' ), $response['body']['id'] ),
			'redirect' => $approve,
		);
	}

	/**
	 * Shopper approved on PayPal and came back (?token={paypal order id}): capture.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $query Query.
	 */
	public function handle_return( array $order, array $query ): void {
		if ( '' !== (string) zestcart()->orders->meta( (int) $order['id'], PayPalBilling::SUB_META ) ) {
			$this->billing( true )?->finish( $order );
			return;
		}
		if ( '' !== (string) zestcart()->orders->meta( (int) $order['id'], self::SETUP_META ) ) {
			$this->finish_setup( $order );
			return;
		}
		$paypal_id = (string) ( $query['token'] ?? '' );
		if ( '' !== $paypal_id && zestcart()->orders->meta( $order['id'], self::ORDER_META ) === $paypal_id ) {
			$this->capture( $order['id'], $paypal_id );
		}
	}

	/**
	 * Webhook: PayPal verifies its own signature through its API.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		$webhook_id = trim( (string) $this->option( 'webhook_id' ) );
		$event      = json_decode( (string) $request->get_body(), true );
		if ( '' === $webhook_id || ! is_array( $event ) ) {
			return new WP_Error( 'zestcart_paypal_no_webhook', 'Webhook ID not set.', array( 'status' => 400 ) );
		}

		$check = $this->api(
			'POST',
			'/v1/notifications/verify-webhook-signature',
			array(
				'auth_algo'         => (string) $request->get_header( 'paypal_auth_algo' ),
				'cert_url'          => (string) $request->get_header( 'paypal_cert_url' ),
				'transmission_id'   => (string) $request->get_header( 'paypal_transmission_id' ),
				'transmission_sig'  => (string) $request->get_header( 'paypal_transmission_sig' ),
				'transmission_time' => (string) $request->get_header( 'paypal_transmission_time' ),
				'webhook_id'        => $webhook_id,
				'webhook_event'     => $event,
			)
		);
		if ( ! Http::ok( $check ) || 'SUCCESS' !== ( $check['body']['verification_status'] ?? '' ) ) {
			return new WP_Error( 'zestcart_paypal_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$resource = (array) ( $event['resource'] ?? array() );
		if ( $this->billing( true )?->webhook( (string) ( $event['event_type'] ?? '' ), $resource ) ) {
			return new WP_REST_Response( array( 'received' => true ) );
		}
		switch ( $event['event_type'] ?? '' ) {
			case 'CHECKOUT.ORDER.APPROVED':
				$order_id = (int) ( $resource['purchase_units'][0]['custom_id'] ?? 0 );
				if ( $order_id && zestcart()->orders->meta( $order_id, self::ORDER_META ) === ( $resource['id'] ?? '' ) ) {
					$this->capture( $order_id, (string) $resource['id'] );
				}
				break;
			case 'PAYMENT.CAPTURE.COMPLETED':
				$order_id = (int) ( $resource['custom_id'] ?? 0 );
				$order    = $order_id ? zestcart()->orders->find( $order_id ) : null;
				if ( $order && 'paypal' === $order['payment_method'] && $this->is_ours( $order, $resource ) ) {
					zestcart()->orders->payment_complete( $order_id, (string) ( $resource['id'] ?? '' ) );
				}
				break;
		}
		return new WP_REST_Response( array( 'received' => true ) );
	}

	/**
	 * Refund a capture.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param int                  $amount Minor units.
	 * @param string               $reason Reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) {
		$capture = (string) $order['payment_reference'];
		if ( str_starts_with( $capture, 'I-' ) ) {
			// Paid through a PayPal subscription before PayPal sent the payment's ID.
			$capture = (string) $this->billing( true )?->payment_id( $order );
		}
		if ( '' === $capture ) {
			return new WP_Error( 'zestcart_paypal_no_capture', __( 'This order has no PayPal payment to refund.', 'zestcart' ), array( 'status' => 409 ) );
		}
		$body = array(
			'amount' => array(
				'currency_code' => $order['currency'],
				'value'         => $this->decimal_amount( $amount, (string) $order['currency'] ),
			),
		);
		if ( '' !== $reason ) {
			$body['note_to_payer'] = mb_substr( $reason, 0, 255 );
		}
		$response = $this->api( 'POST', '/v2/payments/captures/' . rawurlencode( $capture ) . '/refund', $body, 'zc-refund-' . $order['id'] . '-' . $order['refunded_total'] . '-' . $amount );
		if ( ! Http::ok( $response ) ) {
			/* translators: %s: PayPal error. */
			return new WP_Error( 'zestcart_paypal_refund_failed', sprintf( __( 'PayPal refused the refund: %s', 'zestcart' ), $this->error_text( $response ) ), array( 'status' => 502 ) );
		}
		return true;
	}

	/**
	 * Whether a capture PayPal reports belongs to this order: it must come from the PayPal order
	 * this store created for it (or be the capture we're waiting on), for the order's total and
	 * currency. The order number in custom_id alone isn't enough: another site or app using the
	 * same PayPal account can send a capture with the same number.
	 *
	 * @param array<string, mixed> $order   Our order.
	 * @param array<string, mixed> $capture PayPal capture.
	 */
	private function is_ours( array $order, array $capture ): bool {
		$paypal_order = (string) ( $capture['supplementary_data']['related_ids']['order_id'] ?? '' );
		$capture_id   = (string) ( $capture['id'] ?? '' );
		$stored_order = (string) zestcart()->orders->meta( (int) $order['id'], self::ORDER_META );
		$stored_hold  = (string) zestcart()->orders->meta( (int) $order['id'], self::ORDER_META . '_capture' );
		$linked       = ( '' !== $stored_order && hash_equals( $stored_order, $paypal_order ) )
			|| ( '' !== $stored_hold && hash_equals( $stored_hold, $capture_id ) );
		return $linked && $this->amount_matches( $order, (array) ( $capture['amount'] ?? array() ) );
	}

	/**
	 * Whether a PayPal amount ({currency_code, value}) is the order's total.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param array<string, mixed> $amount PayPal amount.
	 */
	private function amount_matches( array $order, array $amount ): bool {
		$currency = strtoupper( (string) $order['currency'] );
		$value    = (string) ( $amount['value'] ?? '' );
		if ( strtoupper( (string) ( $amount['currency_code'] ?? '' ) ) !== $currency || ! is_numeric( $value ) ) {
			return false;
		}
		$decimals = (int) ( \ZestCart\Settings::currencies()[ $currency ][2] ?? 2 );
		return (int) round( (float) $value * ( 10 ** $decimals ) ) === (int) $order['total'];
	}

	/**
	 * Captures an approved PayPal order and marks ours paid.
	 *
	 * @param int    $order_id  Our order ID.
	 * @param string $paypal_id PayPal order ID.
	 */
	private function capture( int $order_id, string $paypal_id ): void {
		$response = $this->api( 'POST', '/v2/checkout/orders/' . rawurlencode( $paypal_id ) . '/capture', array(), 'zc-capture-' . $paypal_id );

		// Captured already (webhook and return both arrived): read the order instead.
		if ( ! Http::ok( $response ) && 'ORDER_ALREADY_CAPTURED' === ( $response['body']['details'][0]['issue'] ?? '' ) ) {
			$response = $this->api( 'GET', '/v2/checkout/orders/' . rawurlencode( $paypal_id ) );
		}
		if ( ! Http::ok( $response ) ) {
			/* translators: %s: PayPal error. */
			zestcart()->orders->add_note( $order_id, sprintf( __( 'PayPal capture failed: %s', 'zestcart' ), $this->error_text( $response ) ) );
			return;
		}

		$capture = (array) ( $response['body']['purchase_units'][0]['payments']['captures'][0] ?? array() );
		$status  = (string) ( $capture['status'] ?? '' );
		$order   = zestcart()->orders->find( $order_id );
		if ( ! $order || ! $this->amount_matches( $order, (array) ( $capture['amount'] ?? array() ) ) ) {
			if ( $order && in_array( $status, array( 'COMPLETED', 'PENDING' ), true ) ) {
				zestcart()->orders->set_status( $order_id, 'on-hold', __( 'PayPal captured a different amount or currency than this order’s total. Check the payment in PayPal before shipping.', 'zestcart' ) );
			}
			return;
		}
		if ( 'COMPLETED' === $status ) {
			zestcart()->orders->payment_complete( $order_id, (string) $capture['id'] );
			$this->save_vaulted( $order_id, (array) $response['body'] );
		} elseif ( 'PENDING' === $status ) {
			zestcart()->orders->update_meta( $order_id, self::ORDER_META . '_capture', (string) ( $capture['id'] ?? '' ) );
			/* translators: %s: PayPal's reason. */
			zestcart()->orders->set_status( $order_id, 'on-hold', sprintf( __( 'PayPal is holding this payment for review (%s). It will complete automatically.', 'zestcart' ), (string) ( $capture['status_details']['reason'] ?? 'pending' ) ) );
		} elseif ( in_array( $status, array( 'DECLINED', 'FAILED' ), true ) ) {
			zestcart()->orders->set_status( $order_id, 'failed', __( 'PayPal declined the payment.', 'zestcart' ) );
		}
	}

	/**
	 * A first payment that also saved PayPal for renewals: keep the payment token.
	 *
	 * @param int                  $order_id Order.
	 * @param array<string, mixed> $paypal   PayPal order, as returned by capture.
	 */
	private function save_vaulted( int $order_id, array $paypal ): void {
		$source = (array) ( $paypal['payment_source']['paypal'] ?? array() );
		$vault  = (array) ( $source['attributes']['vault'] ?? array() );
		if ( empty( $vault['id'] ) || ! self::for_subscription( $order_id ) ) {
			return;
		}
		$this->save_token( $order_id, (string) $vault['id'], (string) ( $vault['customer']['id'] ?? '' ), (string) ( $source['email_address'] ?? '' ) );
	}

	/**
	 * Calls the PayPal API with a cached OAuth token.
	 *
	 * @param string               $method      Method.
	 * @param string               $path        Path.
	 * @param array<string, mixed> $json        JSON body (POST).
	 * @param string               $request_id  PayPal-Request-Id for idempotency.
	 * @return array{status: int, body: array<mixed>}|WP_Error
	 */
	private function api( string $method, string $path, array $json = array(), string $request_id = '' ) {
		$token = $this->token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array( 'bearer' => $token );
		if ( 'POST' === $method || 'PATCH' === $method ) {
			$args['json'] = $json ? $json : new \stdClass();
		}
		if ( '' !== $request_id ) {
			$args['headers'] = array( 'PayPal-Request-Id' => $request_id );
		}
		return Http::request( $method, $this->base() . $path, $args );
	}

	/**
	 * OAuth access token, cached until shortly before it expires.
	 *
	 * @return string|WP_Error
	 */
	private function token() {
		$cache_key = 'zestcart_paypal_token_' . md5( $this->option( 'mode' ) . '|' . $this->option( 'client_id' ) );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$response = Http::request(
			'POST',
			$this->base() . '/v1/oauth2/token',
			array(
				'form'  => array( 'grant_type' => 'client_credentials' ),
				'basic' => array( (string) $this->option( 'client_id' ), (string) $this->option( 'client_secret' ) ),
			)
		);
		if ( ! Http::ok( $response ) || empty( $response['body']['access_token'] ) ) {
			return new WP_Error( 'zestcart_paypal_auth', __( 'PayPal rejected the Client ID or Secret.', 'zestcart' ) );
		}
		set_transient( $cache_key, (string) $response['body']['access_token'], max( 60, (int) ( $response['body']['expires_in'] ?? 3600 ) - 120 ) );
		return (string) $response['body']['access_token'];
	}

	/**
	 * API host for the chosen environment.
	 */
	private function base(): string {
		return 'live' === $this->option( 'mode' ) ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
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
		$body = $response['body'];
		return (string) ( $body['details'][0]['description'] ?? $body['message'] ?? 'HTTP ' . $response['status'] );
	}
}
