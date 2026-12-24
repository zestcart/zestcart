<?php
/**
 * Payment gateway contract.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Payments;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for every payment method, built in or from an add-on.
 *
 * A gateway declares its settings with fields(); ZestCart renders them in
 * Settings → Payments with its own UI kit, validates and stores them. Add-ons
 * never write admin screens of their own. See docs/payment-gateways.md.
 */
abstract class Gateway {

	/**
	 * Cached saved settings.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $options = null;

	/**
	 * Unique ID stored on orders, e.g. "cod". Lowercase letters, digits, _ and -.
	 */
	abstract public function id(): string;

	/**
	 * Name shown to shoppers until the owner renames it.
	 */
	abstract protected function default_title(): string;

	/**
	 * One line shown under the option at checkout.
	 */
	abstract public function description(): string;

	/**
	 * Takes payment for a freshly created (pending) order.
	 *
	 * @param array<string, mixed> $order Order as returned by OrderRepository::find().
	 * @return array{status: string, note: string, reference?: string, instructions?: string, redirect?: string, message?: string}
	 *   status:       where the order goes next: 'processing' (paid), 'on-hold' (waiting), 'pending'
	 *                 (shopper must finish off-site; send `redirect`) or 'failed'.
	 *   note:         private note for the admin timeline.
	 *   reference:    the provider's payment ID, stored on the order.
	 *   instructions: shown to the shopper on the confirmation page.
	 *   redirect:     URL for an off-site payment page.
	 *   message:      shopper-facing reason when status is 'failed' (e.g. "Card declined").
	 */
	abstract public function process( array $order ): array;

	/**
	 * Settings this gateway needs beyond the built-in "enabled" and "title".
	 *
	 * Types: text, password (stored, never sent back to the browser), textarea, toggle, select.
	 * `required` means required while the gateway is enabled.
	 *
	 * @return array<string, array{type: string, label: string, help?: string, default?: mixed, options?: array<string, string>, required?: bool}>
	 */
	public function fields(): array {
		return array();
	}

	/**
	 * Capabilities: 'refunds' (process_refund works), 'webhooks' (handle_webhook works).
	 *
	 * @return array<int, string>
	 */
	public function supports(): array {
		return array();
	}

	/**
	 * Sends money back through the provider. Only called when supports() has 'refunds'.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param int                  $amount Minor units to refund.
	 * @param string               $reason Owner's reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default for gateways without refunds.
		return new WP_Error( 'zestcart_refunds_unsupported', __( 'This payment method can’t refund automatically.', 'zestcart' ) );
	}

	/**
	 * Handles POST /wp-json/zestcart/v1/webhooks/{id}. Only routed when supports() has 'webhooks'.
	 * The gateway MUST verify the provider's signature before trusting anything in the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default for gateways without webhooks.
		return new WP_Error( 'zestcart_no_webhooks', __( 'This payment method has no webhooks.', 'zestcart' ), array( 'status' => 404 ) );
	}

	/**
	 * Called when the shopper comes back from the provider's payment page
	 * (GET /?zestcart_return={id}&zestcart_order={key}&…). Verify with the provider, then call
	 * zestcart()->orders->payment_complete() if paid. Never trust the query string alone.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $query The return URL's arguments named in return_args(), sanitized.
	 */
	public function handle_return( array $order, array $query ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default: nothing to confirm.
	}

	/**
	 * The query arguments the provider adds to the return URL that handle_return() reads. Only
	 * these are passed on; the rest of the query string is ignored. The default covers the
	 * providers ZestCart and its payment add-ons support; a gateway can list its own.
	 *
	 * @return array<int, string>
	 */
	public function return_args(): array {
		return array(
			'session_id',
			'token',
			'PayerID',
			'razorpay_payment_id',
			'razorpay_payment_link_id',
			'razorpay_payment_link_reference_id',
			'razorpay_payment_link_status',
			'razorpay_signature',
			'sessionId',
			'sessionResult',
			'reference',
			'trxref',
			'_ptxn',
			'status',
			'payment_id',
			'transaction_id',
		);
	}

	/**
	 * Extra checks on submitted settings (e.g. key formats). Return errors keyed by field.
	 *
	 * @param array<string, mixed> $values Settings as they will be saved.
	 * @return array<string, string>
	 */
	public function validate_settings( array $values ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default: no extra checks.
		return array();
	}

	/**
	 * Where the provider sends the shopper after paying.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function return_url( array $order ): string {
		return add_query_arg(
			array(
				'zestcart_return' => $this->id(),
				'zestcart_order'  => $order['order_key'],
			),
			home_url( '/' )
		);
	}

	/**
	 * Where the provider sends the shopper who gives up. The order is cancelled and their cart restored.
	 *
	 * The link is signed (zestcart_sig), because the order key alone also appears in the pay and
	 * order-received links: knowing it must not be enough to cancel someone's order.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function cancel_url( array $order ): string {
		return add_query_arg(
			array(
				'zestcart_cancel' => '1',
				'zestcart_sig'    => \ZestCart\Frontend\PaymentReturn::cancel_signature( (string) $order['order_key'] ),
			),
			$this->return_url( $order )
		);
	}

	/**
	 * Subscriptions: whether this gateway can save the payment method used for an order
	 * of $total in $currency and charge it later without the customer. Gateways that say
	 * yes also implement charge_renewal() and call
	 * zestcart()->subscriptions->save_payment_token() once the first payment (or card
	 * set-up, for a free trial) succeeds.
	 *
	 * @param int    $total    Order total (minor units).
	 * @param string $currency ISO code.
	 */
	public function can_save_payment_method( int $total, string $currency ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default: no saved payments.
		return false;
	}

