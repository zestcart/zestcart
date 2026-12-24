<?php
/**
 * First-run setup.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Admin;

use WP_Error;
use ZestCart\Catalog\ProductValidator;
use ZestCart\Plugin;
use ZestCart\Support\Address;
use ZestCart\Support\Countries;

defined( 'ABSPATH' ) || exit;

/**
 * The welcome screen ("Guide me" / "I'll set it up myself"), the six-step wizard, and
 * the dashboard checklist. Every step only writes ordinary settings, so anything
 * chosen here can be changed later in Settings, and skipping loses nothing.
 */
final class Onboarding {

	public const OPTION = 'zestcart_onboarding';

	public const STEPS = array( 'type', 'basics', 'payments', 'shipping', 'pages', 'product' );

	private const REDIRECT = 'zestcart_activation_redirect';

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
	}

	/**
	 * Called on activation: send the person who activated to the welcome screen once.
	 */
	public static function flag_redirect(): void {
		if ( self::is_cli() ) {
			return; // Nobody to send to a screen, and WP-CLI acts as an admin, so the next command would follow it and stop.
		}
		$state = self::state();
		if ( 'new' === $state['status'] ) {
			set_transient( self::REDIRECT, get_current_user_id(), 60 );
		}
	}

	/**
	 * Redirects to the welcome screen right after activation (not for bulk activations).
	 */
	public function maybe_redirect(): void {
		$user = (int) get_transient( self::REDIRECT );
		if ( ! $user || self::is_cli() || get_current_user_id() !== $user || wp_doing_ajax() || is_network_admin() ) {
			return;
		}
		delete_transient( self::REDIRECT );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only.
		if ( isset( $_GET['activate-multi'] ) || ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=zestcart-setup' ) );
		exit;
	}

	/**
	 * Whether this is a WP-CLI run.
	 */
	private static function is_cli(): bool {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/**
	 * Saved progress.
	 *
	 * @return array{status: string, step: string, done: array<int, string>, checklist_hidden: bool, no_tax: bool}
	 */
	public static function state(): array {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'status'           => in_array( $s['status'] ?? '', array( 'new', 'guided', 'skipped', 'done' ), true ) ? $s['status'] : 'new',
			'step'             => in_array( $s['step'] ?? '', self::STEPS, true ) ? $s['step'] : self::STEPS[0],
			'done'             => array_values( array_intersect( self::STEPS, (array) ( $s['done'] ?? array() ) ) ),
			'checklist_hidden' => ! empty( $s['checklist_hidden'] ),
			'no_tax'           => ! empty( $s['no_tax'] ),
		);
	}

	/**
	 * Merges and saves progress.
	 *
	 * @param array<string, mixed> $patch Changes.
	 * @return array<string, mixed>
	 */
	private static function save_state( array $patch ): array {
		$state = array_merge( self::state(), $patch );
		update_option( self::OPTION, $state, false );
		return self::state();
	}

	/**
	 * Good guesses for a new store, from WordPress's own settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function suggestions(): array {
		$settings = zestcart()->settings->all();
		$country  = (string) $settings['store_country'];
		if ( '' === $country ) {
			$locale  = (string) get_locale();
			$country = preg_match( '/_([A-Z]{2})$/', $locale, $m ) ? $m[1] : '';
			$zone    = (string) get_option( 'timezone_string' );
			$by_zone = array(
				'Asia/Kolkata'   => 'IN',
				'Asia/Calcutta'  => 'IN',
				'Asia/Dubai'     => 'AE',
				'Asia/Riyadh'    => 'SA',
				'Asia/Singapore' => 'SG',
				'Europe/London'  => 'GB',
			);
			$country = $by_zone[ $zone ] ?? $country;
		}
		$currency_by_country = array(
			'IN' => 'INR',
			'US' => 'USD',
			'GB' => 'GBP',
			'AE' => 'AED',
			'SA' => 'SAR',
			'MY' => 'MYR',
			'SG' => 'SGD',
			'AU' => 'AUD',
			'CA' => 'CAD',
			'JP' => 'JPY',
		);
		// A store that already chose a currency other than the default tells us more than the admin language does.
		$saved_currency = (string) zestcart()->settings->get( 'currency' );
		if ( '' === (string) $settings['store_country'] && false !== get_option( 'zestcart_settings' ) && 'USD' !== $saved_currency ) {
			$country = array_flip( $currency_by_country )[ $saved_currency ] ?? $country;
		}
		$eurozone = array( 'DE', 'FR', 'IT', 'ES', 'NL', 'BE', 'AT', 'IE', 'PT', 'FI', 'GR', 'LU', 'SK', 'SI', 'EE', 'LV', 'LT', 'CY', 'MT', 'HR' );
		$currency = zestcart()->settings->get( 'currency' );
		if ( false === get_option( 'zestcart_settings' ) || 'USD' === $currency ) {
			$currency = $currency_by_country[ $country ] ?? ( in_array( $country, $eurozone, true ) ? 'EUR' : $currency );
		}
		return array(
			'store_name'     => (string) $settings['store_name'],
			'store_email'    => (string) $settings['store_email'],
			'store_type'     => (string) $settings['store_type'],
			'store_address1' => (string) $settings['store_address1'],
			'store_city'     => (string) $settings['store_city'],
			'store_state'    => (string) $settings['store_state'],
			'store_postcode' => (string) $settings['store_postcode'],
			'store_country'  => $country,
			'currency'       => (string) $currency,
			'weight_unit'    => 'US' === $country ? 'lb' : (string) $settings['weight_unit'],
			'dimension_unit' => 'US' === $country ? 'in' : (string) $settings['dimension_unit'],
		);
	}

	/**
	 * Everything the welcome screen and wizard need.
	 *
	 * @return array<string, mixed>
	 */
	public function overview(): array {
		$gateways = array();
		foreach ( zestcart()->gateways->all() as $g ) {
			$gateways[] = array(
				'id'          => $g->id(),
				'title'       => $g->title(),
				'description' => $g->description(),
				'enabled'     => (bool) $g->option( 'enabled' ),
				'configured'  => $g->is_configured(),
				'needs_keys'  => in_array( $g->id(), array( 'stripe', 'paypal', 'razorpay' ), true ),
			);
		}
		$pages = array();
		foreach ( \ZestCart\Frontend\Pages::definitions() as $key => $def ) {
			$pages[] = array(
				'key'   => $key,
				'title' => $def['title'],
				'url'   => \ZestCart\Frontend\Pages::url( $key ),
				'ok'    => \ZestCart\Frontend\Pages::id( $key ) > 0,
			);
		}
		return array(
			'state'       => self::state(),
			'suggestions' => self::suggestions(),
			'gateways'    => $gateways,
			'pages'       => $pages,
			'has_zones'   => (bool) zestcart()->shipping->config()['zones'],
			'has_rates'   => (bool) zestcart()->tax->rows(),
			'checklist'   => self::checklist(),
			'shop_url'    => \ZestCart\Frontend\Pages::url( 'shop' ),
		);
	}

	/**
	 * Saves one step and moves on.
	 *
	 * @param string               $step  Step key, "start", "finish" or "checklist".
	 * @param array<string, mixed> $input Step data.
	 * @return array<string, mixed>|WP_Error New overview.
	 */
	public function save( string $step, array $input ) {
		$result = null;
		switch ( $step ) {
			case 'start':
				$mode = 'skipped' === ( $input['mode'] ?? '' ) ? 'skipped' : 'guided';
				self::save_state( array( 'status' => $mode ) );
				break;
			case 'type':
				$result = zestcart()->settings->update( array( 'store_type' => (string) ( $input['store_type'] ?? 'mixed' ) ) );
				break;
			case 'basics':
				$result = $this->save_basics( $input );
				break;
			case 'payments':
				$result = $this->save_payments( (array) ( $input['enabled'] ?? array() ) );
				break;
			case 'shipping':
				$result = $this->save_shipping( $input );
				break;
			case 'pages':
				\ZestCart\Frontend\Pages::ensure();
				break;
			case 'product':
				$result = $this->save_product( $input );
				break;
			case 'finish':
				self::save_state( array( 'status' => 'done' ) );
				break;
			case 'checklist':
				self::save_state( array( 'checklist_hidden' => ! empty( $input['hidden'] ) ) );
				break;
			default:
				return new WP_Error( 'zestcart_not_found', __( 'Unknown step.', 'zestcart' ), array( 'status' => 404 ) );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( in_array( $step, self::STEPS, true ) ) {
			$state = self::state();
			$done  = array_values( array_unique( array_merge( $state['done'], array( $step ) ) ) );
			$next  = self::STEPS[ min( count( self::STEPS ) - 1, (int) array_search( $step, self::STEPS, true ) + 1 ) ];
			self::save_state(
				array(
					'done'   => $done,
					'step'   => $next,
					'status' => 'done' === $state['status'] ? 'done' : 'guided',
				)
			);
		}
		return $this->overview();
	}

	/**
	 * Name, email, address, currency, units.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	private function save_basics( array $input ) {
		$errors  = array();
		$country = strtoupper( trim( (string) ( $input['store_country'] ?? '' ) ) );
		if ( ! isset( Countries::all()[ $country ] ) ) {
			$errors['store_country'] = __( 'Choose the country your business is in.', 'zestcart' );
		}
		if ( '' === trim( (string) ( $input['store_name'] ?? '' ) ) ) {
			$errors['store_name'] = __( 'Enter your store’s name.', 'zestcart' );
		}
		if ( ! is_email( (string) ( $input['store_email'] ?? '' ) ) ) {
			$errors['store_email'] = __( 'Enter a valid email address.', 'zestcart' );
		}
		if ( $errors ) {
			return self::invalid( $errors );
		}
		$changes = array(
			'store_name'     => sanitize_text_field( (string) $input['store_name'] ),
			'store_email'    => sanitize_email( (string) $input['store_email'] ),
			'store_address1' => sanitize_text_field( (string) ( $input['store_address1'] ?? '' ) ),
			'store_city'     => sanitize_text_field( (string) ( $input['store_city'] ?? '' ) ),
			'store_state'    => Address::state_code( $country, (string) ( $input['store_state'] ?? '' ) ),
			'store_postcode' => sanitize_text_field( (string) ( $input['store_postcode'] ?? '' ) ),
			'store_country'  => $country,
		);
		foreach ( array( 'currency', 'weight_unit', 'dimension_unit' ) as $k ) {
			if ( isset( $input[ $k ] ) ) {
				$changes[ $k ] = (string) $input[ $k ];
			}
		}
		$saved = zestcart()->settings->update( $changes );
		if ( is_wp_error( $saved ) ) {
			$fields = array();
			foreach ( $saved->get_error_codes() as $code ) {
				$fields[ (string) ( $saved->get_error_data( $code )['field'] ?? $code ) ] = $saved->get_error_message( $code );
			}
			return self::invalid( $fields );
		}
		return $saved;
	}

	/**
	 * Switches payment methods on or off. Keys for card payments are added later in Settings → Payments.
	 *
	 * @param array<int, mixed> $enabled Gateway IDs to switch on.
	 * @return true|WP_Error
	 */
	private function save_payments( array $enabled ) {
		$enabled = array_map( 'strval', $enabled );
		if ( ! $enabled ) {
			return self::invalid( array( 'enabled' => __( 'Choose at least one way to get paid. You can change it any time.', 'zestcart' ) ) );
		}
		foreach ( zestcart()->gateways->all() as $g ) {
			$on = in_array( $g->id(), $enabled, true );
			if ( $on !== (bool) $g->option( 'enabled' ) ) {
				// Store just the switch; the gateway's own key checks run when keys are entered in Settings → Payments.
				$values            = get_option( $g->option_name(), array() );
				$values            = is_array( $values ) ? $values : array();
				$values['enabled'] = $on;
				update_option( $g->option_name(), $values, false );
				$g->reset_options();
			}
		}
		return true;
	}

	/**
	 * A delivery zone for the store's country and, optionally, tax.
	 *
	 * @param array<string, mixed> $input flat_cost, free_over, prices_include_tax, tax{mode: gst|single|none, rate, name}.
	 * @return true|WP_Error
	 */
	private function save_shipping( array $input ) {
		$settings = zestcart()->settings->all();
		$country  = (string) $settings['store_country'];
		if ( '' === $country ) {
			return self::invalid( array( 'store_country' => __( 'Set your country in the Basics step first.', 'zestcart' ) ) );
		}

		$ships = 'digital' !== $settings['store_type'] && 'services' !== $settings['store_type'];
		if ( $ships && ! empty( $input['add_zone'] ) && ! zestcart()->shipping->config()['zones'] ) {
			$methods = array(
				array(
					'type'     => 'flat_rate',
					'title'    => __( 'Standard delivery', 'zestcart' ),
					'enabled'  => true,
					'settings' => array( 'cost' => max( 0, (int) ( $input['flat_cost'] ?? 0 ) ) ),
				),
			);
			if ( ! empty( $input['free_over'] ) ) {
				$methods[] = array(
					'type'     => 'free_shipping',
					'title'    => __( 'Free delivery', 'zestcart' ),
					'enabled'  => true,
					'settings' => array( 'min_amount' => (int) $input['free_over'] ),
				);
			}
			$config = zestcart()->shipping->config();
			$saved  = zestcart()->shipping->save(
				array(
					'zones' => array(
						array(
							'name'      => Countries::all()[ $country ] ?? $country,
							'countries' => array( $country ),
							'methods'   => $methods,
						),
					),
					'other' => $config['other'],
				)
			);
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		zestcart()->settings->update( array( 'prices_include_tax' => ! empty( $input['prices_include_tax'] ) ) );

		$tax = (array) ( $input['tax'] ?? array() );
		self::set_no_tax( 'none' === ( $tax['mode'] ?? '' ) );
		if ( ! zestcart()->tax->rows() ) {
			$rows = array();
			if ( 'gst' === ( $tax['mode'] ?? '' ) && 'IN' === $country && '' !== $settings['store_state'] ) {
				$base = array(
					'postcode'            => '',
					'tax_class'           => 'standard',
					'compound'            => false,
					'applies_to_shipping' => true,
				);
				$rows = array(
					$base + array(
						'country'  => 'IN',
						'state'    => $settings['store_state'],
						'rate'     => 9,
						'name'     => 'CGST',
						'priority' => 1,
					),
					$base + array(
						'country'  => 'IN',
						'state'    => $settings['store_state'],
						'rate'     => 9,
						'name'     => 'SGST',
						'priority' => 2,
					),
					$base + array(
						'country'  => 'IN',
						'state'    => '',
						'rate'     => 18,
						'name'     => 'IGST',
						'priority' => 1,
					),
				);
			} elseif ( 'single' === ( $tax['mode'] ?? '' ) ) {
				$rate = $tax['rate'] ?? '';
				if ( ! is_numeric( $rate ) || (float) $rate <= 0 || (float) $rate > 100 ) {
					return self::invalid( array( 'tax.rate' => __( 'Enter a percentage from 0.01 to 100.', 'zestcart' ) ) );
				}
				$rows = array(
					array(
						'country'             => $country,
						'state'               => '',
						'postcode'            => '',
						'rate'                => (float) $rate,
						'name'                => '' !== trim( (string) ( $tax['name'] ?? '' ) ) ? sanitize_text_field( (string) $tax['name'] ) : __( 'Tax', 'zestcart' ),
						'tax_class'           => 'standard',
						'priority'            => 1,
						'compound'            => false,
						'applies_to_shipping' => true,
					),
				);
			}
			if ( $rows ) {
				$saved = zestcart()->tax->save( $rows );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
			}
		}
		return true;
	}

	/**
	 * First product: a short form, or sample products.
	 *
	 * @param array<string, mixed> $input mode: create|sample|skip, name, price, type, image_id.
	 * @return true|WP_Error
	 */
	private function save_product( array $input ) {
		$mode = (string) ( $input['mode'] ?? 'skip' );
		if ( 'skip' === $mode ) {
			return true;
		}
		$store_type = (string) zestcart()->settings->get( 'store_type' );
		$items      = array();
		if ( 'sample' === $mode ) {
			$digital = in_array( $store_type, array( 'digital', 'services' ), true );
			$items   = $digital
				? array(
					array( 'Sample eBook', 49900, 'A sample digital product. Edit or delete it any time.' ),
					array( 'Sample course', 199900, 'A sample digital product. Edit or delete it any time.' ),
					array( 'Sample consultation', 99900, 'A sample service. Edit or delete it any time.' ),
				)
				: array(
					array( 'Sample T-shirt', 79900, 'A sample product. Edit or delete it any time.' ),
					array( 'Sample mug', 49900, 'A sample product. Edit or delete it any time.' ),
					array( 'Sample tote bag', 59900, 'A sample product. Edit or delete it any time.' ),
				);
			$items   = array_map(
				static fn( $i ) => array(
					'type'              => $digital ? 'digital' : 'simple',
					'status'            => 'active',
					'name'              => $i[0],
					'price'             => $i[1],
					'short_description' => $i[2],
				),
				$items
			);
		} else {
			$items[] = array(
				'type'     => in_array( (string) ( $input['type'] ?? '' ), array( 'simple', 'digital' ), true ) ? (string) $input['type'] : ( in_array( $store_type, array( 'digital', 'services' ), true ) ? 'digital' : 'simple' ),
				'status'   => 'active',
				'name'     => (string) ( $input['name'] ?? '' ),
				'price'    => $input['price'] ?? null,
				'image_id' => $input['image_id'] ?? null,
			);
		}
		$validator = new ProductValidator();
		foreach ( $items as $raw ) {
			$clean = $validator->validate( $raw );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$id = zestcart()->products->save( $clean );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
		}
		return true;
	}

	/**
	 * Dashboard checklist: each item ticks itself off from real settings.
	 *
	 * @return array<int, array{key: string, title: string, desc: string, done: bool, url: string}>
	 */
	public static function checklist(): array {
		global $wpdb;
		$settings = zestcart()->settings->all();
		$admin    = static fn( string $page, string $extra = '' ) => admin_url( 'admin.php?page=' . $page . $extra );
		$ships    = ! in_array( $settings['store_type'], array( 'digital', 'services' ), true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$products = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zestcart_products WHERE status = 'active'" );
		$orders   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}zestcart_orders" );
		// phpcs:enable
		$items = array(
			array(
				'key'   => 'details',
				'title' => __( 'Add your store details', 'zestcart' ),
				'desc'  => __( 'Name, email, address and currency. Used on receipts, emails and for tax.', 'zestcart' ),
				'done'  => '' !== (string) $settings['store_country'],
				'url'   => $admin( 'zestcart-settings' ),
			),
			array(
				'key'   => 'product',
				'title' => __( 'Add a product', 'zestcart' ),
				'desc'  => __( 'Something to sell: physical, digital or with options like size.', 'zestcart' ),
				'done'  => $products > 0,
				'url'   => $admin( 'zestcart-products', '&view=new' ),
			),
			array(
				'key'   => 'payments',
				'title' => __( 'Choose how customers pay', 'zestcart' ),
				'desc'  => __( 'Cash on delivery, bank transfer, cards, UPI, PayPal.', 'zestcart' ),
				'done'  => count( zestcart()->gateways->enabled() ) > 0,
				'url'   => $admin( 'zestcart-settings', '&tab=payments' ),
			),
		);
		if ( $ships ) {
			$items[] = array(
				'key'   => 'shipping',
				'title' => __( 'Set delivery charges', 'zestcart' ),
				'desc'  => __( 'Where you deliver and what it costs.', 'zestcart' ),
				'done'  => (bool) zestcart()->shipping->config()['zones'],
				'url'   => $admin( 'zestcart-settings', '&tab=shipping' ),
			);
		}
		$items[] = array(
			'key'   => 'tax',
			'title' => __( 'Set up tax', 'zestcart' ),
			'desc'  => __( 'Add your tax rates, or skip if you don’t charge tax.', 'zestcart' ),
			'done'  => (bool) zestcart()->tax->rows() || self::state()['no_tax'],
			'url'   => $admin( 'zestcart-settings', '&tab=tax' ),
		);
		$items[] = array(
			'key'   => 'order',
			'title' => __( 'Place a test order', 'zestcart' ),
			'desc'  => __( 'Buy something from your own shop to see what customers see.', 'zestcart' ),
			'done'  => $orders > 0,
			'url'   => \ZestCart\Frontend\Pages::url( 'shop' ),
		);
		return $items;
	}

	/**
	 * Marks "no tax" so the tax item ticks off without rates.
	 *
	 * @param bool $no_tax Doesn't charge tax.
	 */
	public static function set_no_tax( bool $no_tax ): void {
		self::save_state( array( 'no_tax' => $no_tax ) );
	}

	/**
	 * 422 with field errors.
	 *
	 * @param array<string, string> $fields Errors.
	 */
	private static function invalid( array $fields ): WP_Error {
		return new WP_Error(
			'zestcart_invalid_setup',
			__( 'Please check the highlighted fields.', 'zestcart' ),
			array(
				'status' => 422,
				'fields' => $fields,
			)
		);
	}
}
