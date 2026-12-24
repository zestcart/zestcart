<?php
/**
 * Base for subscription emails.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Sent about an order (the renewal or the first order) with the subscription in
 * $args['subscription']. Extra placeholders: {subscription_summary}, {next_payment_date},
 * {product_name}.
 */
abstract class SubscriptionEmail extends Email {

	/**
	 * Placeholders: the order's, plus the subscription's.
	 *
	 * @param string               $text  Text.
	 * @param array<string, mixed> $order Order.
	 */
	protected function fill( string $text, array $order ): string {
		$sub  = $this->current_sub;
		$text = strtr(
			$text,
			array(
				'{subscription_summary}' => $sub ? (string) $sub['summary'] : '',
				'{next_payment_date}'    => $sub && $sub['next_payment_at'] ? wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $sub['next_payment_at'] ) ) : '',
				'{product_name}'         => $sub ? (string) $sub['name'] : '',
				'{renewal_total}'        => $sub ? Money::format( (int) $sub['recurring_total'], (string) $sub['currency'] ) : '',
			)
		);
		return parent::fill( $text, $order );
	}

	/**
	 * The subscription being written about (set by build()).
	 *
	 * @var array<string, mixed>|null
	 */
	protected ?array $current_sub = null;

	/**
	 * Builds with the subscription available to placeholders.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details (subscription).
	 * @return array{subject: string, html: string, text: string}
	 */
	public function build( array $order, array $args = array() ): array {
		$this->current_sub = isset( $args['subscription'] ) && is_array( $args['subscription'] ) ? $args['subscription'] : null;
		return parent::build( $order, $args );
	}

	/**
	 * Subscription fields help.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		return array_map(
			static function ( array $f ): array {
				if ( 'subject' === $f['key'] ) {
					/* translators: %s: placeholders. */
					$f['help'] = sprintf( __( 'You can use %s.', 'zestcart' ), '{store_name}, {product_name}, {subscription_summary}, {renewal_total}, {next_payment_date}, {order_number}, {customer_first_name}' );
				}
				return $f;
			},
			parent::fields()
		);
	}

	/**
	 * A link to manage the subscription in My account.
	 *
	 * @param Template $t Template helpers.
	 */
	protected function manage_link( Template $t ): string {
		$url = \ZestCart\Frontend\Pages::url( 'account' );
		if ( ! $url || ! $this->current_sub ) {
			return '';
		}
		return $t->button( add_query_arg( 'subscription', (int) $this->current_sub['id'], $url ), __( 'Manage subscription', 'zestcart' ) );
	}
}
