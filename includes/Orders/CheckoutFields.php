<?php
/**
 * Editable checkout fields.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * What checkout asks for, set in Settings → Checkout:
 *
 * - Built-in fields that stores often change (company, apartment, state, phone,
 *   order note) can be required, optional or hidden. Name, street, city, postcode,
 *   country and email are always asked: payments and delivery depend on them.
 * - Custom fields (text, paragraph, dropdown, checkbox) in the Contact, Address or
 *   "Additional information" section, optional or required. Answers are stored on the
 *   order (meta `_fields`) and shown in the admin, on the confirmation page and in emails.
 */
final class CheckoutFields {

	public const OPTION = 'zestcart_checkout_fields';
	public const META   = '_fields';

	public const MODES    = array( 'required', 'optional', 'hidden' );
	public const TYPES    = array( 'text', 'textarea', 'select', 'checkbox' );
	public const SECTIONS = array( 'contact', 'address', 'additional' );

	/**
	 * Built-in fields that can be changed, with their defaults.
	 *
	 * @return array<string, array{label: string, default: string, modes: array<int, string>}>
	 */
	public static function core_fields(): array {
		return array(
			'company'       => array(
				'label'   => __( 'Company', 'zestcart' ),
				'default' => 'hidden',
				'modes'   => self::MODES,
			),
			'line2'         => array(
				'label'   => __( 'Apartment, suite, etc.', 'zestcart' ),
				'default' => 'optional',
				'modes'   => self::MODES,
			),
			'state'         => array(
				'label'   => __( 'State / region', 'zestcart' ),
				'default' => 'optional',
				'modes'   => self::MODES,
			),
			'phone'         => array(
				'label'   => __( 'Phone', 'zestcart' ),
				'default' => 'optional',
				'modes'   => self::MODES,
			),
			'customer_note' => array(
				'label'   => __( 'Order note', 'zestcart' ),
				'default' => 'optional',
				'modes'   => array( 'optional', 'hidden' ),
			),
		);
	}

