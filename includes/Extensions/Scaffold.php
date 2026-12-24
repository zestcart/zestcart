<?php
/**
 * Starter files for a new add-on (used by `wp zestcart make …`).
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Extensions;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a working add-on in memory: the plugin header, zestcart.json, a bootstrap and,
 * depending on the kind, a gateway or shipping class, an admin screen and a panel.
 * Every file is ready to run and full of pointers to the docs, so a developer starts
 * from something that already appears in ZestCart.
 */
final class Scaffold {

	public const KINDS = array( 'extension', 'gateway', 'shipping' );

	/**
	 * Files for a new add-on, path => contents.
	 *
	 * @param string               $kind extension, gateway or shipping.
	 * @param string               $slug a-z, 0-9, dashes.
	 * @param array<string, mixed> $opts name, screen (section), panel (slot), author.
	 * @return array<string, string>|WP_Error
	 */
	public static function files( string $kind, string $slug, array $opts = array() ) {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return new WP_Error( 'zestcart_scaffold', sprintf( 'Unknown kind "%s": use extension, gateway or shipping.', $kind ) );
		}
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', $slug ) ) {
			return new WP_Error( 'zestcart_scaffold', 'The slug must be 3–40 lowercase letters, numbers or dashes, e.g. "bulk-import".' );
		}
		$screen = (string) ( $opts['screen'] ?? '' );
		if ( '' !== $screen && ! in_array( $screen, Extensions::SECTIONS, true ) ) {
			return new WP_Error( 'zestcart_scaffold', 'The screen section must be one of: ' . implode( ', ', Extensions::SECTIONS ) . '.' );
		}
		$panel = (string) ( $opts['panel'] ?? '' );
		if ( '' !== $panel && ! in_array( $panel, Panels::SLOTS, true ) ) {
			return new WP_Error( 'zestcart_scaffold', 'The panel slot must be one of: ' . implode( ', ', Panels::SLOTS ) . '.' );
		}

		$name   = trim( (string) ( $opts['name'] ?? '' ) );
		$name   = '' !== $name ? $name : ucwords( str_replace( '-', ' ', $slug ) );
		$class  = 'ZC_' . str_replace( ' ', '_', ucwords( str_replace( '-', ' ', $slug ) ) );
		$prefix = str_replace( '-', '_', $slug );
		$author = trim( (string) ( $opts['author'] ?? '' ) );
		$vars   = array(
			'{{slug}}'   => $slug,
			'{{name}}'   => $name,
			'{{Class}}'  => $class,
			'{{prefix}}' => $prefix,
			'{{author}}' => '' !== $author ? $author : 'Your name',
			'{{zc}}'     => preg_replace( '/^(\d+\.\d+).*/', '$1', ZESTCART_VERSION ),
		);

		$permissions = array( 'settings' );
		$bootstrap   = array();
		$files       = array();

		if ( 'gateway' === $kind ) {
			$permissions[]                  = 'payments';
			$bootstrap[]                    = self::GATEWAY_BOOT;
			$files['src/class-gateway.php'] = self::GATEWAY_CLASS;
		} elseif ( 'shipping' === $kind ) {
			$permissions[]                 = 'shipping';
			$bootstrap[]                   = self::SHIPPING_BOOT;
			$files['src/class-method.php'] = self::SHIPPING_CLASS;
		} else {
			$bootstrap[] = self::HOOK_EXAMPLE;
		}
		if ( '' !== $panel ) {
			$bootstrap[] = str_replace( '{{slot}}', $panel, self::PANEL_EXAMPLE );
			$permissions = array_merge( $permissions, 'order.sidebar' === $panel ? array( 'orders:read' ) : ( 'product.sidebar' === $panel ? array( 'products:read' ) : array() ) );
		}

		$manifest = array(
			'manifest'    => 1,
			'slug'        => $slug,
			'name'        => $name,
			'version'     => '0.1.0',
			'description' => 'gateway' === $kind ? 'Take payments with …' : ( 'shipping' === $kind ? 'Delivery rates from …' : 'What it does, in one line.' ),
			'author'      => $vars['{{author}}'],
			'requires'    => array(
				'zestcart' => $vars['{{zc}}'],
				'php'      => '8.1',
				'wp'       => '6.7',
			),
			'bootstrap'   => 'src/bootstrap.php',
			'permissions' => array_values( array_unique( $permissions ) ),
			'settings'    => 'extension' === $kind ? array(
				array(
					'key'     => 'enabled',
					'type'    => 'toggle',
					'label'   => 'Turn on ' . $name,
					'default' => true,
				),
			) : array(),
		);
		if ( '' !== $screen ) {
			$manifest['admin']        = array(
				'script'  => 'admin/screen.js',
				'screens' => array(
					array(
						'id'      => 'main',
						'section' => $screen,
						'title'   => $name,
						'icon'    => 'box',
					),
				),
			);
			$files['admin/screen.js'] = self::SCREEN_JS;
		}
		if ( ! $manifest['settings'] ) {
			unset( $manifest['settings'] );
		}

		$files[ $slug . '.php' ]    = self::PLUGIN_FILE;
		$files['zestcart.json']     = (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		$files['src/bootstrap.php'] = self::BOOT_HEAD . implode( "\n", $bootstrap );
		$files['README.md']         = self::README;
		ksort( $files );
		return array_map( static fn( string $c ): string => strtr( $c, $vars ), $files );
	}

	/**
	 * Keeps a scaffold folder in uploads from being browsed or run from the web: an .htaccess deny
	 * rule for Apache and an empty index for servers that ignore it. Code made there runs only once
	 * it's copied into the plugins folder.
	 *
	 * @param string $dir Folder.
	 */
	public static function guard( string $dir ): void {
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI scaffolding.
		}
		if ( ! file_exists( $dir . '/index.html' ) ) {
			file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI scaffolding.
		}
	}

	/**
	 * Writes the files into a new folder (never over an existing one).
	 *
	 * @param string                $dir   Target folder (must not exist).
	 * @param array<string, string> $files Path => contents.
	 * @return true|WP_Error
	 */
	public static function write( string $dir, array $files ) {
		if ( file_exists( $dir ) ) {
			return new WP_Error( 'zestcart_scaffold', sprintf( '%s already exists. Choose another slug or remove it first.', $dir ) );
		}
		foreach ( $files as $path => $contents ) {
			$target = $dir . '/' . $path;
			if ( ! wp_mkdir_p( dirname( $target ) ) || false === file_put_contents( $target, $contents ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI scaffolding.
				return new WP_Error( 'zestcart_scaffold', sprintf( 'Couldn’t write %s.', $target ) );
			}
		}
		return true;
	}

	private const PLUGIN_FILE = <<<'PHP'
<?php
/**
 * Plugin Name:      {{name}}
 * Description:      What it does, in one line.
 * Version:          0.1.0
 * Requires PHP:     8.1
 * Requires Plugins: zestcart
 * Author:           {{author}}
 * License:          GPL-2.0-or-later
 * Text Domain:      {{slug}}
 *
 * Keep this file to the header: ZestCart loads src/bootstrap.php (see zestcart.json)
 * only when the store meets the requirements.
 *
 * @package {{Class}}
 */

defined( 'ABSPATH' ) || exit;

PHP;

	private const BOOT_HEAD = <<<'PHP'
<?php
/**
 * {{name}}: loaded by ZestCart on `init` once its services exist.
 * $extension holds this add-on's manifest. Docs: ZestCart's docs/extensions.md and docs/hooks.md.
 *
 * @package {{Class}}
 */

defined( 'ABSPATH' ) || exit;

PHP;

	private const HOOK_EXAMPLE = <<<'PHP'
// Hooks change ZestCart without touching its code. This one adds a checkout rule;
// see docs/hooks.md for every action and filter.
add_filter(
	'zestcart_checkout_errors',
	static function ( array $errors, array $input, array $lines ): array {
		if ( ! zestcart()->extensions->setting( '{{slug}}', 'enabled' ) ) {
			return $errors;
		}
		// To refuse checkout, add a message keyed by the field it's about.
		return $errors;
	},
	10,
	3
);

PHP;

	private const PANEL_EXAMPLE = <<<'PHP'
// A panel on a ZestCart screen ({{slot}}). Return null to show nothing.
// Rows, a badge and buttons are drawn by ZestCart; see "Slots" in docs/extensions.md.
zestcart()->panels->add(
	'{{slot}}',
	'{{slug}}',
	static function ( ...$context ): ?array {
		return array(
			'title' => __( '{{name}}', '{{slug}}' ),
			'rows'  => array(
				array(
					'label' => __( 'Status', '{{slug}}' ),
					'value' => __( 'All good', '{{slug}}' ),
				),
			),
		);
	}
);

PHP;

	private const GATEWAY_BOOT = <<<'PHP'
require_once plugin_dir_path( __FILE__ ) . 'class-gateway.php';

// ZestCart draws the settings (Settings → Payments), routes the webhook to
// /wp-json/zestcart/v1/webhooks/{{prefix}} and calls the gateway at checkout.
add_filter(
	'zestcart_payment_gateways',
	static function ( array $gateways ): array {
		$gateways[] = new {{Class}}_Gateway();
		return $gateways;
	}
);

PHP;

	private const GATEWAY_CLASS = <<<'PHP'
<?php
/**
 * {{name}} payment gateway. Contract: ZestCart's docs/payment-gateways.md.
 * A complete working example: ZestCart's examples/example-gateway.
 *
 * @package {{Class}}
 */

declare( strict_types = 1 );

use ZestCart\Payments\Gateway;

defined( 'ABSPATH' ) || exit;

/**
 * Takes payment through {{name}}.
 */
final class {{Class}}_Gateway extends Gateway {

	/**
	 * Stored on every order paid this way. Never change it after launch.
	 */
	public function id(): string {
		return '{{prefix}}';
	}

	/**
	 * Name at checkout (the store owner can rename it).
	 */
	protected function default_title(): string {
		return __( '{{name}}', '{{slug}}' );
	}

	/**
	 * Line under the option at checkout.
	 */
	public function description(): string {
		return __( 'Pay securely with {{name}}.', '{{slug}}' );
	}

	/**
	 * Settings, drawn by ZestCart. Types: text, password, select, toggle, money.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'api_key' => array(
				'type'     => 'password',
				'label'    => __( 'API key', '{{slug}}' ),
				'help'     => __( 'From your {{name}} dashboard.', '{{slug}}' ),
				'required' => true,
			),
		);
	}

	/**
	 * Extras: 'refunds', 'webhooks', 'subscriptions'.
	 *
	 * @return array<int, string>
	 */
	public function supports(): array {
		return array( 'refunds', 'webhooks' );
	}

	/**
	 * Takes payment for an order. Return one of:
	 *   paid now:        [ 'status' => 'processing', 'reference' => 'provider-payment-id', 'note' => … ]
	 *   hosted page:     [ 'status' => 'pending', 'redirect' => $url, 'note' => … ] (return to $this->return_url( $order ))
	 *   declined:        [ 'status' => 'failed', 'note' => …, 'message' => 'for the shopper' ]
	 *
	 * @param array<string, mixed> $order Order (total in minor units, currency, items, billing…).
	 * @return array<string, string>
	 */
	public function process( array $order ): array {
		// TODO: call {{name}}'s API with $this->option( 'api_key' ).
		return array(
			'status'  => 'failed',
			'note'    => '{{name}} is not connected yet.',
			'message' => __( 'This payment method isn’t ready yet. Please choose another.', '{{slug}}' ),
		);
	}

	/**
	 * Refunds through {{name}}. Return true, or WP_Error with a message for the store owner.
	 *
	 * @param array<string, mixed> $order  Order (payment_reference holds your payment ID).
	 * @param int                  $amount Minor units.
	 * @param string               $reason Owner's reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) {
		// TODO: call {{name}}'s refund API.
		return new WP_Error( '{{prefix}}_refund', __( 'Refunds aren’t connected yet.', '{{slug}}' ) );
	}

	/**
	 * POST /wp-json/zestcart/v1/webhooks/{{prefix}}. Verify the signature first, then
	 * zestcart()->orders->payment_complete( $order_id, $reference ).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		// TODO: verify $request->get_header( '…' ) against the raw body.
		return new WP_Error( '{{prefix}}_webhook', 'Not set up yet.', array( 'status' => 400 ) );
	}
}

PHP;

	private const SHIPPING_BOOT = <<<'PHP'
require_once plugin_dir_path( __FILE__ ) . 'class-method.php';

// Store owners add it to zones in Settings → Shipping.
add_filter(
	'zestcart_shipping_method_types',
	static function ( array $types ): array {
		$types[] = new {{Class}}_Method();
		return $types;
	}
);

PHP;

	private const SHIPPING_CLASS = <<<'PHP'
<?php
/**
 * {{name}} delivery method. A complete example: ZestCart's examples/weight-rate.
 *
 * @package {{Class}}
 */

declare( strict_types = 1 );

use ZestCart\Shipping\MethodType;

defined( 'ABSPATH' ) || exit;

/**
 * Prices delivery for a package.
 */
final class {{Class}}_Method extends MethodType {

	/**
	 * Stored on each method the owner adds. Never change it after launch.
	 */
	public function id(): string {
		return '{{prefix}}';
	}

	/**
	 * Name in Settings → Shipping.
	 */
	public function title(): string {
		return __( '{{name}}', '{{slug}}' );
	}

	/**
	 * One line shown when adding a method.
	 */
	public function description(): string {
		return __( 'Delivery rates from {{name}}.', '{{slug}}' );
	}

	/**
	 * Settings for each method of this type. `money` is in minor units.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'cost' => array(
				'type'     => 'money',
				'label'    => __( 'Cost', '{{slug}}' ),
				'required' => true,
			),
		);
	}

	/**
	 * Price for this package, or null when this method doesn't apply.
	 *
	 * @param array<string, mixed> $settings This method's settings.
	 * @param array<string, mixed> $package  { lines, subtotal (store currency), currency, quantity, weight, destination }.
	 * @return array{cost: int}|null
	 */
	public function rate( array $settings, array $package ): ?array {
		// TODO: ask {{name}}'s API for a live rate using $package['destination'] and $package['weight'].
		return array( 'cost' => (int) ( $settings['cost'] ?? 0 ) );
	}
}

PHP;

	private const SCREEN_JS = <<<'JS'
/**
 * {{name}}: an admin screen inside ZestCart. Plain JavaScript (no build step needed);
 * use @wordpress/scripts and JSX if you prefer. Everything comes from window.zestcart,
 * the same UI kit ZestCart's own screens use. See "Screens of your own" in docs/extensions.md.
 */
( function () {
	const { element, ui, screens } = window.zestcart;
	const { createElement: h } = element;
	const { PageHeader, Card, EmptyState } = ui;

	function Screen() {
		return h(
			'div',
			null,
			h( PageHeader, { title: '{{name}}', description: 'What this screen is for.' } ),
			h( Card, null, h( EmptyState, { icon: 'sparkles', title: 'Nothing here yet' }, 'Build your screen with zestcart.ui components.' ) )
		);
	}

	screens.register( '{{slug}}/main', Screen );
}() );

JS;

	private const README = <<<'MD'
# {{name}}

A ZestCart add-on.

- `{{slug}}.php`: the WordPress plugin header only.
- `zestcart.json`: what ZestCart needs to know (requirements, permissions, settings, screens).
- `src/bootstrap.php`: your code. ZestCart loads it on `init` when the store can run it.

Check it with `wp zestcart extension check {{slug}}`. Docs: ZestCart's `docs/extensions.md`, `docs/hooks.md`, `docs/payment-gateways.md`, `docs/shipping-methods.md`.

MD;
}
