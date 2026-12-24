<?php
/**
 * PayPal Subscriptions: PayPal bills each renewal itself.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Payments;

use Closure;
use ZestCart\Subscriptions\Subscriptions;
use ZestCart\Support\Http;

defined( 'ABSPATH' ) || exit;

/**
 * "Automatic renewals: PayPal Subscriptions" for the PayPal gateway.
 *
 * - At checkout an order that starts one subscription becomes a PayPal subscription: a plan
 *   (one per product, currency, billing period and trial shape, made once and reused) with
 *   this order's prices set on the subscription itself. The shopper approves it on PayPal.
 *   A free trial is a free first cycle; a first payment that differs from the renewals (a
 *   sign-up fee, other items, a coupon) is a first cycle at that price.
 * - PayPal then charges each renewal on its own schedule. ZestCart still makes the renewal
 *   order on the due date and marks it paid when PayPal's payment arrives (webhook, the
 *   hourly check, or the charge PayPal made a little early).
 * - If PayPal charges more than a renewal order's total (a discount or a credit ZestCart
 *   applied), the difference is refunded at once.
 * - Cancelling, pausing, keeping and plan changes in ZestCart are copied to PayPal, and a
 *   subscription the customer cancels in PayPal is set to end in ZestCart.
 *
 * Works without the PayPal Vault feature, which many PayPal accounts (India among them)
 * aren't given.
 */
final class PayPalBilling {

	/**
	 * Order meta: the PayPal subscription an order started.
	 */
	public const SUB_META = 'paypal_subscription_id';

	/**
	 * Order meta: "pending" while a first payment's PayPal ID hasn't arrived, then the ID.
	 */
	private const FIRST_META = '_paypal_first_payment';

	/**
	 * Option: PayPal product and plan IDs made so far, per environment and app.
	 */
	private const CACHE = 'zestcart_paypal_billing';

	/**
	 * The gateway.
	 *
	 * @var PayPal
	 */
	private PayPal $gateway;

	/**
	 * Calls the PayPal API (the gateway's own authenticated caller).
	 *
	 * @var Closure
	 */
	private Closure $api;

	/**
	 * A payment PayPal just reported, used by charge() instead of asking PayPal again.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $incoming = null;

	/**
	 * True while copying a change that came from PayPal, so it isn't sent back.
	 *
	 * @var bool
	 */
	private static bool $from_paypal = false;

	/**
	 * Constructor.
	 *
	 * @param PayPal  $gateway Gateway.
	 * @param Closure $api     fn( string $method, string $path, array $json = [], string $request_id = '' ).
	 */
	public function __construct( PayPal $gateway, Closure $api ) {
		$this->gateway = $gateway;
		$this->api     = $api;
	}

	/**
	 * Hooks that keep PayPal in step with ZestCart.
	 */
	public static function register(): void {
		add_action( 'zestcart_subscription_cancel_scheduled', array( self::class, 'on_change' ) );
		add_action( 'zestcart_subscription_paused', array( self::class, 'on_change' ) );
		add_action( 'zestcart_subscription_kept', array( self::class, 'on_change' ) );
		add_action( 'zestcart_subscription_resumed', array( self::class, 'on_change' ) );
		add_action( 'zestcart_subscription_ended', array( self::class, 'on_change' ) );
		add_action( 'zestcart_subscription_switched', array( self::class, 'on_switch' ) );
		// Before the runner, so a renewal PayPal already paid isn't treated as unpaid.
		add_action( Subscriptions::HOOK, array( self::class, 'reconcile_all' ), 5 );
	}

	/**
	 * The billing helper of the PayPal gateway, when PayPal Subscriptions is the renewal method.
	 */
	private static function current(): ?self {
		$gateway = zestcart()->gateways->get( 'paypal' );
		return $gateway instanceof PayPal ? $gateway->billing() : null;
	}

	/**
	 * The PayPal subscription behind a ZestCart subscription, or ''.
	 *
	 * @param array<string, mixed>|null $sub Subscription (hydrated).
	 */
	private static function paypal_id( ?array $sub ): string {
		$token = $sub['_token'] ?? null;
		return is_array( $token ) && 'paypal' === ( $token['gateway'] ?? '' ) ? (string) ( $token['data']['paypal_subscription'] ?? '' ) : '';
	}

	// ---- Checkout ----

	/**
	 * Whether this order can become a PayPal subscription: it starts exactly one subscription,
	 * and PayPal can bill its period.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function qualifies( array $order ): bool {
		return null !== $this->subscription_of( $order ) && null !== $this->frequency( (array) $this->subscription_of( $order )['plan'] );
	}

	/**
	 * The one subscription an order starts, or null.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, mixed>|null
	 */
	private function subscription_of( array $order ): ?array {
		$ids = json_decode( (string) zestcart()->orders->meta( (int) $order['id'], Subscriptions::PARENT_META ), true );
		if ( ! is_array( $ids ) || 1 !== count( $ids ) ) {
			return null;
		}
		$sub = zestcart()->subscriptions->find( (int) reset( $ids ) );
		return $sub && 'pending' === $sub['status'] ? $sub : null;
	}

	/**
	 * PayPal's billing frequency for a plan, or null when PayPal can't bill it.
	 *
	 * @param array<string, mixed> $plan Plan.
	 * @return array{interval_unit: string, interval_count: int}|null
	 */
	private function frequency( array $plan ): ?array {
		$units = array(
			'day'   => array( 'DAY', 365 ),
			'week'  => array( 'WEEK', 52 ),
			'month' => array( 'MONTH', 12 ),
			'year'  => array( 'YEAR', 1 ),
		);
		$unit  = $units[ (string) ( $plan['period'] ?? '' ) ] ?? null;
		$count = (int) ( $plan['interval'] ?? 1 );
		if ( ! $unit || $count < 1 || $count > $unit[1] || (int) ( $plan['trial_days'] ?? 0 ) > 365 ) {
			return null;
		}
		return array(
			'interval_unit'  => $unit[0],
			'interval_count' => $count,
		);
	}

