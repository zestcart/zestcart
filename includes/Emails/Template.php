<?php
/**
 * Email layout and building blocks.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

use ZestCart\Orders\OrderStatus;
use ZestCart\Support\Countries;
use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Table-based HTML with inline styles: the only layout every mail client
 * (Gmail, Outlook, Apple Mail) draws the same. 600px wide, one column on phones.
 */
final class Template {

	public const OPTION = 'zestcart_email_settings';

	/**
	 * Email-wide settings with defaults.
	 *
	 * @return array{from_name: string, from_email: string, brand_color: string, footer_text: string}
	 */
	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'from_name'   => (string) ( $saved['from_name'] ?? zestcart()->settings->get( 'store_name' ) ),
			'from_email'  => (string) ( $saved['from_email'] ?? zestcart()->settings->get( 'store_email' ) ),
			'brand_color' => (string) ( $saved['brand_color'] ?? '#3f6212' ),
			'footer_text' => (string) ( $saved['footer_text'] ?? '' ),
		);
	}

	/**
	 * Validates and stores the email-wide settings.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, string>|\WP_Error
	 */
	public static function save_settings( array $input ) {
		$errors = array();
		$email  = sanitize_email( (string) ( $input['from_email'] ?? '' ) );
		if ( ! is_email( $email ) ) {
			$errors['from_email'] = __( 'Enter a valid email address.', 'zestcart' );
		}
		$color = (string) ( $input['brand_color'] ?? '' );
		if ( ! preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ) {
			$errors['brand_color'] = __( 'Use a colour like #3f6212.', 'zestcart' );
		}
		if ( $errors ) {
			return new \WP_Error(
				'zestcart_invalid_email_settings',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		$value = array(
			'from_name'   => mb_substr( sanitize_text_field( (string) ( $input['from_name'] ?? '' ) ), 0, 100 ),
			'from_email'  => $email,
			'brand_color' => strtolower( $color ),
			'footer_text' => mb_substr( sanitize_textarea_field( (string) ( $input['footer_text'] ?? '' ) ), 0, 500 ),
		);
		update_option( self::OPTION, $value, false );
		return self::settings();
	}

	/**
	 * The whole email.
	 *
	 * @param string $heading   Big heading.
	 * @param string $body      Inner HTML (already escaped).
	 * @param string $preheader Line shown in the inbox list after the subject.
	 */
	public function layout( string $heading, string $body, string $preheader = '' ): string {
		$s      = self::settings();
		$brand  = $s['brand_color'];
		$store  = (string) zestcart()->settings->get( 'store_name' );
		$logo   = (int) get_theme_mod( 'custom_logo' );
		$logo   = $logo ? wp_get_attachment_image_url( $logo, 'medium' ) : '';
		$footer = '' !== $s['footer_text'] ? $s['footer_text'] : $store;
		if ( \ZestCart\Support\Templates::overridden( 'emails/layout.php' ) ) {
			return \ZestCart\Support\Templates::render(
				'emails/layout.php',
				array(
					'heading'   => $heading,
					'body'      => $body,
					'preheader' => $preheader,
					'settings'  => $s,
					'store'     => $store,
					'logo'      => (string) $logo,
				)
			);
		}
		$mark = $logo
			? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $store ) . '" height="40" style="display:block;height:40px;width:auto;border:0;">'
			: '<span style="font-size:18px;font-weight:700;color:#111111;">' . esc_html( $store ) . '</span>';

		return self::mirror(
			'<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . esc_html( $heading ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f4f1;-webkit-text-size-adjust:100%;">'
			. '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . esc_html( $preheader ) . '</div>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f1;"><tr><td align="center" style="padding:32px 12px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#1c1c19;font-size:15px;line-height:1.55;">'
			. '<tr><td style="padding:0 4px 20px;">' . $mark . '</td></tr>'
			. '<tr><td style="background:#ffffff;border-radius:12px;border-top:4px solid ' . esc_attr( $brand ) . ';padding:32px 32px 28px;">'
			. '<h1 style="margin:0 0 16px;font-size:24px;line-height:1.25;font-weight:700;color:#111111;">' . esc_html( $heading ) . '</h1>'
			. $body
			. '</td></tr>'
			. '<tr><td style="padding:20px 4px 0;font-size:12.5px;color:#6b6b63;text-align:center;">' . nl2br( esc_html( $footer ) ) . '<br><a href="' . esc_url( home_url( '/' ) ) . '" style="color:#6b6b63;">' . esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</a></td></tr>'
			. '</table></td></tr></table></body></html>'
		);
	}

	/**
	 * Right-to-left languages (Arabic, Hebrew…): the email reads right to left, and the
	 * columns, borders and alignments that point a side swap over.
	 *
	 * @param string $html Email HTML.
	 */
	public static function mirror( string $html ): string {
		if ( ! is_rtl() ) {
			return $html;
		}
		$html = (string) preg_replace( '/<html /', '<html dir="rtl" ', $html, 1 );
		$html = (string) preg_replace( '/<body style="/', '<body dir="rtl" style="direction:rtl;text-align:right;', $html, 1 );
		return strtr(
			$html,
			array(
				'align="right"'    => 'align="left"',
				'align="left"'     => 'align="right"',
				'border-left:'     => 'border-right:',
				'border-right:'    => 'border-left:',
				'text-align:left'  => 'text-align:right',
				'text-align:right' => 'text-align:left',
			)
		);
	}

	/**
	 * A paragraph; plain text in, line breaks kept.
	 *
	 * @param string $text Text.
	 */
	public function paragraph( string $text ): string {
		return '<p style="margin:0 0 16px;">' . nl2br( esc_html( $text ) ) . '</p>';
	}

	/**
	 * A call-to-action button (bulletproof: a padded table cell, works in Outlook).
	 *
	 * @param string $url   Link.
	 * @param string $label Label.
	 */
	public function button( string $url, string $label ): string {
		$brand = self::settings()['brand_color'];
		return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0 24px;"><tr><td style="border-radius:8px;background:' . esc_attr( $brand ) . ';">'
			. '<a href="' . esc_url( $url ) . '" style="display:inline-block;padding:12px 22px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:8px;">' . esc_html( $label ) . '</a></td></tr></table>';
	}

	/**
	 * A tinted box with a title, e.g. payment instructions or a note from the store.
	 *
	 * @param string $title Title.
	 * @param string $text  Plain text.
	 */
	public function callout( string $title, string $text ): string {
		$brand = self::settings()['brand_color'];
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;"><tr><td style="background:#f6f6f2;border-left:3px solid ' . esc_attr( $brand ) . ';border-radius:6px;padding:14px 16px;">'
			. '<strong style="display:block;margin-bottom:4px;">' . esc_html( $title ) . '</strong>' . nl2br( esc_html( $text ) ) . '</td></tr></table>';
	}

	/**
	 * Items and totals.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function order_table( array $order ): string {
		$money = static fn( int $v ): string => Money::format( $v, (string) $order['currency'] );
		$cell  = 'padding:10px 0;border-bottom:1px solid #e6e6e0;vertical-align:top;';
		$date  = $order['created_at'] ? wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $order['created_at'] ) ) : '';

		$html  = '<h2 style="margin:8px 0 4px;font-size:16px;color:#111111;">';
		$html .= esc_html(
			/* translators: %s: order number. */
			sprintf( __( 'Order #%s', 'zestcart' ), $order['number'] )
		);
		$html .= '</h2><p style="margin:0 0 8px;font-size:13px;color:#6b6b63;">' . esc_html( $date ) . ' · ' . esc_html( OrderStatus::labels()[ $order['status'] ] ?? $order['status'] ) . '</p>';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 8px;font-size:14px;">';
		foreach ( $order['items'] as $item ) {
			$label = $item['name'] . ( '' !== (string) $item['variant_label'] ? ' – ' . $item['variant_label'] : '' );
			$html .= '<tr><td style="' . $cell . '">' . esc_html( $label ) . '<br><span style="color:#6b6b63;font-size:13px;">' . esc_html( $money( (int) $item['unit_price'] ) ) . ' × ' . (int) $item['quantity'] . '</span></td>'
				. '<td align="right" style="' . $cell . 'white-space:nowrap;">' . esc_html( $money( (int) ( $item['subtotal'] ?? $item['total'] ) ) ) . '</td></tr>';
		}
		$html .= '</table>';

		$rows   = array( array( __( 'Subtotal', 'zestcart' ), $money( (int) $order['subtotal'] ) ) );
		$codes  = \ZestCart\Orders\OrderRepository::discount_names( $order );
		$rows[] = (int) $order['discount_total'] > 0
			/* translators: %s: coupon codes. */
			? array( $codes ? sprintf( __( 'Discount (%s)', 'zestcart' ), implode( ', ', $codes ) ) : __( 'Discount', 'zestcart' ), '−' . $money( (int) $order['discount_total'] ) )
			: null;
		if ( $order['shipping'] ) {
			$rows[] = array( '' !== (string) $order['shipping_method'] ? (string) $order['shipping_method'] : __( 'Delivery', 'zestcart' ), $order['shipping_total'] ? $money( (int) $order['shipping_total'] ) : __( 'Free', 'zestcart' ) );
		}
		foreach ( (array) ( $order['tax_lines'] ?? array() ) as $t ) {
			$rows[] = array( sprintf( '%s (%s%%)', $t['name'], rtrim( rtrim( number_format( (float) $t['rate'], 4, '.', '' ), '0' ), '.' ) ), $money( (int) $t['amount'] ) );
		}
		if ( (int) $order['refunded_total'] > 0 ) {
			$rows[] = array( __( 'Refunded', 'zestcart' ), '−' . $money( (int) $order['refunded_total'] ) );
		}

		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;font-size:14px;">';
		foreach ( array_filter( $rows ) as $r ) {
			$html .= '<tr><td style="padding:4px 0;color:#6b6b63;">' . esc_html( $r[0] ) . '</td><td align="right" style="padding:4px 0;white-space:nowrap;">' . esc_html( $r[1] ) . '</td></tr>';
		}
		$html .= '<tr><td style="padding:10px 0 0;border-top:1px solid #e6e6e0;font-weight:700;">' . esc_html__( 'Total', 'zestcart' ) . '</td><td align="right" style="padding:10px 0 0;border-top:1px solid #e6e6e0;font-weight:700;white-space:nowrap;">' . esc_html( $money( (int) $order['total'] ) ) . '</td></tr>';
		$html .= '</table>';
		return $html;
	}

	/**
	 * Download links (digital products).
	 *
	 * @param array<int, array<string, mixed>> $downloads From Downloads::for_order().
	 */
	public function downloads( array $downloads ): string {
		if ( ! $downloads ) {
			return '';
		}
		$brand = self::settings()['brand_color'];
		$html  = '<h2 style="margin:8px 0 8px;font-size:16px;color:#111111;">' . esc_html__( 'Your downloads', 'zestcart' ) . '</h2><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;font-size:14px;">';
		foreach ( $downloads as $d ) {
			$notes = array();
			if ( null !== $d['limit'] ) {
				/* translators: %d: downloads allowed. */
				$notes[] = sprintf( _n( '%d download', '%d downloads', (int) $d['limit'], 'zestcart' ), (int) $d['limit'] );
			}
			if ( $d['expires_at'] ) {
				/* translators: %s: date. */
				$notes[] = sprintf( __( 'link works until %s', 'zestcart' ), wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $d['expires_at'] ) ) );
			}
			$html .= '<tr><td style="padding:10px 0;border-bottom:1px solid #e6e6e0;">' . esc_html( $d['name'] ) . ( $notes ? '<br><span style="color:#6b6b63;font-size:13px;">' . esc_html( implode( ' · ', $notes ) ) . '</span>' : '' ) . '</td>'
				. '<td align="right" style="padding:10px 0;border-bottom:1px solid #e6e6e0;"><a href="' . esc_url( $d['url'] ) . '" style="color:' . esc_attr( $brand ) . ';font-weight:600;">' . esc_html__( 'Download', 'zestcart' ) . '</a></td></tr>';
		}
		return $html . '</table>';
	}

	/**
	 * Answers to the store's custom checkout fields.
	 *
	 * @param array<string, mixed> $order    Order.
	 * @param bool                 $everything Include fields hidden from customer emails (store emails).
	 */
	public function fields( array $order, bool $everything ): string {
		$rows = array_filter( (array) ( $order['fields'] ?? array() ), static fn( $f ) => $everything || ! empty( $f['in_email'] ) );
		if ( ! $rows ) {
			return '';
		}
		$html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;font-size:14px;">';
		foreach ( $rows as $f ) {
			$html .= '<tr><td valign="top" style="padding:4px 12px 4px 0;color:#6b6b63;white-space:nowrap;">' . esc_html( $f['label'] ) . '</td><td style="padding:4px 0;">' . nl2br( esc_html( $f['value'] ) ) . '</td></tr>';
		}
		return $html . '</table>';
	}

	/**
	 * Billing and delivery addresses side by side (stacked on phones).
	 *
	 * @param array<string, mixed> $order Order.
	 */
	public function addresses( array $order ): string {
		$blocks = array();
		$pickup = $order['shipping'] ? zestcart()->shipping->pickup_for( $order ) : null;
		if ( $order['shipping'] && null === $pickup ) {
			$blocks[ __( 'Delivering to', 'zestcart' ) ] = $order['shipping'];
		}
		$billing = $order['billing'] ? array_diff_key( (array) $order['billing'], array( 'email' => 1 ) ) : null;
		$same    = $billing && $order['shipping'] && null === $pickup && array_diff_assoc( $billing, (array) $order['shipping'] ) === array();
		if ( $billing && ! $same ) {
			$blocks[ __( 'Billing', 'zestcart' ) ] = $billing;
		}
		if ( ! $blocks && null === $pickup ) {
			return '';
		}
		$html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 8px;font-size:14px;"><tr>';
		if ( null !== $pickup ) {
			$title = '' !== $pickup ? __( 'Collect from', 'zestcart' ) : __( 'Pickup', 'zestcart' );
			$text  = '' !== $pickup ? nl2br( esc_html( $pickup ) ) : esc_html__( 'You collect this order.', 'zestcart' );
			$html .= '<td valign="top" style="padding:0 12px 16px 0;width:50%;"><strong style="display:block;margin-bottom:4px;">' . esc_html( $title ) . '</strong><span style="color:#3d3d38;">' . $text . '</span></td>';
		}
		foreach ( $blocks as $title => $a ) {
			$lines = array_filter(
				array(
					trim( $a['first_name'] . ' ' . $a['last_name'] ),
					$a['company'] ?? '',
					$a['line1'] ?? '',
					$a['line2'] ?? '',
					trim( ( $a['city'] ?? '' ) . ', ' . ( $a['state'] ?? '' ) . ' ' . ( $a['postcode'] ?? '' ), ', ' ),
					Countries::all()[ $a['country'] ?? '' ] ?? ( $a['country'] ?? '' ),
					$a['phone'] ?? '',
				)
			);
			$html .= '<td valign="top" style="padding:0 12px 16px 0;width:50%;"><strong style="display:block;margin-bottom:4px;">' . esc_html( $title ) . '</strong><span style="color:#3d3d38;">' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</span></td>';
		}
		return $html . '</tr></table>';
	}

	/**
	 * Plain-text version of an HTML email, for clients that don't show HTML (and spam filters).
	 *
	 * @param string $html HTML.
	 */
	public static function to_text( string $html ): string {
		$html = (string) preg_replace( '#<(head|style|script)[^>]*>.*?</\1>#is', '', $html );
		$html = (string) preg_replace( '#<div style="display:none[^"]*">.*?</div>#is', '', $html );
		$html = (string) preg_replace( '#<a [^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', '$2 ($1)', $html );
		$html = (string) preg_replace( '#</td>\s*<td[^>]*align="(right|left)"[^>]*>#i', "\t", $html );
		$html = (string) preg_replace( '#</td>\s*<td[^>]*>#i', "\n\n", $html );
		$html = (string) preg_replace( '#<br\s*/?>\n?|</(p|tr|h1|h2|table|strong)>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html, false ), ENT_QUOTES, 'UTF-8' );
		$text = (string) preg_replace( "/[ \t]*\n[ \t]*/", "\n", $text );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}
}
