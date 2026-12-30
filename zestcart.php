<?php
/**
 * Plugin Name:       ZestCart – Ecommerce Store & Checkout
 * Plugin URI:        https://zestcart.io
 * Description:       Fast, clean e-commerce for WordPress. Custom tables, zero storefront bloat, and the essentials built in.
 * Version:           0.1.23
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Author:            ZestCart
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zestcart
 * Domain Path:       /languages
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

define( 'ZESTCART_VERSION', '0.1.23' );
define( 'ZESTCART_FILE', __FILE__ );
define( 'ZESTCART_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZESTCART_URL', plugin_dir_url( __FILE__ ) );

/*
 * PSR-4 autoloader for the ZestCart\ namespace → includes/.
 * Kept here so the plugin runs without `composer install` on production sites.
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'ZestCart\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = ZESTCART_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( \ZestCart\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \ZestCart\Orders\UnpaidOrders::class, 'unschedule' ) );
register_deactivation_hook( __FILE__, array( \ZestCart\Cart\AbandonedCarts::class, 'unschedule' ) );
register_deactivation_hook( __FILE__, array( \ZestCart\Support\Currencies::class, 'unschedule' ) );
register_deactivation_hook( __FILE__, array( \ZestCart\Subscriptions\Subscriptions::class, 'unschedule' ) );
// The Add-on Manager's daily check, if it was on (ZestCart 0.1.1 and earlier scheduled it too).
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( 'zestcart_market_check' );
	}
);
register_deactivation_hook( __FILE__, array( \ZestCart\Webhooks\Webhooks::class, 'unschedule' ) );

// The store only loads when the server can run it; otherwise administrators see why.
add_action(
	'plugins_loaded',
	static function (): void {
		if ( \ZestCart\Requirements::problems() ) {
			add_action( 'admin_notices', array( \ZestCart\Requirements::class, 'notice' ) );
			return;
		}
		\ZestCart\Plugin::boot();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\ZestCart\Cli\Commands::register();
		}
	}
);

/**
 * Global accessor for the plugin instance.
 */
function zestcart(): \ZestCart\Plugin {
	return \ZestCart\Plugin::instance();
}
