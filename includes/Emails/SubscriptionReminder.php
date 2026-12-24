<?php
/**
 * Email: a subscription payment is coming up.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer a few days before a payment (and before a free trial ends), so
 * nobody is surprised. Many card rules (e.g. India's for recurring payments) expect it.
 */
final class SubscriptionReminder extends SubscriptionEmail {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'subscription_reminder';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Subscription payment reminder', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, a few days before each payment and before a free trial ends. Timing is in Orders → Subscriptions.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Your {product_name} subscription renews on {next_payment_date}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Coming up: your next payment', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, a heads-up: your {product_name} subscription renews on {next_payment_date} for {renewal_total}. Nothing to do if you’d like to carry on.', 'zestcart' );
	}

	/**
	 * Summary and manage link instead of the old order's table.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 */
	public function build( array $order, array $args = array() ): array {
		$this->current_sub = isset( $args['subscription'] ) && is_array( $args['subscription'] ) ? $args['subscription'] : null;
		$s                 = $this->settings();
		$t                 = new Template();
		$intro             = $this->fill( (string) $s['intro'], $order );
		$sub               = $this->current_sub;
		$body              = $t->paragraph( $intro );
		if ( $sub ) {
			$body .= $t->callout( (string) $sub['name'] . ( '' !== (string) $sub['variant_label'] ? ' – ' . $sub['variant_label'] : '' ), (string) $sub['summary'] . ' · ' . Money::format( (int) $sub['recurring_total'], (string) $sub['currency'] ) );
		}
		$body .= $this->manage_link( $t );
		/** This filter is documented in includes/Emails/Email.php */
		$body = (string) apply_filters( 'zestcart_email_body', $body, $this, $order, $args );
		$html = $t->layout( $this->fill( (string) $s['heading'], $order ), $body, $intro );
		return array(
			'subject' => $this->fill( (string) $s['subject'], $order ),
			'html'    => $html,
			'text'    => Template::to_text( $html ),
		);
	}
}
