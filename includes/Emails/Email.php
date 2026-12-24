<?php
/**
 * Base class for transactional emails.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Emails;

use ZestCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * One email (e.g. "Order confirmation"). Like payment gateways, an email declares
 * its settings fields and ZestCart draws them in Settings → Emails, so add-on
 * emails look native without any admin code.
 *
 * Subclasses supply the id, labels and default words, and may add content with
 * extra(). Subject, heading and intro accept placeholders: {store_name},
 * {order_number}, {order_date}, {customer_first_name}, {order_total}.
 */
abstract class Email {

	/**
	 * Unique ID (letters, digits, underscores).
	 */
	abstract public function id(): string;

	/**
	 * Admin label.
	 */
	abstract public function title(): string;

	/**
	 * When it's sent, in a sentence.
	 */
	abstract public function description(): string;

	/**
	 * Default subject line.
	 */
	abstract protected function default_subject(): string;

	/**
	 * Default heading inside the email.
	 */
	abstract protected function default_heading(): string;

	/**
	 * Default opening paragraph.
	 */
	abstract protected function default_intro(): string;

	/**
	 * True for emails to the store team; false for emails to the customer.
	 */
	public function to_admin(): bool {
		return false;
	}

	/**
	 * Sent at most once per order (e.g. confirmations), even if the status bounces.
	 */
	public function once(): bool {
		return false;
	}

