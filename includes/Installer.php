<?php
/**
 * Activation logic.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart;

use ZestCart\Database\Migrator;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin activation.
 */
final class Installer {

	/**
	 * ZestCart's role names in the site's language. Roles are saved in English, as WordPress's own
	 * are, and WordPress shows every role name through translate_user_role(), which only knows its
	 * own. This answers for ours.
	 *
	 * @param string $translation Translation so far.
	 * @param string $text        Role name as saved.
	 * @param string $context     Context.
	 */
	public static function translate_role( $translation, $text, $context ): string {
		if ( 'User role' !== $context ) {
			return (string) $translation;
		}
		switch ( $text ) {
			case 'Shop manager':
				return __( 'Shop manager', 'zestcart' );
			case 'Shop staff':
				return __( 'Shop staff', 'zestcart' );
			case 'Customer':
				return __( 'Customer', 'zestcart' );
		}
		return (string) $translation;
	}

	/**
	 * Store roles: administrators run everything; Shop manager runs the store (not the rest of
	 * WordPress); Shop staff handles orders only. Safe to call again.
	 */
	public static function add_roles(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( Plugin::CAPABILITY );
			$admin->add_cap( Plugin::ORDERS_CAPABILITY );
		}
		if ( ! get_role( 'zestcart_shop_manager' ) ) {
			add_role(
				'zestcart_shop_manager',
				'Shop manager',
				array(
					'read'                    => true,
					'upload_files'            => true,
					Plugin::CAPABILITY        => true,
					Plugin::ORDERS_CAPABILITY => true,
				)
			);
		}
		if ( ! get_role( 'zestcart_shop_staff' ) ) {
			add_role(
				'zestcart_shop_staff',
				'Shop staff',
				array(
					'read'                    => true,
					Plugin::ORDERS_CAPABILITY => true,
				)
			);
		}
	}

	/**
	 * Creates tables, grants capabilities and marks the store as new.
	 *
	 * Prints nothing and contacts no other server. If the server can't run ZestCart, activation
	 * stops with the reason (Requirements). If the tables can't be created, the plugin still
	 * activates and administrators see the reason with a Try again button (Migrator::notice()).
	 */
	public static function activate(): void {
		Requirements::check_on_activation();
		// URLs that don't take over another plugin's (WooCommerce's /product/ …), nor, on a first
		// install, a page's. Existing stores keep their addresses unless another plugin uses them.
		\ZestCart\Frontend\Storefront::choose_bases( false === get_option( 'zestcart_installed_at' ) );
		Migrator::migrate();
		\ZestCart\Frontend\Pages::ensure();
		update_option( 'zestcart_flush_rewrite', 1, true );

		self::add_roles();

		// First activation only.
		add_option( 'zestcart_installed_at', gmdate( 'Y-m-d H:i:s' ), '', false );
		\ZestCart\Admin\Onboarding::flag_redirect();
	}
}
