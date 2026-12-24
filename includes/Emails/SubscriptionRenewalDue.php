<?php
/**
 * Email: a renewal payment is due.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the customer, with a link to pay the renewal order.
 */
final class SubscriptionRenewalDue extends SubscriptionEmail {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'subscription_renewal_due';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Subscription renewal due', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To the customer, when a renewal needs paying, with a payment link.', 'zestcart' );
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Time to renew your {product_name} subscription', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'Your subscription is due', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( 'Hi {customer_first_name}, your {product_name} subscription renews today. Pay {order_total} to keep it going.', 'zestcart' );
	}

	/**
	 * Pay button.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		$out = '';
		if ( ! empty( $args['card_failed'] ) ) {
			$card = (string) ( $args['subscription']['card'] ?? '' );
			$out .= $t->callout(
				'' !== $card
					/* translators: %s: card, e.g. "Visa •••• 4242". */
					? sprintf( __( 'We couldn’t charge your %s', 'zestcart' ), $card )
					: __( 'We couldn’t charge your saved card', 'zestcart' ),
				(string) $args['card_failed'] . ' ' . __( 'Pay with the button below (any card or method works) and your subscription carries on. Paying with a card also saves it for next time.', 'zestcart' )
			);
		}
		return $out . $t->button( \ZestCart\Frontend\PaymentReturn::pay_url( $order ), __( 'Pay now', 'zestcart' ) );
	}
}