	/**
	 * Current configuration with defaults filled in.
	 *
	 * @return array{core: array<string, string>, custom: array<int, array<string, mixed>>}
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$core  = array();
		foreach ( self::core_fields() as $key => $def ) {
			$mode         = (string) ( $saved['core'][ $key ] ?? $def['default'] );
			$core[ $key ] = in_array( $mode, $def['modes'], true ) ? $mode : $def['default'];
		}

		/**
		 * Filters checkout field settings (add-ons can add fields in code).
		 *
		 * @param array $config { core: { key: mode }, custom: [ field, … ] }.
		 */
		return (array) apply_filters(
			'zestcart_checkout_fields',
			array(
				'core'   => $core,
				'custom' => is_array( $saved['custom'] ?? null ) ? array_values( $saved['custom'] ) : array(),
			)
		);
	}

	/**
	 * Mode of a built-in field.
	 *
	 * @param string $key Field key.
	 */
	public static function mode( string $key ): string {
		return self::get()['core'][ $key ] ?? 'optional';
	}

	/**
	 * Validates and saves settings.
	 *
	 * @param array<string, mixed> $input core{}, custom[].
	 * @return array<string, mixed>|WP_Error Saved config.
	 */
	public static function save( array $input ) {
		$errors = array();
		$core   = array();
		foreach ( self::core_fields() as $key => $def ) {
			$mode         = (string) ( $input['core'][ $key ] ?? $def['default'] );
			$core[ $key ] = in_array( $mode, $def['modes'], true ) ? $mode : $def['default'];
		}

		$custom = array();
		$seen   = array();
		foreach ( array_values( (array) ( $input['custom'] ?? array() ) ) as $i => $f ) {
			$label = trim( sanitize_text_field( (string) ( $f['label'] ?? '' ) ) );
			$key   = sanitize_key( (string) ( $f['key'] ?? '' ) );
			$key   = '' !== $key ? $key : sanitize_key( str_replace( array( ' ', '-' ), '_', strtolower( $label ) ) );
			$type  = (string) ( $f['type'] ?? 'text' );
			if ( '' === $label ) {
				$errors[ "custom.$i.label" ] = __( 'Give the field a label.', 'zestcart' );
			}
			if ( '' === $key || isset( $seen[ $key ] ) || in_array( $key, array( 'email', 'first_name', 'last_name', 'line1', 'city', 'postcode', 'country' ), true ) ) {
				$errors[ "custom.$i.key" ] = __( 'Use a different label: another field already has this name.', 'zestcart' );
			}
			if ( ! in_array( $type, self::TYPES, true ) ) {
				$errors[ "custom.$i.type" ] = __( 'Choose a field type.', 'zestcart' );
			}
			$options = array();
			if ( 'select' === $type ) {
				$options = array_values( array_unique( array_filter( array_map( static fn( $o ) => mb_substr( trim( sanitize_text_field( (string) $o ) ), 0, 100 ), (array) ( $f['options'] ?? array() ) ) ) ) );
				if ( count( $options ) < 2 ) {
					$errors[ "custom.$i.options" ] = __( 'Add at least two choices.', 'zestcart' );
				}
			}
			$section      = (string) ( $f['section'] ?? 'additional' );
			$seen[ $key ] = true;
			$custom[]     = array(
				'key'      => mb_substr( $key, 0, 40 ),
				'label'    => mb_substr( $label, 0, 100 ),
				'type'     => $type,
				'required' => ! empty( $f['required'] ),
				'section'  => in_array( $section, self::SECTIONS, true ) ? $section : 'additional',
				'help'     => mb_substr( sanitize_text_field( (string) ( $f['help'] ?? '' ) ), 0, 200 ),
				'options'  => $options,
				'in_email' => ! isset( $f['in_email'] ) || ! empty( $f['in_email'] ),
			);
		}
		if ( count( $custom ) > 30 ) {
			$errors['custom'] = __( 'Up to 30 custom fields.', 'zestcart' );
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_fields',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}
		$value = array(
			'core'   => $core,
			'custom' => $custom,
		);
		update_option( self::OPTION, $value, false );
		return self::get();
	}

	/**
	 * Checks the shopper's answers to custom fields.
	 *
	 * @param array<string, mixed> $input Raw `fields` object from checkout.
	 * @return array{values: array<int, array{key: string, label: string, value: string, in_email: bool}>, errors: array<string, string>}
	 */
	public static function collect( array $input ): array {
		$values = array();
		$errors = array();
		foreach ( self::get()['custom'] as $f ) {
			$raw = $input[ $f['key'] ] ?? '';
			if ( 'checkbox' === $f['type'] ) {
				$value = ! empty( $raw ) && 'false' !== $raw ? __( 'Yes', 'zestcart' ) : '';
			} elseif ( 'textarea' === $f['type'] ) {
				$value = mb_substr( trim( sanitize_textarea_field( (string) $raw ) ), 0, 1000 );
			} else {
				$value = mb_substr( trim( sanitize_text_field( (string) $raw ) ), 0, 255 );
			}
			if ( 'select' === $f['type'] && '' !== $value && ! in_array( $value, $f['options'], true ) ) {
				$errors[ 'fields.' . $f['key'] ] = __( 'Choose one of the options.', 'zestcart' );
				continue;
			}
			if ( $f['required'] && '' === $value ) {
				$errors[ 'fields.' . $f['key'] ] = 'checkbox' === $f['type'] ? __( 'Please tick this box to continue.', 'zestcart' ) : __( 'This field is required.', 'zestcart' );
				continue;
			}
			if ( '' !== $value ) {
				$values[] = array(
					'key'      => $f['key'],
					'label'    => $f['label'],
					'value'    => $value,
					'in_email' => (bool) $f['in_email'],
				);
			}
		}
		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}
}
