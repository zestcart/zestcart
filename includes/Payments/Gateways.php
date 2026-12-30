<?php
/**
 * Payment gateway registry.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Payments;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Holds every registered gateway and stores their declared settings.
 *
 * Add-ons register with the `zestcart_payment_gateways` filter:
 *
 *     add_filter( 'zestcart_payment_gateways', function ( $gateways ) {
 *         $gateways[] = new My_Gateway();
 *         return $gateways;
 *     } );
 */
final class Gateways {

	private const FIELD_TYPES = array( 'text', 'password', 'textarea', 'toggle', 'select' );

	/**
	 * Registered gateways by ID.
	 *
	 * @var array<string, Gateway>|null
	 */
	private ?array $gateways = null;

	/**
	 * All registered gateways, in display order.
	 *
	 * @return array<string, Gateway>
	 */
	public function all(): array {
		if ( null === $this->gateways ) {
			/**
			 * Filters the payment gateways. Add your Gateway instance to the array.
			 *
			 * @param array<int, mixed> $gateways Gateway instances. Anything that isn't a Gateway is ignored.
			 */
			$list = apply_filters(
				'zestcart_payment_gateways',
				array( new CashOnDelivery(), new BankTransfer(), new StripeCheckout(), new PayPal(), new Razorpay() )
			);

			$this->gateways = array();
			foreach ( $list as $gateway ) {
				if ( $gateway instanceof Gateway && preg_match( '/^[a-z0-9_-]{1,40}$/', $gateway->id() ) ) {
					$this->gateways[ $gateway->id() ] = $gateway;
				}
			}
		}
		return $this->gateways;
	}

	/**
	 * Gateways the shopper can choose, optionally only those that take a currency.
	 *
	 * @param string|null $currency ISO code to charge in.
	 * @return array<string, Gateway>
	 */
	public function enabled( ?string $currency = null ): array {
		return array_filter( $this->all(), static fn( Gateway $g ): bool => $g->enabled() && ( null === $currency || $g->supports_currency( $currency ) ) );
	}

	/**
	 * One gateway by ID.
	 *
	 * @param string $id Gateway ID.
	 */
	public function get( string $id ): ?Gateway {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Everything Settings → Payments needs to draw each gateway. Secrets are never sent back.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_admin(): array {
		$out = array();
		foreach ( $this->all() as $gateway ) {
			$fields = array();
			$values = array();
			foreach ( $gateway->all_fields() as $key => $field ) {
				if ( ! in_array( $field['type'], self::FIELD_TYPES, true ) ) {
					continue;
				}
				$fields[]       = array(
					'key'      => $key,
					'type'     => $field['type'],
					'label'    => $field['label'],
					'help'     => $field['help'] ?? '',
					'options'  => $field['options'] ?? null,
					'required' => ! empty( $field['required'] ),
				);
				$value          = $gateway->option( $key );
				$values[ $key ] = 'password' === $field['type'] ? '' : $value;
				if ( 'password' === $field['type'] ) {
					$values[ $key . '__saved' ] = '' !== (string) $value;
				}
			}
			$out[] = array(
				'id'          => $gateway->id(),
				'title'       => $gateway->title(),
				'description' => $gateway->description(),
				'enabled'     => $gateway->enabled(),
				'configured'  => $gateway->is_configured(),
				'supports'    => array_values( $gateway->supports() ),
				'builtin'     => 0 === strpos( get_class( $gateway ), 'ZestCart\\Payments\\' ),
				'test_mode'   => $gateway->test_mode(),
				'fields'      => $fields,
				'values'      => $values,
			);
		}
		return $out;
	}

	/**
	 * Validates and saves a gateway's settings.
	 *
	 * @param string               $id     Gateway ID.
	 * @param array<string, mixed> $values Submitted values (partial is fine; blank passwords keep the saved one).
	 * @return true|WP_Error WP_Error carries data.fields on validation failure.
	 */
	public function save( string $id, array $values ) {
		$gateway = $this->get( $id );
		if ( ! $gateway ) {
			return new WP_Error( 'zestcart_not_found', __( 'Unknown payment method.', 'zestcart' ), array( 'status' => 404 ) );
		}

		$fields  = $gateway->all_fields();
		$current = get_option( $gateway->option_name(), array() );
		$current = is_array( $current ) ? $current : array();
		$next    = $current;
		$errors  = array();

		foreach ( $fields as $key => $field ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$raw = $values[ $key ];
			switch ( $field['type'] ) {
				case 'toggle':
					$next[ $key ] = wp_validate_boolean( $raw );
					break;
				case 'textarea':
					$next[ $key ] = mb_substr( sanitize_textarea_field( (string) $raw ), 0, 2000 );
					break;
				case 'password':
					// Blank means "keep what's saved" (we never send secrets back to the browser).
					if ( '' !== trim( (string) $raw ) ) {
						$next[ $key ] = trim( (string) $raw );
					}
					break;
				case 'select':
					$raw = (string) $raw;
					if ( ! isset( $field['options'][ $raw ] ) ) {
						$errors[ $key ] = __( 'Choose one of the listed options.', 'zestcart' );
					} else {
						$next[ $key ] = $raw;
					}
					break;
				default:
					$next[ $key ] = mb_substr( sanitize_text_field( (string) $raw ), 0, 200 );
			}
		}

		$errors = array_merge( $errors, $gateway->validate_settings( $next ) );

		if ( ! empty( $next['enabled'] ) ) {
			foreach ( $fields as $key => $field ) {
				if ( ! empty( $field['required'] ) && '' === trim( (string) ( $next[ $key ] ?? '' ) ) ) {
					$errors[ $key ] = __( 'Required to turn this payment method on.', 'zestcart' );
				}
			}
		}

		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_gateway_settings',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		update_option( $gateway->option_name(), $next, false );
		$gateway->reset_options();

		/**
		 * Fires after a gateway's settings are saved.
		 *
		 * @param string  $id      Gateway ID.
		 * @param Gateway $gateway The gateway.
		 */
		do_action( 'zestcart_gateway_settings_saved', $id, $gateway );
		return true;
	}
}
