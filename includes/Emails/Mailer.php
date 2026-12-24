<?php
/**
 * Sends transactional emails.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

use ZestCart\Orders\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to order events, decides which emails go out, and sends them through
 * wp_mail (so any SMTP or email-service plugin works) with an HTML and a
 * plain-text part.
 *
 * Emails are queued during the request and sent at shutdown, so a slow mail
 * server never delays checkout. Every send is written to the order's notes.
 */
final class Mailer {

	private const SENT_META = '_emails_sent';

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Registered emails, by ID.
	 *
	 * @var array<string, Email>|null
	 */
	private ?array $emails = null;

	/**
	 * Waiting to be sent at shutdown: [email id, order id, args].
	 *
	 * @var array<int, array{0: string, 1: int, 2: array<string, mixed>}>
	 */
	private array $queue = array();

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Orders.
	 */
	public function __construct( OrderRepository $orders ) {
		$this->orders = $orders;
	}

	/**
	 * Hooks into order events.
	 */
	public function init(): void {
		add_action( 'zestcart_order_status_changed', array( $this, 'on_status' ), 10, 3 );
		add_action( 'zestcart_order_refunded', array( $this, 'on_refund' ), 10, 3 );
		add_action( 'zestcart_order_note_added', array( $this, 'on_note' ), 10, 4 );
		add_action( 'zestcart_order_shipped', array( $this, 'on_shipped' ), 10, 3 );
		add_action( 'zestcart_low_stock', array( $this, 'on_low_stock' ), 10, 3 );
		add_action( 'zestcart_out_of_stock', array( $this, 'on_out_of_stock' ), 10, 2 );
	}

	/**
	 * All emails, built in and from add-ons.
	 *
	 * @return array<string, Email>
	 */
	public function all(): array {
		if ( null === $this->emails ) {
			$list = array(
				new OrderConfirmation(),
				new PaymentReceived(),
				new OrderShipped(),
				new OrderCompleted(),
				new OrderRefunded(),
				new CustomerNote(),
				new PaymentRequest(),
				new CartReminder( 1 ),
				new CartReminder( 2 ),
				new CartReminder( 3 ),
				new SubscriptionReminder(),
				new SubscriptionRenewalDue(),
				new SubscriptionCancelled(),
				new SubscriptionCancelledAdmin(),
				new NewOrder(),
				new CancelledOrder(),
				new FailedOrder(),
				new LowStock(),
				new OutOfStock(),
				new NewReview(),
			);

			/**
			 * Registers more emails. Add instances of classes extending ZestCart\Emails\Email,
			 * then send them with zestcart()->emails->queue( $id, $order_id ).
			 *
			 * @param array $list Emails (instances of Email; anything else is ignored).
			 */
			$list         = (array) apply_filters( 'zestcart_emails', $list );
			$this->emails = array();
			foreach ( $list as $email ) {
				if ( $email instanceof Email ) {
					$this->emails[ $email->id() ] = $email;
				}
			}
		}
		return $this->emails;
	}

	/**
	 * One email by ID.
	 *
	 * @param string $id ID.
	 */
	public function get( string $id ): ?Email {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Status changes → emails.
	 *
	 * @param int    $id   Order ID.
	 * @param string $from Old status.
	 * @param string $to   New status.
	 */
	public function on_status( int $id, string $from, string $to ): void {
		$confirmed = array( 'processing', 'on-hold' );
		if ( in_array( $to, $confirmed, true ) && ! in_array( $from, $confirmed, true ) ) {
			$this->queue( 'order_confirmation', $id );
			$this->queue( 'new_order', $id );
		}
		if ( 'on-hold' === $from && 'processing' === $to ) {
			$this->queue( 'payment_received', $id );
		}
		if ( 'completed' === $to ) {
			$this->queue( 'order_completed', $id );
		}
		if ( 'cancelled' === $to && in_array( $from, array( 'processing', 'on-hold' ), true ) ) {
			$this->queue( 'cancelled_order', $id );
		}
		if ( 'failed' === $to ) {
			$this->queue( 'failed_order', $id );
		}
	}

	/**
	 * Refunds → email with the amount.
	 *
	 * @param int    $id     Order ID.
	 * @param int    $amount Minor units.
	 * @param string $reason Reason.
	 */
	public function on_refund( int $id, int $amount, string $reason ): void {
		$this->queue(
			'order_refunded',
			$id,
			array(
				'amount' => $amount,
				'reason' => $reason,
			)
		);
	}

	/**
	 * Customer notes → email.
	 *
	 * @param int    $id          Order ID.
	 * @param int    $note_id     Note ID.
	 * @param string $content     Note.
	 * @param bool   $to_customer Marked for the customer.
	 */
	public function on_note( int $id, int $note_id, string $content, bool $to_customer ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $to_customer ) {
			$this->queue( 'customer_note', $id, array( 'note' => $content ) );
		}
	}

