<?php
/**
 * Email: abandoned-cart reminder (first, second or third).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * About a cart, not an order. Trigger details ($args): items[{name, variant_label,
 * quantity, unit_price, image}], subtotal, currency, recover_url, unsubscribe_url,
 * coupon (code, label, expires) or null. Placeholders: {store_name}, {cart_total},
 * {coupon_code}, {coupon_offer}.
 */
final class CartReminder extends Email {

	/**
	 * Which reminder (1, 2 or 3).
	 *
	 * @var int
	 */
	private int $step;

	/**
	 * Constructor.
	 *
	 * @param int $step 1, 2 or 3.
	 */
	public function __construct( int $step ) {
		$this->step = max( 1, min( 3, $step ) );
	}

	/**
	 * ID.
	 */
	public function id(): string {
		return 'cart_reminder_' . $this->step;
	}

	/**
	 * Admin label.
	 */
	public function title(): string {
		/* translators: %d: 1, 2 or 3. */
		return sprintf( __( 'Cart reminder %d', 'zestcart' ), $this->step );
	}

	/**
	 * When it's sent.
	 */
	public function description(): string {
		return array(
			1 => __( 'To shoppers who left items in their cart. Timing is set in Orders → Abandoned carts.', 'zestcart' ),
			2 => __( 'Second reminder, if the first didn’t bring them back.', 'zestcart' ),
			3 => __( 'Last reminder; can include a one-time discount code.', 'zestcart' ),
		)[ $this->step ];
	}

	/**
	 * Default subject.
	 */
	protected function default_subject(): string {
		return array(
			1 => __( 'You left something in your cart', 'zestcart' ),
			2 => __( 'Your cart at {store_name} is saved', 'zestcart' ),
			3 => __( 'Last chance: {coupon_offer} your cart', 'zestcart' ),
		)[ $this->step ];
	}

	/**
	 * Default heading.
	 */
	protected function default_heading(): string {
		return array(
			1 => __( 'Still thinking it over?', 'zestcart' ),
			2 => __( 'Your cart is waiting', 'zestcart' ),
			3 => __( 'A little something to help you decide', 'zestcart' ),
		)[ $this->step ];
	}

	/**
	 * Default message.
	 */
	protected function default_intro(): string {
		return array(
			1 => __( 'We saved your cart, so you can pick up right where you left off.', 'zestcart' ),
			2 => __( 'The items you chose are still in your cart. Stock can run out, so don’t wait too long.', 'zestcart' ),
			3 => __( 'Here’s {coupon_offer} your cart if you complete your order soon.', 'zestcart' ),
		)[ $this->step ];
	}

	/**
	 * Fields: placeholders differ from order emails.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		return array_map(
			static function ( array $f ): array {
				if ( 'subject' === $f['key'] ) {
					/* translators: %s: placeholders. */
					$f['help'] = sprintf( __( 'You can use %s.', 'zestcart' ), '{store_name}, {cart_total}, {coupon_code}, {coupon_offer}' );
				}
				if ( 'intro' === $f['key'] ) {
					$f['help'] = __( 'Shown above the cart items.', 'zestcart' );
				}
				return $f;
			},
			parent::fields()
		);
	}

	/**
	 * Builds the reminder.
	 *
	 * @param array<string, mixed> $order Unused (reminders are about a cart).
	 * @param array<string, mixed> $args  Cart details (see class doc).
	 * @return array{subject: string, html: string, text: string}
	 */
	public function build( array $order, array $args = array() ): array {
		$s        = $this->settings();
		$t        = new Template();
		$currency = (string) ( $args['currency'] ?? zestcart()->settings->get( 'currency' ) );
		$money    = static fn( int $v ): string => Money::format( $v, $currency );
		$coupon   = $args['coupon'] ?? null;
		$fill     = static fn( string $text ): string => strtr(
			$text,
			array(
				'{store_name}'   => (string) zestcart()->settings->get( 'store_name' ),
				'{cart_total}'   => $money( (int) ( $args['subtotal'] ?? 0 ) ),
				'{coupon_code}'  => $coupon ? (string) $coupon['code'] : '',
				/* translators: %s: discount, e.g. "10%". */
				'{coupon_offer}' => $coupon ? sprintf( __( '%s off', 'zestcart' ), $coupon['label'] ) : __( 'still time to complete', 'zestcart' ),
			)
		);
		$intro    = $fill( (string) $s['intro'] );

		$body = $t->paragraph( $intro );
		if ( $coupon ) {
			$body .= $t->callout(
				/* translators: %s: coupon code. */
				sprintf( __( 'Your code: %s', 'zestcart' ), $coupon['code'] ),
				/* translators: %s: date. */
				sprintf( __( 'Use it at checkout. One use only, valid until %s.', 'zestcart' ), $coupon['expires'] )
			);
		}
		$body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0 16px;font-size:14px;">';
		foreach ( (array) ( $args['items'] ?? array() ) as $item ) {
			$img   = ! empty( $item['image'] ) ? '<img src="' . esc_url( $item['image'] ) . '" width="56" height="56" alt="" style="display:block;border-radius:6px;object-fit:cover;">' : '';
			$body .= '<tr><td width="68" style="padding:8px 0;border-bottom:1px solid #e6e6e0;">' . $img . '</td>'
				. '<td style="padding:8px 0;border-bottom:1px solid #e6e6e0;">' . esc_html( $item['name'] ) . ( '' !== (string) ( $item['variant_label'] ?? '' ) ? '<br><span style="color:#6b6b63;font-size:13px;">' . esc_html( $item['variant_label'] ) . '</span>' : '' ) . '<br><span style="color:#6b6b63;font-size:13px;">' . esc_html( sprintf( '%d × %s', (int) $item['quantity'], $money( (int) $item['unit_price'] ) ) ) . '</span></td>'
				. '<td align="right" style="padding:8px 0;border-bottom:1px solid #e6e6e0;white-space:nowrap;">' . esc_html( $money( (int) $item['unit_price'] * (int) $item['quantity'] ) ) . '</td></tr>';
		}
		$body .= '<tr><td></td><td style="padding:10px 0 0;font-weight:700;">' . esc_html__( 'Subtotal', 'zestcart' ) . '</td><td align="right" style="padding:10px 0 0;font-weight:700;">' . esc_html( $money( (int) ( $args['subtotal'] ?? 0 ) ) ) . '</td></tr></table>';
		$body .= $t->button( (string) ( $args['recover_url'] ?? home_url( '/' ) ), __( 'Return to your cart', 'zestcart' ) );
		$body .= '<p style="margin:0;font-size:12.5px;color:#6b6b63;">' . esc_html__( 'You’re getting this because you started a checkout with this email address.', 'zestcart' ) . ' <a href="' . esc_url( (string) ( $args['unsubscribe_url'] ?? home_url( '/' ) ) ) . '" style="color:#6b6b63;">' . esc_html__( 'Don’t send me cart reminders', 'zestcart' ) . '</a></p>';

		/** This filter is documented in includes/Emails/Email.php */
		$body = (string) apply_filters( 'zestcart_email_body', $body, $this, $order, $args );
		$html = $t->layout( $fill( (string) $s['heading'] ), $body, $intro );
		return array(
			'subject' => $fill( (string) $s['subject'] ),
			'html'    => $html,
			'text'    => Template::to_text( $html ),
		);
	}
}
