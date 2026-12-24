<?php
/**
 * Store settings.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart;

defined( 'ABSPATH' ) || exit;

/**
 * Schema-validated store settings, saved as one autoloaded option.
 *
 * Every setting is declared once in schema(); the REST API, validation and
 * (later) the declarative settings UI all read from that declaration.
 */
final class Settings {

	private const OPTION = 'zestcart_settings';

	/**
	 * Setting declarations.
	 *
	 * @return array<string, array{type: string, default: mixed, enum?: array<int, string>, format?: string, min?: int, max?: int, clean?: callable}>
	 */
	public static function schema(): array {
		$schema = array(
			'store_name'               => array(
				'type'    => 'string',
				'default' => (string) get_bloginfo( 'name' ),
			),
			'store_email'              => array(
				'type'    => 'string',
				'format'  => 'email',
				'default' => (string) get_option( 'admin_email' ),
			),
			'store_type'               => array(
				'type'    => 'string',
				'enum'    => array( 'physical', 'digital', 'services', 'mixed' ),
				'default' => 'mixed',
			),
			'store_address1'           => array(
				'type'    => 'string',
				'default' => '',
			),
			'store_city'               => array(
				'type'    => 'string',
				'default' => '',
			),
			'store_state'              => array(
				'type'    => 'string',
				'default' => '',
			),
			'store_postcode'           => array(
				'type'    => 'string',
				'default' => '',
			),
			'store_country'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'currency'                 => array(
				'type'    => 'string',
				'enum'    => array_keys( self::currencies() ),
				'default' => 'USD',
			),
			'weight_unit'              => array(
				'type'    => 'string',
				'enum'    => array( 'kg', 'g', 'lb', 'oz' ),
				'default' => 'kg',
			),
			'dimension_unit'           => array(
				'type'    => 'string',
				'enum'    => array( 'cm', 'm', 'mm', 'in', 'ft' ),
				'default' => 'cm',
			),
			'prices_include_tax'       => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'account_registration'     => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'guest_checkout'           => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'hold_unpaid_minutes'      => array(
				'type'    => 'integer',
				'default' => 60,
				'min'     => 10,
				'max'     => 1440,
			),
			// Bank transfer orders wait in On hold (keeping their stock) until the money arrives; 0 = until cancelled by hand.
			'hold_bank_transfer_days'  => array(
				'type'    => 'integer',
				'default' => 0,
				'min'     => 0,
				'max'     => 60,
			),
			// Marketing emails: a tick box at checkout and in My account (email add-ons use it).
			// Order limits (0 = none). Amounts are the items subtotal before discounts, shipping and tax,
			// in the store currency's minor units; products marked exempt don't count.
			'order_min_amount'         => array(
				'type'    => 'integer',
				'default' => 0,
				'min'     => 0,
			),
			'order_max_amount'         => array(
				'type'    => 'integer',
				'default' => 0,
				'min'     => 0,
			),
			'order_min_items'          => array(
				'type'    => 'integer',
				'default' => 0,
				'min'     => 0,
				'max'     => 9999,
			),
			'order_max_items'          => array(
				'type'    => 'integer',
				'default' => 0,
				'min'     => 0,
				'max'     => 9999,
			),
			'marketing_opt_in'         => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'marketing_opt_in_label'   => array(
				'type'    => 'string',
				'default' => '',
			),
			// Product reviews: who may write one, and which are published without checking.
			// Uninstall: delete every table, setting and download file when the plugin is deleted.
			'remove_data_on_uninstall' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			// Privacy: Tools → Erase Personal Data also removes personal data from finished orders.
			'privacy_erase_orders'     => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'reviews_enabled'          => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'reviews_who'              => array(
				'type'    => 'string',
				'default' => 'anyone',
				'enum'    => array( 'anyone', 'buyers' ),
			),
			'reviews_approval'         => array(
				'type'    => 'string',
				'default' => 'verified',
				'enum'    => array( 'manual', 'verified', 'auto' ),
			),
			// Product page: related products below the product (0 = none).
			'product_related_count'    => array(
				'type'    => 'integer',
				'default' => 4,
				'min'     => 0,
				'max'     => 12,
			),
			// Product page: share links (network keys from ProductPage::networks(); empty = none).
			'product_share'            => array(
				'type'    => 'list',
				'default' => array( 'facebook', 'x', 'pinterest', 'whatsapp', 'email', 'copy' ),
				'clean'   => array( \ZestCart\Frontend\ProductPage::class, 'clean_networks' ),
			),
			// Product page: how the share links look. Outline and plain follow the theme's colours;
			// brand fills each one with the network's own colour.
			'product_share_style'      => array(
				'type'    => 'string',
				'default' => 'outline',
				'enum'    => array( 'outline', 'brand', 'plain' ),
			),
			'product_share_shape'      => array(
				'type'    => 'string',
				'default' => 'circle',
				'enum'    => array( 'circle', 'square' ),
			),
			'product_share_size'       => array(
				'type'    => 'string',
				'default' => 'md',
				'enum'    => array( 'sm', 'md', 'lg' ),
			),
			'product_share_label'      => array(
				'type'    => 'boolean',
				'default' => true,
			),
			// Product page: tabs on every product, e.g. Shipping & returns: [{title, content, physical_only}].
			'product_tabs'             => array(
				'type'    => 'list',
				'default' => array(),
				'clean'   => array( \ZestCart\Frontend\ProductPage::class, 'clean_store_tabs' ),
			),
		);

		/**
		 * Filters the settings schema so extensions can declare their own settings.
		 *
		 * @param array $schema Setting declarations.
		 */
		return apply_filters( 'zestcart_settings_schema', $schema );
	}