	/**
	 * A shipment was added → "Order shipped" email.
	 *
	 * @param int                  $id       Order ID.
	 * @param array<string, mixed> $shipment Shipment.
	 * @param bool                 $notify   Email the customer.
	 */
	public function on_shipped( int $id, array $shipment, bool $notify ): void {
		if ( $notify ) {
			$this->queue( 'order_shipped', $id, array( 'shipment' => $shipment ) );
		}
	}

	/**
	 * Stock reached the low-stock level.
	 *
	 * @param int      $product_id Product ID.
	 * @param int|null $variant_id Variant ID.
	 * @param int      $now        Units left.
	 */
	public function on_low_stock( int $product_id, ?int $variant_id, int $now ): void {
		$this->queue_stock( 'low_stock', $product_id, $variant_id, $now );
	}

	/**
	 * Stock reached zero.
	 *
	 * @param int      $product_id Product ID.
	 * @param int|null $variant_id Variant ID.
	 */
	public function on_out_of_stock( int $product_id, ?int $variant_id ): void {
		$this->queue_stock( 'out_of_stock', $product_id, $variant_id, 0 );
	}

	/**
	 * Sends a stock alert at the end of the request.
	 *
	 * @param string   $email_id   Email ID.
	 * @param int      $product_id Product ID.
	 * @param int|null $variant_id Variant ID.
	 * @param int      $stock      Units left.
	 */
	private function queue_stock( string $email_id, int $product_id, ?int $variant_id, int $stock ): void {
		$product = zestcart()->products->find( $product_id );
		$email   = $this->get( $email_id );
		if ( ! $product || ! $email || ! $email->enabled() ) {
			return;
		}
		$name = (string) $product['name'];
		$sku  = (string) $product['sku'];
		foreach ( $variant_id ? $product['variants'] : array() as $v ) {
			if ( (int) $v['id'] === $variant_id ) {
				$name .= ' – ' . implode( ' / ', array_values( (array) $v['attributes'] ) );
				$sku   = (string) $v['sku'];
			}
		}
		$args = array(
			'product_name' => $name,
			'sku'          => $sku,
			'stock'        => $stock,
			'edit_url'     => admin_url( 'admin.php?page=zestcart-products&id=' . $product_id ),
		);
		$send = function () use ( $email, $args ): void {
			$this->send( $email->recipients( array() ), $email->build( array(), $args ) );
		};
		if ( apply_filters( 'zestcart_defer_emails', true ) ) {
			add_action( 'shutdown', $send, 2 );
		} else {
			$send();
		}
	}

	/**
	 * Queues an email for this order, to be sent at the end of the request.
	 *
	 * @param string               $email_id Email ID.
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $args     Trigger details.
	 */
	public function queue( string $email_id, int $order_id, array $args = array() ): void {
		/**
		 * Whether emails wait until the end of the request (default) or go out at once.
		 *
		 * @param bool $defer Defer.
		 */
		if ( ! apply_filters( 'zestcart_defer_emails', true ) ) {
			$this->trigger( $email_id, $order_id, $args );
			return;
		}
		if ( ! $this->queue ) {
			add_action( 'shutdown', array( $this, 'flush' ), 1 );
		}
		$this->queue[] = array( $email_id, $order_id, $args );
	}

	/**
	 * Sends everything queued. Runs at shutdown.
	 */
	public function flush(): void {
		$queue       = $this->queue;
		$this->queue = array();
		foreach ( $queue as [ $email_id, $order_id, $args ] ) {
			$this->trigger( $email_id, $order_id, $args );
		}
	}