	/**
	 * Creates the PayPal subscription for a new order and sends the shopper to approve it.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	public function start( array $order ): array {
		$sub      = (array) $this->subscription_of( $order );
		$plan     = (array) $sub['plan'];
		$currency = (string) $order['currency'];
		$today    = (int) $order['total'];
		$renewal  = (int) ( $sub['recurring']['total'] ?? 0 );
		$trial    = (int) ( $plan['trial_days'] ?? 0 );
		$length   = null === $plan['length'] ? 0 : (int) $plan['length'];
		$shape    = $trial > 0 ? 'trial' : ( $today === $renewal ? 'plain' : 'first' );

		if ( $renewal <= 0 || ( 'first' === $shape && 1 === $length ) || ( 'plain' === $shape && $today <= 0 ) ) {
			return $this->not_possible( __( 'this order can’t be set up as a PayPal subscription', 'zestcart' ) );
		}

		$plan_id = $this->plan( $sub, $shape, $length );
		if ( '' === $plan_id ) {
			return $this->not_possible( $this->last_error );
		}

		$money  = fn( int $minor ): array => array(
			'currency_code' => $currency,
			'value'         => $this->money( $minor, $currency ),
		);
		$cycles = array();
		$seq    = 1;
		if ( 'first' === $shape ) {
			$cycles[] = array(
				'sequence'       => $seq++,
				'total_cycles'   => 1,
				'pricing_scheme' => array( 'fixed_price' => $money( $today ) ),
			);
		} elseif ( 'trial' === $shape ) {
			++$seq; // The free trial cycle has no price to set.
		}
		$cycles[] = array(
			'sequence'       => $seq,
			'total_cycles'   => $this->regular_cycles( $shape, $length ),
			'pricing_scheme' => array( 'fixed_price' => $money( $renewal ) ),
		);
		$prefs    = array(
			'auto_bill_outstanding'     => true,
			'payment_failure_threshold' => 3,
		);
		if ( 'trial' === $shape && $today > 0 ) {
			// Paid today with a free trial (a sign-up fee, or other items in the order).
			$prefs['setup_fee']                = $money( $today );
			$prefs['setup_fee_failure_action'] = 'CANCEL';
		}

		$billing  = (array) ( $sub['billing'] ?? array() );
		$name     = array_filter(
			array(
				'given_name' => mb_substr( (string) ( $billing['first_name'] ?? '' ), 0, 140 ),
				'surname'    => mb_substr( (string) ( $billing['last_name'] ?? '' ), 0, 140 ),
			)
		);
		$body     = array(
			'plan_id'             => $plan_id,
			'custom_id'           => 'zc-' . $sub['id'],
			'subscriber'          => array_filter(
				array(
					'email_address' => (string) $order['email'],
					'name'          => $name ? $name : null,
				)
			),
			'application_context' => array(
				'brand_name'          => mb_substr( (string) zestcart()->settings->get( 'store_name' ), 0, 127 ),
				'shipping_preference' => 'NO_SHIPPING',
				'user_action'         => 'SUBSCRIBE_NOW',
				'return_url'          => $this->gateway->return_url( $order ),
				'cancel_url'          => $this->gateway->cancel_url( $order ),
			),
			'plan'                => array(
				'billing_cycles'      => $cycles,
				'payment_preferences' => $prefs,
			),
		);
		$response = ( $this->api )( 'POST', '/v1/billing/subscriptions', $body, 'zc-sub-' . $order['order_key'] );

		$approve = '';
		foreach ( Http::ok( $response ) ? (array) ( $response['body']['links'] ?? array() ) : array() as $link ) {
			if ( 'approve' === ( $link['rel'] ?? '' ) ) {
				$approve = (string) $link['href'];
			}
		}
		if ( '' === $approve || empty( $response['body']['id'] ) ) {
			return $this->not_possible( $this->error( $response ) );
		}
		zestcart()->orders->update_meta( (int) $order['id'], self::SUB_META, (string) $response['body']['id'] );
		return array(
			'status'   => 'pending',
			/* translators: %s: PayPal subscription ID. */
			'note'     => sprintf( __( 'Sent to PayPal to approve the subscription (PayPal subscription %s).', 'zestcart' ), $response['body']['id'] ),
			'redirect' => $approve,
		);
	}

	/**
	 * Regular cycles for a fixed-length plan (0 = until cancelled). $length counts every payment.
	 *
	 * @param string $shape  trial | first | plain.
	 * @param int    $length Payments in all (0 = no end).
	 */
	private function regular_cycles( string $shape, int $length ): int {
		if ( $length <= 0 ) {
			return 0;
		}
		return 'first' === $shape ? $length - 1 : $length;
	}

	/**
	 * Why checkout couldn't start, for the order notes; the shopper sees a plain message.
	 *
	 * @param string $why Reason.
	 * @return array<string, string>
	 */
	private function not_possible( string $why ): array {
		return array(
			'status'  => 'failed',
			/* translators: %s: PayPal error. */
			'note'    => sprintf( __( 'PayPal couldn’t start the subscription: %s. If your PayPal app doesn’t have the Subscriptions feature, turn it on in the PayPal Developer Dashboard or switch “Automatic renewals” off.', 'zestcart' ), rtrim( $why, '. ' ) ),
			'message' => __( 'We couldn’t connect to PayPal. You haven’t been charged. Please try again.', 'zestcart' ),
		);
	}

	/**
	 * Last API error, for notes.
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * The PayPal plan for a subscription's product, currency, period and shape: made once,
	 * then reused (prices are set on each subscription).
	 *
	 * @param array<string, mixed> $sub    Subscription.
	 * @param string               $shape  trial | first | plain.
	 * @param int                  $length Payments in all (0 = no end).
	 */
	private function plan( array $sub, string $shape, int $length ): string {
		$plan     = (array) $sub['plan'];
		$currency = (string) $sub['currency'];
		$freq     = (array) $this->frequency( $plan );
		$trial    = (int) ( $plan['trial_days'] ?? 0 );
		$key      = implode( '|', array( (int) $sub['product_id'], $currency, $freq['interval_unit'], $freq['interval_count'], $shape, 'trial' === $shape ? $trial : 0, $length ) );
		$cache    = $this->cache();
		if ( ! empty( $cache['plans'][ $key ] ) ) {
			return (string) $cache['plans'][ $key ];
		}

		$product = $this->product( $sub );
		if ( '' === $product ) {
			return '';
		}
		// Placeholder prices: every subscription sets its own.
		$price  = array(
			'fixed_price' => array(
				'currency_code' => $currency,
				'value'         => $this->money( max( 1, (int) ( $sub['recurring']['total'] ?? 1 ) ), $currency ),
			),
		);
		$cycles = array();
		$seq    = 1;
		if ( 'trial' === $shape ) {
			$cycles[] = array(
				'frequency'    => array(
					'interval_unit'  => 'DAY',
					'interval_count' => $trial,
				),
				'tenure_type'  => 'TRIAL',
				'sequence'     => $seq++,
				'total_cycles' => 1,
			);
		} elseif ( 'first' === $shape ) {
			$cycles[] = array(
				'frequency'      => $freq,
				'tenure_type'    => 'TRIAL',
				'sequence'       => $seq++,
				'total_cycles'   => 1,
				'pricing_scheme' => $price,
			);
		}
		$cycles[] = array(
			'frequency'      => $freq,
			'tenure_type'    => 'REGULAR',
			'sequence'       => $seq,
			'total_cycles'   => $this->regular_cycles( $shape, $length ),
			'pricing_scheme' => $price,
		);
		/* translators: 1: product, 2: currency. */
		$name     = mb_substr( sprintf( __( '%1$s (%2$s)', 'zestcart' ), (string) $sub['name'], $currency ), 0, 127 );
		$response = ( $this->api )(
			'POST',
			'/v1/billing/plans',
			array(
				'product_id'          => $product,
				'name'                => $name,
				'status'              => 'ACTIVE',
				'billing_cycles'      => $cycles,
				'payment_preferences' => array(
					'auto_bill_outstanding'     => true,
					'payment_failure_threshold' => 3,
				),
			),
			'zc-plan-' . md5( $this->scope() . '|' . $key )
		);
		if ( ! Http::ok( $response ) || empty( $response['body']['id'] ) ) {
			$this->last_error = $this->error( $response );
			return '';
		}
		$cache                  = $this->cache();
		$cache['plans'][ $key ] = (string) $response['body']['id'];
		$this->save_cache( $cache );
		return (string) $response['body']['id'];
	}

	/**
	 * The PayPal catalog product for a ZestCart product, made once.
	 *
	 * @param array<string, mixed> $sub Subscription.
	 */
	private function product( array $sub ): string {
		$id    = (int) $sub['product_id'];
		$cache = $this->cache();
		if ( ! empty( $cache['products'][ $id ] ) ) {
			return (string) $cache['products'][ $id ];
		}
		$response = ( $this->api )(
			'POST',
			'/v1/catalogs/products',
			array(
				'name' => mb_substr( (string) $sub['name'], 0, 127 ),
				'type' => 'SERVICE',
			),
			'zc-product-' . md5( $this->scope() . '|' . $id )
		);
		if ( ! Http::ok( $response ) || empty( $response['body']['id'] ) ) {
			$this->last_error = $this->error( $response );
			return '';
		}
		$cache                    = $this->cache();
		$cache['products'][ $id ] = (string) $response['body']['id'];
		$this->save_cache( $cache );
		return (string) $response['body']['id'];
	}

	/**
	 * Products and plans made for this environment and app.
	 *
	 * @return array{products: array<int, string>, plans: array<string, string>}
	 */
	private function cache(): array {
		$all  = get_option( self::CACHE, array() );
		$mine = is_array( $all ) ? (array) ( $all[ $this->scope() ] ?? array() ) : array();
		return array(
			'products' => (array) ( $mine['products'] ?? array() ),
			'plans'    => (array) ( $mine['plans'] ?? array() ),
		);
	}

	/**
	 * Saves the cache for this environment and app.
	 *
	 * @param array<string, mixed> $mine Products and plans.
	 */
	private function save_cache( array $mine ): void {
		$all                   = get_option( self::CACHE, array() );
		$all                   = is_array( $all ) ? $all : array();
		$all[ $this->scope() ] = $mine;
		update_option( self::CACHE, $all, false );
	}

	/**
	 * Products and plans belong to one PayPal app in one environment.
	 */
	private function scope(): string {
		return md5( (string) $this->gateway->option( 'mode' ) . '|' . (string) $this->gateway->option( 'client_id' ) );
	}

	/**
	 * Back from PayPal, or PayPal says the subscription is active: the order is paid (with the
	 * first payment, when there is one today) and the subscription keeps PayPal for renewals.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function finish( array $order ): void {
		$order_id  = (int) $order['id'];
		$paypal_id = (string) zestcart()->orders->meta( $order_id, self::SUB_META );
		if ( '' === $paypal_id || 'pending' !== $order['status'] ) {
			return;
		}
		$response = ( $this->api )( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $paypal_id ) );
		if ( ! Http::ok( $response ) ) {
			/* translators: %s: PayPal error. */
			zestcart()->orders->add_note( $order_id, sprintf( __( 'Couldn’t read the PayPal subscription: %s', 'zestcart' ), $this->error( $response ) ) );
			return;
		}
		$paypal = (array) $response['body'];
		$sub    = $this->subscription_of( $order );
		$ours   = $sub ? 'zc-' . $sub['id'] : '';
		if ( ! $sub || (string) ( $paypal['custom_id'] ?? '' ) !== $ours || 'ACTIVE' !== ( $paypal['status'] ?? '' ) ) {
			return; // Not approved (yet), or not ours.
		}

		$email = (string) ( $paypal['subscriber']['email_address'] ?? '' );
		if ( (int) $order['total'] <= 0 ) {
			zestcart()->orders->payment_complete( $order_id, $paypal_id );
			$this->save_token( $order_id, $paypal_id, $email );
			return;
		}
		// Paid today: the payment usually arrives within seconds of the approval.
		$sale = $this->unrecorded_payment( $paypal_id, (string) ( $paypal['create_time'] ?? '' ) );
		$this->save_token( $order_id, $paypal_id, $email );
		if ( $sale ) {
			$this->record( $order_id, $sale );
			return;
		}
		// PayPal lists a payment a few minutes after taking it; the subscription shows it at once.
		$last  = (array) ( $paypal['billing_info']['last_payment'] ?? array() );
		$taken = $this->sale( $paypal_id, (array) ( $last['amount'] ?? array() ) );
		$fresh = strtotime( (string) ( $last['time'] ?? '' ) ) >= strtotime( (string) ( $paypal['create_time'] ?? '' ) ) - HOUR_IN_SECONDS;
		if ( $taken && $fresh && $taken['amount'] === (int) $order['total'] && strtoupper( (string) $order['currency'] ) === $taken['currency'] ) {
			zestcart()->orders->update_meta( $order_id, self::FIRST_META, 'pending' );
			zestcart()->orders->add_note( $order_id, __( 'PayPal took the first payment. Its payment ID is added when PayPal sends it.', 'zestcart' ) );
			zestcart()->orders->payment_complete( $order_id, $paypal_id );
			return;
		}
		zestcart()->orders->add_note( $order_id, __( 'PayPal subscription approved; waiting for PayPal to confirm the first payment.', 'zestcart' ) );
	}

	/**
	 * A first payment recorded before PayPal gave its ID: put the ID on the order (refunds need it).
	 *
	 * @param array<string, mixed>                             $order     Order paid with the subscription ID as its reference.
	 * @param string                                           $paypal_id PayPal subscription.
	 * @param array{id: string, amount: int, currency: string} $sale      Payment.
	 */
	private function fill_first_payment( array $order, string $paypal_id, array $sale ): bool {
		global $wpdb;
		if ( 'pending' !== (string) zestcart()->orders->meta( (int) $order['id'], self::FIRST_META ) || (string) $order['payment_reference'] !== $paypal_id || $sale['amount'] !== (int) $order['total'] ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'zestcart_orders', array( 'payment_reference' => $sale['id'] ), array( 'id' => (int) $order['id'] ) );
		zestcart()->orders->update_meta( (int) $order['id'], self::FIRST_META, $sale['id'] );
		/* translators: %s: PayPal payment ID. */
		zestcart()->orders->add_note( (int) $order['id'], sprintf( __( 'PayPal payment ID: %s.', 'zestcart' ), $sale['id'] ) );
		return true;
	}

	/**
	 * The PayPal payment ID of an order paid through a PayPal subscription, looked up if PayPal
	 * hadn't sent it yet. '' when unknown.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function payment_id( array $order ): string {
		$reference = (string) $order['payment_reference'];
		if ( ! str_starts_with( $reference, 'I-' ) ) {
			return $reference;
		}
		$sale = $this->unrecorded_payment( $reference, (string) ( $order['paid_at'] ?? '' ) );
		if ( $sale && $this->fill_first_payment( $order, $reference, $sale ) ) {
			return $sale['id'];
		}
		return '';
	}

	/**
	 * Keeps the PayPal subscription on the ZestCart subscription for its renewals.
	 *
	 * @param int    $order_id  Order.
	 * @param string $paypal_id PayPal subscription.
	 * @param string $email     Payer's PayPal email.
	 */
	private function save_token( int $order_id, string $paypal_id, string $email ): void {
		if ( '' !== (string) zestcart()->orders->meta( $order_id, '_paypal_subscription_saved' ) ) {
			return;
		}
		zestcart()->orders->update_meta( $order_id, '_paypal_subscription_saved', $paypal_id );
		zestcart()->subscriptions->save_payment_token(
			$order_id,
			'paypal',
			array( 'paypal_subscription' => $paypal_id ),
			'' !== $email ? sprintf( 'PayPal (%s)', $email ) : 'PayPal'
		);
	}

	// ---- Renewals ----

	/**
	 * A renewal order is due: PayPal bills it on its own, so this only looks for that payment.
	 *
	 * @param array<string, mixed> $order     Renewal order.
	 * @param string               $paypal_id PayPal subscription.
	 * @return array{status: string, reference?: string, message?: string}
	 */
	public function charge( array $order, string $paypal_id ): array {
		if ( '' === (string) zestcart()->orders->meta( (int) $order['id'], Subscriptions::RENEWAL_META ) ) {
			// A plan change's difference: PayPal Subscriptions only bills the regular amount.
			return array(
				'status'  => 'failed',
				'message' => __( 'PayPal bills only the regular amount automatically.', 'zestcart' ),
			);
		}
		$sale           = self::$incoming ?? $this->unrecorded_payment( $paypal_id, gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $order['created_at'] . ' UTC' ) - 5 * DAY_IN_SECONDS ) );
		self::$incoming = null;
		if ( $sale ) {
			$this->settle_excess( $order, $sale );
			return array(
				'status'    => 'paid',
				'reference' => (string) $sale['id'],
			);
		}
		return array(
			'status'    => 'pending',
			'reference' => $paypal_id,
		);
	}

	/**
	 * PayPal charged more than the order (a discount or a credit ZestCart applied): refund the
	 * difference. Less than the order: flag it for the store.
	 *
	 * @param array<string, mixed>                             $order Order.
	 * @param array{id: string, amount: int, currency: string} $sale  Payment.
	 */
	private function settle_excess( array $order, array $sale ): void {
		$over = $sale['amount'] - (int) $order['total'];
		if ( 0 === $over ) {
			return;
		}
		if ( $over < 0 ) {
			/* translators: %s: amount. */
			zestcart()->orders->add_note( (int) $order['id'], sprintf( __( '⚠ PayPal charged %s less than this order’s total. Collect the rest from the customer, or refund the order.', 'zestcart' ), \ZestCart\Support\Money::format( -$over, (string) $order['currency'] ) ) );
			return;
		}
		$response = ( $this->api )(
			'POST',
			'/v2/payments/captures/' . rawurlencode( $sale['id'] ) . '/refund',
			array(
				'amount'        => array(
					'currency_code' => (string) $order['currency'],
					'value'         => $this->money( $over, (string) $order['currency'] ),
				),
				'note_to_payer' => __( 'The part of your subscription payment above this renewal’s price (a discount or credit) is refunded.', 'zestcart' ),
			),
			'zc-excess-' . $sale['id']
		);
		zestcart()->orders->add_note(
			(int) $order['id'],
			Http::ok( $response )
				/* translators: %s: amount. */
				? sprintf( __( 'PayPal charged the subscription’s regular price; %s above this order’s total was refunded to the customer.', 'zestcart' ), \ZestCart\Support\Money::format( $over, (string) $order['currency'] ) )
				/* translators: 1: amount, 2: PayPal error. */
				: sprintf( __( '⚠ PayPal charged %1$s more than this order’s total and the refund of the difference failed (%2$s). Refund it in PayPal.', 'zestcart' ), \ZestCart\Support\Money::format( $over, (string) $order['currency'] ), $this->error( $response ) )
		);
	}

	/**
	 * The earliest completed PayPal payment for a subscription since $since that no order holds.
	 *
	 * @param string $paypal_id PayPal subscription.
	 * @param string $since     ISO time to look from ('' = the last 40 days).
	 * @return array{id: string, amount: int, currency: string}|null
	 */
	private function unrecorded_payment( string $paypal_id, string $since ): ?array {
		$start    = '' !== $since ? (int) strtotime( $since ) - HOUR_IN_SECONDS : time() - 40 * DAY_IN_SECONDS;
		$response = ( $this->api )(
			'GET',
			'/v1/billing/subscriptions/' . rawurlencode( $paypal_id ) . '/transactions?' . http_build_query(
				array(
					'start_time' => gmdate( 'Y-m-d\TH:i:s\Z', $start ),
					'end_time'   => gmdate( 'Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS ),
				)
			)
		);
		if ( ! Http::ok( $response ) ) {
			return null;
		}
		$found = array();
		foreach ( (array) ( $response['body']['transactions'] ?? array() ) as $t ) {
			// A payment that was later partly refunded still paid for its period.
			if ( ! in_array( $t['status'] ?? '', array( 'COMPLETED', 'PARTIALLY_REFUNDED' ), true ) || empty( $t['id'] ) ) {
				continue;
			}
			$sale = $this->sale( (string) $t['id'], (array) ( $t['amount_with_breakdown']['gross_amount'] ?? array() ) );
			if ( $sale && ! $this->recorded( $sale['id'] ) ) {
				$found[ (string) ( $t['time'] ?? '' ) . $sale['id'] ] = $sale;
			}
		}
		ksort( $found );
		return $found ? reset( $found ) : null;
	}

	/**
	 * A payment in minor units.
	 *
	 * @param string               $id     PayPal payment ID.
	 * @param array<string, mixed> $amount {currency_code, value} or {currency, total}.
	 * @return array{id: string, amount: int, currency: string}|null
	 */
	private function sale( string $id, array $amount ): ?array {
		$currency = strtoupper( (string) ( $amount['currency_code'] ?? $amount['currency'] ?? '' ) );
		$value    = (string) ( $amount['value'] ?? $amount['total'] ?? '' );
		if ( '' === $id || '' === $currency || ! is_numeric( $value ) ) {
			return null;
		}
		$decimals = (int) ( \ZestCart\Settings::currencies()[ $currency ][2] ?? 2 );
		return array(
			'id'       => $id,
			'amount'   => (int) round( (float) $value * ( 10 ** $decimals ) ),
			'currency' => $currency,
		);
	}

	/**
	 * Whether an order already holds this PayPal payment.
	 *
	 * @param string $payment PayPal payment ID.
	 */
	private function recorded( string $payment ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE payment_reference = %s LIMIT 1', $wpdb->prefix . 'zestcart_orders', $payment ) );
	}

	/**
	 * Marks an order paid with a PayPal subscription payment.
	 *
	 * @param int                                              $order_id Order.
	 * @param array{id: string, amount: int, currency: string} $sale     Payment.
	 */
	private function record( int $order_id, array $sale ): void {
		$order = zestcart()->orders->find( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( strtoupper( (string) $order['currency'] ) !== $sale['currency'] ) {
			zestcart()->orders->set_status( $order_id, 'on-hold', __( 'PayPal charged the subscription in a different currency than this order. Check the payment in PayPal.', 'zestcart' ) );
			return;
		}
		$this->settle_excess( $order, $sale );
		zestcart()->orders->payment_complete( $order_id, $sale['id'] );
	}

	// ---- PayPal's notices ----

	/**
	 * Handles a subscription webhook event. Returns false for events that aren't about subscriptions.
	 *
	 * @param string               $type     Event type.
	 * @param array<string, mixed> $data Event resource.
	 */
	public function webhook( string $type, array $data ): bool {
		switch ( $type ) {
			case 'PAYMENT.SALE.COMPLETED':
				$paypal_id = (string) ( $data['billing_agreement_id'] ?? '' );
				$sale      = $this->sale( (string) ( $data['id'] ?? '' ), (array) ( $data['amount'] ?? array() ) );
				if ( '' !== $paypal_id && $sale ) {
					$this->payment_arrived( $paypal_id, $sale );
				}
				return true;
			case 'BILLING.SUBSCRIPTION.ACTIVATED':
				$order = $this->parent_order( (string) ( $data['id'] ?? '' ) );
				if ( $order ) {
					$this->finish( $order );
				}
				return true;
			case 'BILLING.SUBSCRIPTION.CANCELLED':
			case 'BILLING.SUBSCRIPTION.EXPIRED':
			case 'BILLING.SUBSCRIPTION.SUSPENDED':
			case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
				$this->status_changed( $type, (string) ( $data['id'] ?? '' ) );
				return true;
		}
		return false;
	}

	/**
	 * The order that started a PayPal subscription.
	 *
	 * @param string $paypal_id PayPal subscription.
	 * @return array<string, mixed>|null
	 */
	private function parent_order( string $paypal_id ): ?array {
		global $wpdb;
		if ( '' === $paypal_id ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT object_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY object_id LIMIT 1', $wpdb->prefix . 'zestcart_order_meta', self::SUB_META, $paypal_id ) );
		return $id ? zestcart()->orders->find( $id ) : null;
	}

	/**
	 * The ZestCart subscription a PayPal subscription pays for.
	 *
	 * @param string $paypal_id PayPal subscription.
	 * @return array<string, mixed>|null
	 */
	private function zestcart_subscription( string $paypal_id ): ?array {
		$order = $this->parent_order( $paypal_id );
		$ids   = $order ? json_decode( (string) zestcart()->orders->meta( (int) $order['id'], Subscriptions::PARENT_META ), true ) : null;
		$sub   = is_array( $ids ) && 1 === count( $ids ) ? zestcart()->subscriptions->find( (int) reset( $ids ) ) : null;
		return $sub && self::paypal_id( $sub ) === $paypal_id ? $sub : null;
	}

	/**
	 * PayPal took a subscription payment: it pays the first order, the renewal order waiting
	 * for it, or a renewal PayPal billed a little before ZestCart's due date.
	 *
	 * @param string                                           $paypal_id PayPal subscription.
	 * @param array{id: string, amount: int, currency: string} $sale      Payment.
	 */
	private function payment_arrived( string $paypal_id, array $sale ): void {
		if ( $this->recorded( $sale['id'] ) ) {
			return;
		}
		$parent = $this->parent_order( $paypal_id );
		if ( $parent && $this->fill_first_payment( $parent, $paypal_id, $sale ) ) {
			return;
		}
		if ( $parent && 'pending' === $parent['status'] && (int) $parent['total'] > 0 ) {
			$this->finish( $parent ); // Saves the subscription if the shopper never came back.
			$parent = zestcart()->orders->find( (int) $parent['id'] );
			if ( $parent && 'pending' === $parent['status'] && ! $this->recorded( $sale['id'] ) ) {
				$this->record( (int) $parent['id'], $sale );
			}
			return;
		}
		$sub = $this->zestcart_subscription( $paypal_id );
		if ( ! $sub ) {
			return;
		}
		$renewal = $sub['renewal_order_id'] ? zestcart()->orders->find( (int) $sub['renewal_order_id'] ) : null;
		if ( 'on-hold' === $sub['status'] && $renewal && in_array( $renewal['status'], array( 'pending', 'failed' ), true ) ) {
			if ( 'failed' === $renewal['status'] ) {
				zestcart()->orders->set_status( (int) $renewal['id'], 'pending' );
			}
			zestcart()->orders->add_note( (int) $renewal['id'], __( 'PayPal charged the subscription.', 'zestcart' ) );
			$this->record( (int) $renewal['id'], $sale );
			return;
		}
		$due = $sub['_next'] ? (int) strtotime( (string) $sub['_next'] . ' UTC' ) : 0;
		if ( 'active' === $sub['status'] && ( ! $due || $due > time() + 7 * DAY_IN_SECONDS ) ) {
			/* translators: 1: amount, 2: PayPal payment ID. */
			zestcart()->subscriptions->add_note( (int) $sub['id'], sprintf( __( '⚠ PayPal took %1$s (payment %2$s) although no renewal is due. Check it in PayPal and refund it if it’s a mistake.', 'zestcart' ), \ZestCart\Support\Money::format( $sale['amount'], $sale['currency'] ), $sale['id'] ) );
			return;
		}
		if ( 'active' === $sub['status'] ) {
			// PayPal billed before ZestCart's due date: renew now, paid with this payment.
			self::$incoming = $sale;
			zestcart()->subscriptions->renew_now( (int) $sub['id'], 'PayPal' );
			self::$incoming = null;
		}
	}

	/**
	 * PayPal cancelled, suspended or couldn't charge a subscription.
	 *
	 * @param string $type      Event type.
	 * @param string $paypal_id PayPal subscription.
	 */
	private function status_changed( string $type, string $paypal_id ): void {
		$sub = $this->zestcart_subscription( $paypal_id );
		if ( ! $sub || in_array( $sub['status'], array( 'cancelled', 'expired' ), true ) ) {
			return;
		}
		$id      = (int) $sub['id'];
		$renewal = $sub['renewal_order_id'] ? zestcart()->orders->find( (int) $sub['renewal_order_id'] ) : null;
		$waiting = 'on-hold' === $sub['status'] && $renewal && 'pending' === $renewal['status'];

		if ( 'BILLING.SUBSCRIPTION.PAYMENT.FAILED' === $type ) {
			zestcart()->subscriptions->add_note( $id, __( 'PayPal couldn’t take the renewal payment. PayPal tries again in a few days.', 'zestcart' ) );
			return;
		}
		self::$from_paypal = true;
		if ( 'BILLING.SUBSCRIPTION.SUSPENDED' === $type ) {
			// Usually after repeated failed payments: the customer now pays by link.
			if ( $waiting ) {
				zestcart()->orders->set_status( (int) $renewal['id'], 'failed', __( 'PayPal stopped charging the subscription after failed payments.', 'zestcart' ) );
			} elseif ( 'active' === $sub['status'] && ! $sub['cancel_at_period_end'] ) {
				zestcart()->subscriptions->add_note( $id, __( 'The subscription was suspended in PayPal, so PayPal won’t charge it. The customer gets a payment link when it’s due.', 'zestcart' ) );
				zestcart()->subscriptions->forget_payment_token( $id );
			}
		} elseif ( $waiting ) {
			zestcart()->subscriptions->cancel( $id, false, 'PayPal' );
		} elseif ( 'active' === $sub['status'] && ! $sub['cancel_at_period_end'] ) {
			// The customer cancelled in PayPal: it ends when the paid period does.
			zestcart()->subscriptions->cancel( $id, true, __( 'the customer in PayPal', 'zestcart' ) );
		}
		self::$from_paypal = false;
	}

	/**
	 * Hourly: renewal orders still waiting although PayPal may have charged them (a missed webhook).
	 */
	public static function reconcile_all(): void {
		global $wpdb;
		$billing = self::current();
		if ( ! $billing ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT s.id FROM %i s JOIN %i o ON o.id = s.renewal_order_id WHERE s.status = 'on-hold' AND o.status IN ('pending','failed') AND s.payment_token LIKE %s LIMIT 50", $wpdb->prefix . 'zestcart_subscriptions', $wpdb->prefix . 'zestcart_orders', '%' . $wpdb->esc_like( '"paypal_subscription"' ) . '%' ) );
		foreach ( $rows as $id ) {
			$sub       = zestcart()->subscriptions->find( (int) $id );
			$paypal_id = self::paypal_id( $sub );
			$order     = $sub ? zestcart()->orders->find( (int) $sub['renewal_order_id'] ) : null;
			if ( '' === $paypal_id || ! $order ) {
				continue;
			}
			$sale = $billing->unrecorded_payment( $paypal_id, gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $order['created_at'] . ' UTC' ) - 5 * DAY_IN_SECONDS ) );
			if ( $sale ) {
				$billing->payment_arrived( $paypal_id, $sale );
			}
		}
	}

	// ---- ZestCart changes copied to PayPal ----

	/**
	 * Cancel, pause, keep or resume in ZestCart: PayPal stops or restarts billing to match.
	 *
	 * @param int $id Subscription ID.
	 */
	public static function on_change( int $id ): void {
		$sub       = zestcart()->subscriptions->find( $id );
		$paypal_id = self::paypal_id( $sub );
		$billing   = '' !== $paypal_id ? self::paypal_billing() : null;
		if ( ! $sub || ! $billing ) {
			return;
		}
		if ( in_array( $sub['status'], array( 'cancelled', 'expired' ), true ) ) {
			$billing->tell( $id, $paypal_id, 'cancel' );
		} elseif ( 'paused' === $sub['status'] || $sub['cancel_at_period_end'] ) {
			$billing->tell( $id, $paypal_id, 'suspend' );
		} elseif ( 'active' === $sub['status'] ) {
			$billing->tell( $id, $paypal_id, 'activate' );
		}
	}

	/**
	 * The billing helper for copying changes: needs the PayPal gateway set up, whatever the
	 * renewal method is now (subscriptions made earlier keep billing until they're stopped).
	 */
	private static function paypal_billing(): ?self {
		$gateway = zestcart()->gateways->get( 'paypal' );
		return $gateway instanceof PayPal && $gateway->is_configured() ? $gateway->billing( true ) : null;
	}

	/**
	 * Sends cancel / suspend / activate to PayPal.
	 *
	 * @param int    $id        Subscription ID.
	 * @param string $paypal_id PayPal subscription.
	 * @param string $action    cancel | suspend | activate.
	 */
	private function tell( int $id, string $paypal_id, string $action ): void {
		if ( self::$from_paypal && 'activate' !== $action ) {
			return; // PayPal already did it.
		}
		$current = ( $this->api )( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $paypal_id ) );
		$status  = Http::ok( $current ) ? (string) ( $current['body']['status'] ?? '' ) : '';
		$already = array(
			'cancel'   => array( 'CANCELLED', 'EXPIRED' ),
			'suspend'  => array( 'SUSPENDED', 'CANCELLED', 'EXPIRED' ),
			'activate' => array( 'ACTIVE' ),
		);
		if ( in_array( $status, $already[ $action ], true ) ) {
			return;
		}
		if ( 'activate' === $action && in_array( $status, array( 'CANCELLED', 'EXPIRED' ), true ) ) {
			zestcart()->subscriptions->add_note( $id, __( 'The PayPal subscription has ended, so PayPal won’t charge renewals. The customer gets a payment link when one is due.', 'zestcart' ) );
			zestcart()->subscriptions->forget_payment_token( $id );
			return;
		}
		$reasons  = array(
			'cancel'   => __( 'Subscription cancelled at the store.', 'zestcart' ),
			'suspend'  => __( 'Paused or set to cancel at the store.', 'zestcart' ),
			'activate' => __( 'Resumed at the store.', 'zestcart' ),
		);
		$response = ( $this->api )( 'POST', '/v1/billing/subscriptions/' . rawurlencode( $paypal_id ) . '/' . $action, array( 'reason' => $reasons[ $action ] ) );
		$done     = array(
			/* translators: %s: PayPal subscription ID. */
			'cancel'   => __( 'PayPal subscription %s cancelled.', 'zestcart' ),
			/* translators: %s: PayPal subscription ID. */
			'suspend'  => __( 'PayPal subscription %s suspended: PayPal won’t charge it.', 'zestcart' ),
			/* translators: %s: PayPal subscription ID. */
			'activate' => __( 'PayPal subscription %s active again.', 'zestcart' ),
		);
		zestcart()->subscriptions->add_note(
			$id,
			Http::ok( $response )
				? sprintf( $done[ $action ], $paypal_id )
				/* translators: 1: PayPal subscription ID, 2: PayPal error. */
				: sprintf( __( '⚠ Couldn’t update PayPal subscription %1$s (%2$s). Change it in your PayPal account so PayPal bills it correctly.', 'zestcart' ), $paypal_id, $this->error( $response ) )
		);
	}

	/**
	 * A plan change: PayPal bills the new price from the next renewal.
	 *
	 * @param int $id Subscription ID.
	 */
	public static function on_switch( int $id ): void {
		$sub       = zestcart()->subscriptions->find( $id );
		$paypal_id = self::paypal_id( $sub );
		$billing   = '' !== $paypal_id ? self::paypal_billing() : null;
		if ( ! $sub || ! $billing ) {
			return;
		}
		$billing->reprice( $sub, $paypal_id );
	}

	/**
	 * Sets the PayPal subscription's regular price to the subscription's renewal total.
	 *
	 * @param array<string, mixed> $sub       Subscription.
	 * @param string               $paypal_id PayPal subscription.
	 */
	private function reprice( array $sub, string $paypal_id ): void {
		$current = ( $this->api )( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $paypal_id ) );
		$plan    = Http::ok( $current ) ? ( $this->api )( 'GET', '/v1/billing/plans/' . rawurlencode( (string) ( $current['body']['plan_id'] ?? '' ) ) ) : $current;
		$regular = 0;
		foreach ( Http::ok( $plan ) ? (array) ( $plan['body']['billing_cycles'] ?? array() ) : array() as $cycle ) {
			if ( 'REGULAR' === ( $cycle['tenure_type'] ?? '' ) ) {
				$regular = (int) $cycle['sequence'];
			}
		}
		$total    = (int) ( $sub['recurring']['total'] ?? 0 );
		$currency = (string) $sub['currency'];
		$response = $regular > 0 ? $this->patch_price( $paypal_id, $regular, $total, $currency ) : $plan;
		if ( Http::ok( $response ) ) {
			/* translators: %s: amount. */
			zestcart()->subscriptions->add_note( (int) $sub['id'], sprintf( __( 'PayPal will bill %s from the next renewal.', 'zestcart' ), \ZestCart\Support\Money::format( $total, $currency ) ) );
			return;
		}
		// PayPal wouldn't change the price: stop it, and the customer pays renewals by link.
		$this->tell( (int) $sub['id'], $paypal_id, 'cancel' );
		/* translators: %s: PayPal error. */
		zestcart()->subscriptions->add_note( (int) $sub['id'], sprintf( __( 'PayPal couldn’t change the price (%s), so its subscription was cancelled. The customer gets a payment link for each renewal.', 'zestcart' ), $this->error( $response ) ) );
		zestcart()->subscriptions->forget_payment_token( (int) $sub['id'] );
	}

	/**
	 * PATCHes a PayPal subscription's price for one billing cycle.
	 *
	 * @param string $paypal_id PayPal subscription.
	 * @param int    $sequence  Billing cycle.
	 * @param int    $total     New price (minor units).
	 * @param string $currency  Currency.
	 * @return array{status: int, body: array<mixed>}|\WP_Error
	 */
	private function patch_price( string $paypal_id, int $sequence, int $total, string $currency ) {
		return ( $this->api )(
			'PATCH',
			'/v1/billing/subscriptions/' . rawurlencode( $paypal_id ),
			array(
				array(
					'op'    => 'replace',
					'path'  => '/plan/billing_cycles/@sequence==' . $sequence . '/pricing_scheme/fixed_price',
					'value' => array(
						'currency_code' => $currency,
						'value'         => $this->money( $total, $currency ),
					),
				),
			)
		);
	}

	// ---- Helpers ----

	/**
	 * Decimal amount PayPal expects.
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency.
	 */
	private function money( int $minor, string $currency ): string {
		$decimals = (int) ( \ZestCart\Settings::currencies()[ strtoupper( $currency ) ][2] ?? 2 );
		return number_format( $minor / ( 10 ** $decimals ), $decimals, '.', '' );
	}

	/**
	 * Human-readable PayPal error.
	 *
	 * @param mixed $response Response.
	 */
	private function error( $response ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}
		$body = is_array( $response ) ? (array) ( $response['body'] ?? array() ) : array();
		return (string) ( $body['details'][0]['description'] ?? $body['message'] ?? 'HTTP ' . ( is_array( $response ) ? (int) ( $response['status'] ?? 0 ) : 0 ) );
	}
}