	/**
	 * Supported currencies: code => [name, symbol, decimals].
	 *
	 * @return array<string, array{0: string, 1: string, 2: int}>
	 */
	public static function currencies(): array {
		return array(
			'USD' => array( 'US dollar', '$', 2 ),
			'EUR' => array( 'Euro', '€', 2 ),
			'GBP' => array( 'Pound sterling', '£', 2 ),
			'INR' => array( 'Indian rupee', '₹', 2 ),
			'AED' => array( 'UAE dirham', 'AED', 2 ),
			'SAR' => array( 'Saudi riyal', 'SAR', 2 ),
			'MYR' => array( 'Malaysian ringgit', 'RM', 2 ),
			'SGD' => array( 'Singapore dollar', 'S$', 2 ),
			'AUD' => array( 'Australian dollar', 'A$', 2 ),
			'CAD' => array( 'Canadian dollar', 'C$', 2 ),
			'JPY' => array( 'Japanese yen', '¥', 0 ),
			'CHF' => array( 'Swiss franc', 'CHF ', 2 ),
			'CNY' => array( 'Chinese yuan', 'CN¥', 2 ),
			'HKD' => array( 'Hong Kong dollar', 'HK$', 2 ),
			'NZD' => array( 'New Zealand dollar', 'NZ$', 2 ),
			'SEK' => array( 'Swedish krona', 'SEK ', 2 ),
			'NOK' => array( 'Norwegian krone', 'NOK ', 2 ),
			'DKK' => array( 'Danish krone', 'DKK ', 2 ),
			'PLN' => array( 'Polish złoty', 'PLN ', 2 ),
			'TRY' => array( 'Turkish lira', '₺', 2 ),
			'ZAR' => array( 'South African rand', 'R', 2 ),
			'BRL' => array( 'Brazilian real', 'R$', 2 ),
			'MXN' => array( 'Mexican peso', 'MX$', 2 ),
			'THB' => array( 'Thai baht', '฿', 2 ),
			'PHP' => array( 'Philippine peso', '₱', 2 ),
			'IDR' => array( 'Indonesian rupiah', 'Rp', 2 ),
			'KRW' => array( 'South Korean won', '₩', 0 ),
			'QAR' => array( 'Qatari riyal', 'QAR ', 2 ),
			'PKR' => array( 'Pakistani rupee', 'PKR ', 2 ),
			'BDT' => array( 'Bangladeshi taka', '৳', 2 ),
			'LKR' => array( 'Sri Lankan rupee', 'LKR ', 2 ),
			'NPR' => array( 'Nepalese rupee', 'NPR ', 2 ),
			'NGN' => array( 'Nigerian naira', '₦', 2 ),
			'KES' => array( 'Kenyan shilling', 'KSh ', 2 ),
			'EGP' => array( 'Egyptian pound', 'E£', 2 ),
			// Added for gateway add-ons that need them (Russian gateways: RUB only; GCC gateways; Paystack Ghana).
			'RUB' => array( 'Russian rouble', '₽', 2 ),
			'KWD' => array( 'Kuwaiti dinar', 'KWD ', 3 ),
			'BHD' => array( 'Bahraini dinar', 'BHD ', 3 ),
			'OMR' => array( 'Omani rial', 'OMR ', 3 ),
			'JOD' => array( 'Jordanian dinar', 'JOD ', 3 ),
			'GHS' => array( 'Ghanaian cedi', 'GH₵', 2 ),
		);
	}

