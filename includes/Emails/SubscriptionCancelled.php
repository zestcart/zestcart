<?php
/**
 * Email: subscription cancelled (to the customer).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer when their subscription ends early (cancelled, or a renewal not paid).
 */
final class SubscriptionCancelled extends SubscriptionEmail {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'subscription_cancelled';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Subscription cancelled', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when their subscription is cancelled (by them, by you, or because a renewal wasn’t paid).', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Your {product_name} subscription has been cancelled', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Subscription cancelled', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, your {product_name} subscription has ended and you won’t be charged again. Thanks for being a subscriber; you’re welcome back any time.', 'zestcart' );
	}

	/**
	 * No order table: just the message.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 */
	public function build( array $order, array $args = array() ): array {
		$this->current_sub = isset( $args['subscription'] ) && is_array( $args['subscription'] ) ? $args['subscription'] : null;
		$s                 = $this->settings();
		$t                 = new Template();
		$intro             = $this->fill( (string) $s['intro'], $order );
		/** This filter is documented in includes/Emails/Email.php */
		$body = (string) apply_filters( 'zestcart_email_body', $t->paragraph( $intro ), $this, $order, $args );
		$html = $t->layout( $this->fill( (string) $s['heading'], $order ), $body, $intro );
		return array(
			'subject' => $this->fill( (string) $s['subject'], $order ),
			'html'    => $html,
			'text'    => Template::to_text( $html ),
		);
	}
}
