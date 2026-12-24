<?php
/**
 * Declared fields: the schema extensions use for their settings, validated and stored by core.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A field: { key, type, label, help?, required?, default?, placeholder?, options? (select:
 * value => label), min?, max? (number), section? }. Types: text, textarea, number, email,
 * url, password, toggle, select, money (integer minor units, store currency).
 *
 * The admin draws these with the UI kit (SchemaField), so extensions ship no admin code.
 */
final class Fields {

	public const TYPES = array( 'text', 'textarea', 'number', 'email', 'url', 'password', 'toggle', 'select', 'money' );

	/**
	 * Checks field definitions (e.g. from a manifest). Returns the clean list and problems.
	 *
	 * @param mixed $raw Definitions.
	 * @return array{fields: array<int, array<string, mixed>>, problems: array<int, string>}
	 */
	public static function define( $raw ): array {
		$fields   = array();
		$problems = array();
		$seen     = array();
		foreach ( is_array( $raw ) ? array_values( $raw ) : array() as $i => $f ) {
			$key  = is_array( $f ) ? (string) ( $f['key'] ?? '' ) : '';
			$type = is_array( $f ) ? (string) ( $f['type'] ?? 'text' ) : '';
			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $key ) ) {
				/* translators: %d: field position. */
				$problems[] = sprintf( __( 'Setting %d needs a key of lowercase letters, numbers and underscores.', 'zestcart' ), $i + 1 );
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				/* translators: %s: field key. */
				$problems[] = sprintf( __( 'Setting “%s” is declared twice.', 'zestcart' ), $key );
				continue;
			}
			if ( ! in_array( $type, self::TYPES, true ) ) {
				/* translators: 1: field key, 2: type. */
				$problems[] = sprintf( __( 'Setting “%1$s” has an unknown type “%2$s”.', 'zestcart' ), $key, $type );
				continue;
			}
			$seen[ $key ] = true;
			$field        = array(
				'key'         => $key,
				'type'        => $type,
				'label'       => sanitize_text_field( (string) ( $f['label'] ?? $key ) ),
				'help'        => sanitize_text_field( (string) ( $f['help'] ?? '' ) ),
				'placeholder' => sanitize_text_field( (string) ( $f['placeholder'] ?? '' ) ),
				'required'    => ! empty( $f['required'] ),
				'section'     => sanitize_text_field( (string) ( $f['section'] ?? '' ) ),
			);
			if ( 'select' === $type ) {
				$options = array();
				foreach ( (array) ( $f['options'] ?? array() ) as $value => $label ) {
					$options[ (string) $value ] = sanitize_text_field( (string) $label );
				}
				if ( ! $options ) {
					/* translators: %s: field key. */
					$problems[] = sprintf( __( 'Setting “%s” is a select with no options.', 'zestcart' ), $key );
					continue;
				}
				$field['options'] = $options;
			}
			if ( 'number' === $type ) {
				$field['min'] = isset( $f['min'] ) && is_numeric( $f['min'] ) ? (float) $f['min'] : null;
				$field['max'] = isset( $f['max'] ) && is_numeric( $f['max'] ) ? (float) $f['max'] : null;
			}
			$field['default'] = self::default_for( $field, $f['default'] ?? null );
			$fields[]         = $field;
		}
		return array(
			'fields'   => $fields,
			'problems' => $problems,
		);
	}

	/**
	 * A sensible default of the right type.
	 *
	 * @param array<string, mixed> $field   Field.
	 * @param mixed                $declared Declared default.
	 * @return mixed
	 */
	private static function default_for( array $field, $declared ) {
		switch ( $field['type'] ) {
			case 'toggle':
				return (bool) $declared;
			case 'number':
				return is_numeric( $declared ) ? $declared + 0 : null;
			case 'money':
				return is_numeric( $declared ) ? (int) $declared : null;
			case 'select':
				return isset( $field['options'][ (string) $declared ] ) ? (string) $declared : (string) array_key_first( $field['options'] );
			case 'password':
				return '';
			default:
				return is_scalar( $declared ) ? (string) $declared : '';
		}
	}

	/**
	 * Saved values with defaults for anything unset.
	 *
	 * @param array<int, array<string, mixed>> $fields Fields.
	 * @param array<string, mixed>             $saved  Stored values.
	 * @return array<string, mixed>
	 */
	public static function values( array $fields, array $saved ): array {
		$out = array();
		foreach ( $fields as $f ) {
			$out[ $f['key'] ] = array_key_exists( $f['key'], $saved ) ? $saved[ $f['key'] ] : $f['default'];
		}
		return $out;
	}

	/**
	 * Validates input against the fields. Passwords left empty keep their saved value.
	 *
	 * @param array<int, array<string, mixed>> $fields Fields.
	 * @param array<string, mixed>             $input  Submitted values.
	 * @param array<string, mixed>             $saved  Current values.
	 * @return array{values: array<string, mixed>, errors: array<string, string>}
	 */
	public static function clean( array $fields, array $input, array $saved ): array {
		$values = array();
		$errors = array();
		foreach ( $fields as $f ) {
			$k   = $f['key'];
			$raw = $input[ $k ] ?? null;
			switch ( $f['type'] ) {
				case 'toggle':
					$v = (bool) $raw;
					break;
				case 'number':
					if ( null === $raw || '' === $raw ) {
						$v = null;
					} elseif ( ! is_numeric( $raw ) ) {
						$errors[ $k ] = __( 'Enter a number.', 'zestcart' );
						$v            = null;
					} else {
						$v = $raw + 0;
						if ( null !== $f['min'] && $v < $f['min'] ) {
							/* translators: %s: minimum. */
							$errors[ $k ] = sprintf( __( 'At least %s.', 'zestcart' ), $f['min'] + 0 );
						} elseif ( null !== $f['max'] && $v > $f['max'] ) {
							/* translators: %s: maximum. */
							$errors[ $k ] = sprintf( __( 'At most %s.', 'zestcart' ), $f['max'] + 0 );
						}
					}
					break;
				case 'money':
					$v = null === $raw || '' === $raw ? null : ( is_numeric( $raw ) && (int) $raw >= 0 ? (int) $raw : null );
					if ( null !== $raw && '' !== $raw && null === $v ) {
						$errors[ $k ] = __( 'Enter an amount.', 'zestcart' );
					}
					break;
				case 'select':
					$v = (string) $raw;
					if ( ! isset( $f['options'][ $v ] ) ) {
						$errors[ $k ] = __( 'Choose one of the options.', 'zestcart' );
						$v            = $f['default'];
					}
					break;
				case 'email':
					$v = sanitize_email( (string) $raw );
					if ( '' !== trim( (string) $raw ) && ! is_email( $v ) ) {
						$errors[ $k ] = __( 'Enter a valid email address.', 'zestcart' );
					}
					break;
				case 'url':
					$v = esc_url_raw( trim( (string) $raw ), array( 'http', 'https' ) );
					if ( '' !== trim( (string) $raw ) && '' === $v ) {
						$errors[ $k ] = __( 'Enter a full link starting with https://.', 'zestcart' );
					}
					break;
				case 'password':
					$v = '' === (string) $raw ? (string) ( $saved[ $k ] ?? '' ) : trim( (string) $raw );
					break;
				case 'textarea':
					$v = mb_substr( sanitize_textarea_field( (string) $raw ), 0, 5000 );
					break;
				default:
					$v = mb_substr( sanitize_text_field( (string) $raw ), 0, 500 );
			}
			if ( $f['required'] && ( null === $v || '' === $v ) && ! isset( $errors[ $k ] ) && 'toggle' !== $f['type'] ) {
				$errors[ $k ] = __( 'This field is required.', 'zestcart' );
			}
			$values[ $k ] = $v;
		}
		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Values safe to send to the browser: passwords become "is one saved?".
	 *
	 * @param array<int, array<string, mixed>> $fields Fields.
	 * @param array<string, mixed>             $values Values.
	 * @return array{values: array<string, mixed>, saved: array<string, bool>}
	 */
	public static function for_browser( array $fields, array $values ): array {
		$saved = array();
		foreach ( $fields as $f ) {
			if ( 'password' === $f['type'] ) {
				$saved[ $f['key'] ]  = '' !== (string) ( $values[ $f['key'] ] ?? '' );
				$values[ $f['key'] ] = '';
			}
		}
		return array(
			'values' => $values,
			'saved'  => $saved,
		);
	}
}