	/**
	 * Sends one email for an order now, honouring "enabled" and "once".
	 *
	 * @param string               $email_id Email ID.
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $args     Trigger details.
	 */
	public function trigger( string $email_id, int $order_id, array $args = array() ): bool {
		$email = $this->get( $email_id );
		$order = $this->orders->find( $order_id );
		if ( ! $email || ! $order || ! $email->enabled() ) {
			return false;
		}
		$sent = json_decode( (string) $this->orders->meta( $order_id, self::SENT_META ), true );
		$sent = is_array( $sent ) ? $sent : array();
		if ( $email->once() && in_array( $email_id, $sent, true ) ) {
			return false;
		}

		/**
		 * Lets add-ons stop an email for one order (return false).
		 *
		 * @param bool  $send  Send it.
		 * @param Email $email The email.
		 * @param array $order The order.
		 */
		if ( ! apply_filters( 'zestcart_send_email', true, $email, $order ) ) {
			return false;
		}

		$to = $email->recipients( $order );
		if ( ! $to ) {
			return false;
		}
		// Customer emails sent once the order is paid carry the invoice PDF: a temporary file in
		// the guarded documents folder, deleted once the email is handed over.
		$attachments = array();
		if ( in_array( $email_id, array( 'order_confirmation', 'payment_received', 'order_completed' ), true ) && \ZestCart\Documents\Invoices::settings()['attach'] ) {
			$file = zestcart()->invoices->temp_invoice( $order );
			if ( $file ) {
				$attachments[] = $file;
			}
		}
		/**
		 * Fires just before an order email is built, for example to switch to the
		 * shopper's language. `zestcart_email_after` always follows.
		 *
		 * @param Email $email The email.
		 * @param array $order The order.
		 */
		do_action( 'zestcart_email_before', $email, $order );
		try {
			$ok = $this->send( $to, $email->build( $order, $args ), $email->to_admin() ? (string) $order['email'] : '', $attachments );
		} finally {
			foreach ( $attachments as $file ) {
				\ZestCart\Documents\Invoices::delete_temp( $file );
			}

			/**
			 * Fires once an order email has been handed over (or failed).
			 *
			 * @param Email $email The email.
			 * @param array $order The order.
			 */
			do_action( 'zestcart_email_after', $email, $order );
		}

		$sent[] = $email_id;
		$this->orders->update_meta( $order_id, self::SENT_META, (string) wp_json_encode( array_values( array_unique( $sent ) ) ) );
		$this->orders->add_note(
			$order_id,
			$ok
				/* translators: 1: email name, 2: recipients. */
				? sprintf( __( '“%1$s” email sent to %2$s.', 'zestcart' ), $email->title(), implode( ', ', $to ) )
				/* translators: 1: email name, 2: recipients. */
				: sprintf( __( '⚠ “%1$s” email to %2$s could not be sent. Check your site’s email setup.', 'zestcart' ), $email->title(), implode( ', ', $to ) )
		);

		/**
		 * Fires after an email is sent (or fails).
		 *
		 * @param Email $email The email.
		 * @param array $order The order.
		 * @param bool  $ok    Whether wp_mail accepted it.
		 */
		do_action( 'zestcart_email_sent', $email, $order, $ok );
		return $ok;
	}

	/**
	 * Hands a message to wp_mail with an HTML body and a plain-text alternative.
	 *
	 * @param array<int, string>                                 $to          Recipients.
	 * @param array{subject: string, html: string, text: string} $message     Built message.
	 * @param string                                             $reply_to    Reply-To address ('' = the store).
	 * @param array<int, string>                                 $attachments Files to attach.
	 */
	public function send( array $to, array $message, string $reply_to = '', array $attachments = array() ): bool {
		$s       = Template::settings();
		$from    = is_email( $s['from_email'] ) ? $s['from_email'] : (string) get_option( 'admin_email' );
		$name    = str_replace( array( "\r", "\n", '"' ), '', $s['from_name'] );
		$reply   = is_email( $reply_to ) ? $reply_to : $from;
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: "%s" <%s>', $name, $from ),
			'Reply-To: ' . $reply,
		);
		$alt     = static function ( $phpmailer ) use ( $message ): void {
			$phpmailer->AltBody = $message['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};
		add_action( 'phpmailer_init', $alt );
		$ok = wp_mail( $to, $message['subject'], $message['html'], $headers, $attachments );
		remove_action( 'phpmailer_init', $alt );
		return (bool) $ok;
	}
}