	/**
	 * All settings with defaults filled in.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$saved  = get_option( self::OPTION, array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$values = array();
		foreach ( self::schema() as $key => $def ) {
			$values[ $key ] = array_key_exists( $key, $saved ) ? $saved[ $key ] : $def['default'];
		}
		return $values;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ) {
		$all = $this->all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Validates and saves a partial update.
	 *
	 * @param array<string, mixed> $changes Key => value.
	 * @return array<string, mixed>|\WP_Error Saved settings, or the validation errors.
	 */
	public function update( array $changes ) {
		$schema = self::schema();
		$errors = new \WP_Error();
		$clean  = array();

		foreach ( $changes as $key => $value ) {
			if ( ! isset( $schema[ $key ] ) ) {
				continue;
			}
			$result = $this->sanitize( $key, $value, $schema[ $key ] );
			if ( is_wp_error( $result ) ) {
				$errors->add( 'invalid_' . $key, $result->get_error_message(), array( 'field' => $key ) );
				continue;
			}
			$clean[ $key ] = $result;
		}

		if ( $errors->has_errors() ) {
			return $errors;
		}

		$merged = array_merge( $this->all(), $clean );
		update_option( self::OPTION, $merged, true );

		/**
		 * Fires after settings are saved.
		 *
		 * @param array $merged  All settings.
		 * @param array $changes Only the changed keys.
		 */
		do_action( 'zestcart_settings_updated', $merged, $clean );

		return $merged;
	}

	/**
	 * Sanitizes one value against its declaration.
	 *
	 * @param string               $key   Setting key.
	 * @param mixed                $value Raw value.
	 * @param array<string, mixed> $def   Declaration.
	 * @return mixed|\WP_Error
	 */
	private function sanitize( string $key, $value, array $def ) {
		switch ( $def['type'] ) {
			case 'integer':
				if ( ! is_numeric( $value ) || (int) $value != $value ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
					return new \WP_Error( 'invalid', __( 'Enter a whole number.', 'zestcart' ) );
				}
				$int = (int) $value;
				if ( ( isset( $def['min'] ) && $int < $def['min'] ) || ( isset( $def['max'] ) && $int > $def['max'] ) ) {
					/* translators: 1: minimum, 2: maximum. */
					return new \WP_Error( 'invalid', sprintf( __( 'Enter a number from %1$d to %2$d.', 'zestcart' ), $def['min'] ?? 0, $def['max'] ?? PHP_INT_MAX ) );
				}
				return $int;

			case 'textarea':
				return mb_substr( sanitize_textarea_field( (string) $value ), 0, 2000 );

			case 'boolean':
				return wp_validate_boolean( $value );

			case 'list':
				// A list of values, cleaned by the declaration's own callback.
				if ( null !== $value && ! is_array( $value ) ) {
					return new \WP_Error( 'invalid', __( 'Expected a list.', 'zestcart' ) );
				}
				return isset( $def['clean'] ) && is_callable( $def['clean'] ) ? (array) call_user_func( $def['clean'], (array) $value ) : array();

			case 'string':
				$value = sanitize_text_field( (string) $value );
				if ( isset( $def['format'] ) && 'email' === $def['format'] && '' !== $value && ! is_email( $value ) ) {
					return new \WP_Error( 'invalid', __( 'Enter a valid email address.', 'zestcart' ) );
				}
				if ( isset( $def['enum'] ) && ! in_array( $value, $def['enum'], true ) ) {
					return new \WP_Error( 'invalid', __( 'Choose one of the listed options.', 'zestcart' ) );
				}
				if ( 'store_name' === $key && '' === trim( $value ) ) {
					return new \WP_Error( 'invalid', __( 'Store name is required.', 'zestcart' ) );
				}
				return $value;
		}
		return new \WP_Error( 'invalid', __( 'Unsupported setting type.', 'zestcart' ) );
	}
}
