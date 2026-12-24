<?php
/**
 * Email: subscription cancelled (to the store).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * To the store when a subscription is cancelled.
 */
final class SubscriptionCancelledAdmin extends SubscriptionEmail {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'subscription_cancelled_admin';
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		return __( 'Subscription cancelled (to you)', 'zestcart' );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return __( 'To you, when a subscription is cancelled.', 'zestcart' );
	}

	/**
	 * To the store.
	 */
	public function to_admin(): bool {
		return true;
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return __( 'Subscription cancelled: {product_name}', 'zestcart' );
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return __( 'A subscription was cancelled', 'zestcart' );
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return __( '{customer_first_name}’s {product_name} subscription ({subscription_summary}) was cancelled.', 'zestcart' );
	}

	/**
	 * Link to the subscription.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string {
		$sub = $args['subscription'] ?? null;
		return $sub ? $t->button( admin_url( 'admin.php?page=zestcart-orders&section=subscriptions&id=' . (int) $sub['id'] ), __( 'View subscription', 'zestcart' ) ) : '';
	}
}