	/**
	 * Charges a saved payment method for a renewal order.
	 *
	 * Return `status`: `paid` (with `reference`), `pending` (the provider confirms later,
	 * e.g. by webhook), or `failed` (with a shopper-facing `message`). ZestCart then marks
	 * the order paid, waits, or emails the customer a payment link and retries.
	 *
	 * @param array<string, mixed> $order   Renewal order.
	 * @param array<string, mixed> $token   What save_payment_token() stored (`data`).
	 * @param int                  $attempt 1 for the first try, then 2, 3… (for idempotency keys).
	 * @return array{status: string, reference?: string, message?: string}
	 */
	public function charge_renewal( array $order, array $token, int $attempt ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default: can't.
		return array(
			'status'  => 'failed',
			'message' => __( 'This payment method can’t be charged automatically.', 'zestcart' ),
		);
	}

	/**
	 * Currencies this gateway can charge in, or null for any. Gateways that can't
	 * take the shopper's currency are hidden at checkout.
	 *
	 * @return array<int, string>|null
	 */
	public function currencies(): ?array {
		return null;
	}

	/**
	 * Whether it can charge in a currency.
	 *
	 * @param string $currency ISO code.
	 */
	public function supports_currency( string $currency ): bool {
		$list = $this->currencies();
		/**
		 * Filters whether a payment method is offered for a currency, e.g. to hide PayPal for
		 * INR when the store's PayPal account can't take it.
		 *
		 * @param bool    $supported Whether the provider takes the currency.
		 * @param string  $currency  ISO code.
		 * @param Gateway $gateway   The payment method (its id() tells which).
		 */
		return (bool) apply_filters( 'zestcart_gateway_supports_currency', null === $list || in_array( $currency, $list, true ), $currency, $this );
	}

	/**
	 * Minor units → decimal string for APIs that want "12.34" (PayPal).
	 *
	 * @param int    $minor    Amount.
	 * @param string $currency ISO code.
	 */
	protected function decimal_amount( int $minor, string $currency ): string {
		$decimals = (int) ( \ZestCart\Settings::currencies()[ $currency ][2] ?? 2 );
		return number_format( $minor / ( 10 ** $decimals ), $decimals, '.', '' );
	}

	/**
	 * Whether the required settings are filled in.
	 */
	public function is_configured(): bool {
		foreach ( $this->all_fields() as $key => $field ) {
			if ( ! empty( $field['required'] ) && '' === trim( (string) $this->option( $key ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the saved keys are test/sandbox keys (shown as a badge in the admin).
	 */
	public function test_mode(): bool {
		return false;
	}

	/**
	 * Name shown to shoppers.
	 */
	public function title(): string {
		$title = trim( (string) $this->option( 'title' ) );
		return '' !== $title ? $title : $this->default_title();
	}

	/**
	 * Turned on and ready to take payments.
	 */
	public function enabled(): bool {
		return (bool) $this->option( 'enabled' ) && $this->is_configured();
	}

	/**
	 * Built-in fields plus the gateway's own.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	final public function all_fields(): array {
		return array_merge(
			array(
				'enabled' => array(
					'type'    => 'toggle',
					/* translators: %s: payment method name. */
					'label'   => sprintf( __( 'Offer %s at checkout', 'zestcart' ), $this->default_title() ),
					'default' => false,
				),
				'title'   => array(
					'type'    => 'text',
					'label'   => __( 'Name shown to customers', 'zestcart' ),
					'default' => '',
					/* translators: %s: default payment method name. */
					'help'    => sprintf( __( 'Leave blank to use “%s”.', 'zestcart' ), $this->default_title() ),
				),
			),
			$this->fields()
		);
	}

	/**
	 * One saved setting (or its default).
	 *
	 * @param string $key Field key.
	 * @return mixed
	 */
	public function option( string $key ) {
		if ( null === $this->options ) {
			$saved         = get_option( $this->option_name(), array() );
			$this->options = is_array( $saved ) ? $saved : array();
		}
		if ( array_key_exists( $key, $this->options ) ) {
			return $this->options[ $key ];
		}
		return $this->all_fields()[ $key ]['default'] ?? '';
	}

	/**
	 * Forgets cached settings after a save.
	 */
	final public function reset_options(): void {
		$this->options = null;
	}

	/**
	 * WordPress option that stores this gateway's settings.
	 */
	final public function option_name(): string {
		return 'zestcart_gateway_' . $this->id();
	}

	/**
	 * Data the checkout page needs.
	 *
	 * @return array{id: string, title: string, description: string}
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id(),
			'title'       => $this->title(),
			'description' => $this->description(),
		);
	}
}