	/**
	 * Settings fields (same shape as payment gateway fields).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		$tags   = '{store_name}, {order_number}, {order_date}, {customer_first_name}, {order_total}';
		$fields = array(
			array(
				'key'     => 'enabled',
				'type'    => 'toggle',
				'label'   => __( 'Send this email', 'zestcart' ),
				'default' => true,
			),
		);
		if ( $this->to_admin() ) {
			$fields[] = array(
				'key'     => 'recipient',
				'type'    => 'text',
				'label'   => __( 'Send to', 'zestcart' ),
				'help'    => __( 'One or more addresses, separated by commas.', 'zestcart' ),
				'default' => (string) zestcart()->settings->get( 'store_email' ),
			);
		}
		return array_merge(
			$fields,
			array(
				array(
					'key'     => 'subject',
					'type'    => 'text',
					'label'   => __( 'Subject', 'zestcart' ),
					/* translators: %s: list of placeholders. */
					'help'    => sprintf( __( 'You can use %s.', 'zestcart' ), $tags ),
					'default' => $this->default_subject(),
				),
				array(
					'key'     => 'heading',
					'type'    => 'text',
					'label'   => __( 'Heading', 'zestcart' ),
					'default' => $this->default_heading(),
				),
				array(
					'key'     => 'intro',
					'type'    => 'textarea',
					'label'   => __( 'Message', 'zestcart' ),
					'help'    => __( 'Shown above the order details.', 'zestcart' ),
					'default' => $this->default_intro(),
				),
			)
		);
	}

	/**
	 * Saved values with defaults filled in.
	 *
	 * @return array<string, mixed>
	 */
	public function settings(): array {
		$saved  = get_option( 'zestcart_email_' . $this->id(), array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$values = array();
		foreach ( $this->fields() as $f ) {
			$values[ $f['key'] ] = array_key_exists( $f['key'], $saved ) ? $saved[ $f['key'] ] : $f['default'];
		}
		return $values;
	}

	/**
	 * Validates and saves settings.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error Saved values.
	 */
	public function save( array $input ) {
		$values = $this->settings();
		$errors = array();
		foreach ( $this->fields() as $f ) {
			if ( ! array_key_exists( $f['key'], $input ) ) {
				continue;
			}
			$v = $input[ $f['key'] ];
			if ( 'toggle' === $f['type'] ) {
				$values[ $f['key'] ] = (bool) $v;
			} elseif ( 'textarea' === $f['type'] ) {
				$values[ $f['key'] ] = mb_substr( sanitize_textarea_field( (string) $v ), 0, 2000 );
			} else {
				$values[ $f['key'] ] = mb_substr( sanitize_text_field( (string) $v ), 0, 255 );
			}
		}
		if ( $this->to_admin() ) {
			foreach ( self::split( (string) $values['recipient'] ) as $address ) {
				if ( ! is_email( $address ) ) {
					/* translators: %s: email address. */
					$errors['recipient'] = sprintf( __( '“%s” isn’t a valid email address.', 'zestcart' ), $address );
				}
			}
			if ( ! self::split( (string) $values['recipient'] ) ) {
				$errors['recipient'] = __( 'Enter at least one address.', 'zestcart' );
			}
		}
		if ( '' === trim( (string) $values['subject'] ) ) {
			$errors['subject'] = __( 'Enter a subject.', 'zestcart' );
		}
		if ( $errors ) {
			return new \WP_Error(
				'zestcart_invalid_email',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		update_option( 'zestcart_email_' . $this->id(), $values, false );
		return $values;
	}

	/**
	 * Whether it's switched on.
	 */
	public function enabled(): bool {
		return (bool) $this->settings()['enabled'];
	}

	/**
	 * Who gets it.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<int, string>
	 */
	public function recipients( array $order ): array {
		return $this->to_admin() ? self::split( (string) $this->settings()['recipient'] ) : array_filter( array( (string) $order['email'] ) );
	}

	/**
	 * Builds the message.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details (e.g. refund amount, note text).
	 * @return array{subject: string, html: string, text: string}
	 */
	public function build( array $order, array $args = array() ): array {
		$s       = $this->settings();
		$t       = new Template();
		$subject = $this->fill( (string) $s['subject'], $order );
		$heading = $this->fill( (string) $s['heading'], $order );
		$intro   = $this->fill( (string) $s['intro'], $order );

		$custom = \ZestCart\Support\Templates::overridden( 'emails/' . $this->id() . '.php' );
		if ( $custom ) {
			// The theme supplies this email's content; the shared layout still frames it.
			$body = \ZestCart\Support\Templates::render(
				'emails/' . $this->id() . '.php',
				array(
					'order' => $order,
					'args'  => $args,
					'email' => $this,
					't'     => $t,
					'intro' => $intro,
				)
			);
		} else {
			$body  = '' !== trim( $intro ) ? $t->paragraph( $intro ) : '';
			$body .= $this->extra( $order, $args, $t );
			$body .= $t->order_table( $order );
			$body .= $t->fields( $order, $this->to_admin() );
			$body .= $t->addresses( $order );
		}

		/**
		 * Filters an email's inner HTML before it is wrapped in the layout.
		 *
		 * @param string $body  Inner HTML.
		 * @param Email  $email The email.
		 * @param array  $order The order.
		 * @param array  $args  Trigger details.
		 */
		$body = (string) apply_filters( 'zestcart_email_body', $body, $this, $order, $args );
		$html = $t->layout( $heading, $body, $intro );
		return array(
			'subject' => $subject,
			'html'    => $html,
			'text'    => Template::to_text( $html ),
		);
	}

	/**
	 * Extra content between the intro and the order table.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $args  Trigger details.
	 * @param Template             $t     Template helpers.
	 */
	protected function extra( array $order, array $args, Template $t ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		return '';
	}

	/**
	 * Admin link to the order.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	protected function admin_url( array $order ): string {
		return admin_url( 'admin.php?page=zestcart-orders&id=' . (int) $order['id'] );
	}

	/**
	 * The shopper's link to their order page.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	protected function order_url( array $order ): string {
		return \ZestCart\Frontend\PaymentReturn::order_received_url( $order );
	}

	/**
	 * Replaces placeholders.
	 *
	 * @param string               $text  Text.
	 * @param array<string, mixed> $order Order.
	 */
	protected function fill( string $text, array $order ): string {
		$first = (string) ( $order['billing']['first_name'] ?? '' );
		return strtr(
			$text,
			array(
				'{store_name}'          => (string) zestcart()->settings->get( 'store_name' ),
				'{order_number}'        => (string) $order['number'],
				'{order_date}'          => $order['created_at'] ? wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $order['created_at'] ) ) : '',
				'{customer_first_name}' => '' !== $first ? $first : __( 'there', 'zestcart' ),
				'{order_total}'         => Money::format( (int) $order['total'], (string) $order['currency'] ),
			)
		);
	}

	/**
	 * Admin list for Settings → Emails.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id(),
			'title'       => $this->title(),
			'description' => $this->description(),
			'to_admin'    => $this->to_admin(),
			'enabled'     => $this->enabled(),
			'fields'      => $this->fields(),
			'values'      => $this->settings(),
			'builtin'     => str_starts_with( static::class, 'ZestCart\\Emails\\' ),
			'theme'       => \ZestCart\Support\Templates::overridden( 'emails/' . $this->id() . '.php' ),
		);
	}

	/**
	 * "a@x.com, b@y.com" → list.
	 *
	 * @param string $addresses Comma-separated addresses.
	 * @return array<int, string>
	 */
	protected static function split( string $addresses ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $addresses ) ) ) );
	}
}
