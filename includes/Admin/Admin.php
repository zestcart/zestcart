<?php
/**
 * Admin shell.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Admin;

use ZestCart\Plugin;
use ZestCart\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the ZestCart menu and mounts the React admin app.
 *
 * The menu is fixed at five items (principle: "One menu, five items").
 * Extensions add screens *inside* these sections, never new top-level menus.
 */
final class Admin {

	/**
	 * Top-level slug; the Dashboard uses it.
	 */
	public const SLUG = 'zestcart';

	/**
	 * Screens: key => [menu title, page slug].
	 *
	 * @return array<string, array{title: string, slug: string, menu: bool}>
	 */
	public static function screens(): array {
		return array(
			'dashboard' => array(
				'title' => __( 'Dashboard', 'zestcart' ),
				'slug'  => self::SLUG,
				'menu'  => true,
			),
			'orders'    => array(
				'title' => __( 'Orders', 'zestcart' ),
				'slug'  => 'zestcart-orders',
				'menu'  => true,
			),
			'products'  => array(
				'title' => __( 'Products', 'zestcart' ),
				'slug'  => 'zestcart-products',
				'menu'  => true,
			),
			'customers' => array(
				'title' => __( 'Customers', 'zestcart' ),
				'slug'  => 'zestcart-customers',
				'menu'  => true,
			),
			'settings'  => array(
				'title' => __( 'Settings', 'zestcart' ),
				'slug'  => 'zestcart-settings',
				'menu'  => true,
			),
			// Our own add-ons and themes (catalog from zestcart.io).
			'plugins'   => array(
				'title' => __( 'Plugins', 'zestcart' ),
				'slug'  => 'zestcart-plugins',
				'menu'  => true,
			),
			'themes'    => array(
				'title' => __( 'Themes', 'zestcart' ),
				'slug'  => 'zestcart-themes',
				'menu'  => true,
			),
			// Hidden: the welcome screen and setup wizard.
			'setup'     => array(
				'title' => __( 'Set up your store', 'zestcart' ),
				'slug'  => 'zestcart-setup',
				'menu'  => false,
			),
			// Hidden: reachable from the command palette. Used to review the UI kit.
			'ui-kit'    => array(
				'title' => __( 'UI kit', 'zestcart' ),
				'slug'  => 'zestcart-ui-kit',
				'menu'  => false,
			),
		);
	}

	/**
	 * Hooks.
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'current_screen', array( $this, 'quiet_screen' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ) );
	}

	/**
	 * Shop staff only handle orders: the ZestCart menu (the dashboard) takes them to Orders.
	 */
	public function staff_to_orders(): void {
		if ( self::current_screen_key() && 'orders' !== self::current_screen_key() && ! current_user_can( Plugin::CAPABILITY ) && Plugin::can_handle_orders() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::screens()['orders']['slug'] ) );
			exit;
		}
	}

	/**
	 * Keeps the ZestCart menu open on hidden screens.
	 *
	 * @param string $parent_file Parent menu slug.
	 */
	public function parent_file( string $parent_file ): string {
		return self::is_hidden_screen() ? self::SLUG : $parent_file;
	}

	/**
	 * Highlights Settings as the home of hidden screens.
	 *
	 * @param string|null $submenu_file Current submenu slug.
	 */
	public function submenu_file( ?string $submenu_file ): ?string {
		if ( ! self::is_hidden_screen() ) {
			return $submenu_file;
		}
		return 'setup' === self::current_screen_key() ? self::SLUG : self::screens()['settings']['slug'];
	}

	/**
	 * Whether the current page is a ZestCart screen without its own menu entry.
	 */
	private static function is_hidden_screen(): bool {
		$key = self::current_screen_key();
		return null !== $key && ! self::screens()[ $key ]['menu'];
	}

	/**
	 * Registers the top-level menu and its five sections.
	 */
	public function register_menu(): void {
		// Before WordPress checks access to the page.
		$this->staff_to_orders();
		add_menu_page(
			__( 'ZestCart', 'zestcart' ),
			__( 'ZestCart', 'zestcart' ),
			// Shop staff see the menu too, with Orders only (WordPress links it to the first screen they may open).
			Plugin::can_handle_orders() && ! current_user_can( Plugin::CAPABILITY ) ? Plugin::ORDERS_CAPABILITY : Plugin::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			self::menu_icon(),
			55.5
		);

		foreach ( self::screens() as $key => $screen ) {
			add_submenu_page(
				$screen['menu'] ? self::SLUG : '',
				$screen['title'] . ' ‹ ZestCart',
				$screen['title'],
				'orders' === $key && ! current_user_can( Plugin::CAPABILITY ) ? Plugin::ORDERS_CAPABILITY : Plugin::CAPABILITY,
				$screen['slug'],
				array( $this, 'render' )
			);
		}
	}

	/**
	 * Mount point for the React app. Everything visible is rendered client-side.
	 */
	public function render(): void {
		printf(
			'<div id="zestcart-root" class="zc-root" data-screen="%s"><noscript>%s</noscript></div>',
			esc_attr( (string) self::current_screen_key() ),
			esc_html__( 'ZestCart needs JavaScript enabled.', 'zestcart' )
		);
	}

	/**
	 * Loads the admin bundle only on ZestCart screens.
	 */
	public function enqueue(): void {
		$key = self::current_screen_key();
		if ( null === $key ) {
			return;
		}

		$asset_file = ZESTCART_DIR . 'assets/build/admin.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'ZestCart admin assets are missing. Run `npm install && npm run build` in the plugin folder.', 'zestcart' ) . '</p></div>';
				}
			);
			return;
		}

		$asset = require $asset_file;

		if ( 'products' === $key ) {
			wp_enqueue_media();
		}
		if ( 'products' === $key || 'settings' === $key ) {
			// WordPress's classic editor (TinyMCE) for descriptions and product page tabs.
			wp_enqueue_editor();
		}

		wp_enqueue_script( 'zestcart-admin', ZESTCART_URL . 'assets/build/admin.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( 'zestcart-admin', ZESTCART_URL . 'assets/build/admin.css', array(), $asset['version'] );
		wp_style_add_data( 'zestcart-admin', 'rtl', 'replace' );
		// All of the admin's translations, lazy-loaded screens included (see ScriptTranslations).
		\ZestCart\Support\ScriptTranslations::attach( 'zestcart-admin' );

		// Add-on admin scripts load after ours and register their screens and slot components.
		$ext_screens = array();
		foreach ( zestcart()->extensions->admin_assets() as $ext ) {
			wp_enqueue_script( 'zestcart-ext-' . $ext['slug'], $ext['script_url'], array( 'zestcart-admin', 'wp-element', 'wp-api-fetch' ), $ext['version'], true );
			if ( '' !== $ext['style_url'] ) {
				wp_enqueue_style( 'zestcart-ext-' . $ext['slug'], $ext['style_url'], array( 'zestcart-admin' ), $ext['version'] );
			}
			foreach ( $ext['screens'] as $screen ) {
				$ext_screens[] = array_merge( $screen, array( 'key' => $ext['slug'] . '/' . $screen['id'] ) );
			}
		}
		/**
		 * Screens added to ZestCart's sections by add-ons without a manifest. Each:
		 * { key: "my-addon/import", section, title, icon }; enqueue the script that registers it yourself.
		 *
		 * @param array $screens Screens.
		 */
		$ext_screens = (array) apply_filters( 'zestcart_admin_screens', $ext_screens );

		$urls = array();
		foreach ( self::screens() as $screen_key => $screen ) {
			$urls[ $screen_key ] = admin_url( 'admin.php?page=' . $screen['slug'] );
		}
		// WordPress's own Upload Plugin page, for installing an add-on zip from zestcart.io.
		$urls['uploadPlugin'] = current_user_can( 'upload_plugins' ) ? admin_url( 'plugin-install.php?tab=upload' ) : '';

		$currencies = array();
		foreach ( Settings::currencies() as $code => $currency ) {
			$currencies[] = array(
				'code'     => $code,
				'name'     => $currency[0],
				'symbol'   => $currency[1],
				'decimals' => $currency[2],
			);
		}

		wp_add_inline_script(
			'zestcart-admin',
			'window.zestcart = ' . wp_json_encode(
				array(
					'version'       => ZESTCART_VERSION,
					'screen'        => $key,
					'urls'          => $urls,
					'restPath'      => '/zestcart/v1',
					'restUrl'       => rest_url( 'zestcart/v1/' ),
					// The WordPress language (user's choice, else the site's), for dates, numbers and money.
					'locale'        => str_replace( '_', '-', determine_locale() ),
					// False for Shop staff: the admin hides what only managers may do.
					'can_manage'    => current_user_can( Plugin::CAPABILITY ),
					'rtl'           => is_rtl(),
					'buildUrl'      => ZESTCART_URL . 'assets/build/',
					'currencies'    => $currencies,
					'extScreens'    => array_values( $ext_screens ),
					'screenLinks'   => self::screen_links(),
					'settings'      => zestcart()->settings->all(),
					'settingsSaved' => false !== get_option( 'zestcart_settings' ),
					'paymentsReady' => count( zestcart()->gateways->enabled() ) > 0,
					'states'        => \ZestCart\Support\Address::states(),
					'countries'     => \ZestCart\Support\Countries::all(),
					'user'          => array(
						'name'  => wp_get_current_user()->display_name,
						'email' => wp_get_current_user()->user_email,
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Extra links add-ons show in a catalogue screen's header, by section:
	 * categories, tags, brands or options. ZestCart Translate uses this for a
	 * "Translate" link.
	 *
	 * @return array<string, array<int, array{label: string, url: string, icon: string}>>
	 */
	public static function screen_links(): array {
		$out = array();

		/**
		 * Filters the extra links shown in a catalogue screen's header, by section (categories, tags,
		 * brands or options). Each link has a label, an admin URL and an optional icon.
		 *
		 * @param array<string, array<int, array{label: string, url: string, icon?: string}>> $links Links by section.
		 */
		foreach ( (array) apply_filters( 'zestcart_admin_screen_links', array() ) as $section => $links ) {
			if ( in_array( $section, array( 'categories', 'tags', 'brands', 'options' ), true ) ) {
				$out[ $section ] = self::clean_links( $links );
			}
		}

		return $out;
	}

	/**
	 * Extra links add-ons show on a category, tag or brand row, beside Edit.
	 * Only for staff: the store's public REST responses never carry them.
	 *
	 * @param string               $kind category, tag or brand.
	 * @param array<string, mixed> $row  The row as the REST API returns it.
	 * @return array<int, array{label: string, url: string, icon: string}>
	 */
	public static function row_links( string $kind, array $row ): array {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return array();
		}

		/**
		 * Filters the extra links shown on a category, tag or brand row in the admin, beside Edit.
		 *
		 * @param array<int, array{label: string, url: string, icon?: string}> $links Links.
		 * @param string                                                        $kind  category, tag or brand.
		 * @param array<string, mixed>                                          $row   The row as the REST API returns it.
		 */
		return self::clean_links( apply_filters( 'zestcart_admin_row_links', array(), $kind, $row ) );
	}

	/**
	 * Keeps well-formed links that have a label and point into this site's admin.
	 *
	 * @param mixed $links Links from a filter.
	 * @return array<int, array{label: string, url: string, icon: string}>
	 */
	private static function clean_links( $links ): array {
		$out = array();

		foreach ( is_array( $links ) ? $links : array() as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $link['label'] ?? '' ) );
			$url   = esc_url_raw( (string) ( $link['url'] ?? '' ) );

			if ( '' === $label || '' === $url || ! str_starts_with( $url, admin_url() ) ) {
				continue;
			}

			$out[] = array(
				'label' => $label,
				'url'   => $url,
				'icon'  => sanitize_key( (string) ( $link['icon'] ?? 'globe' ) ),
			);
		}

		return $out;
	}

	/**
	 * On ZestCart screens: no WordPress footer credit.
	 *
	 * This used to strip every admin notice here too (`remove_all_actions( 'admin_notices' )` and
	 * the three sibling hooks), so other plugins' banners would not sit on ZestCart's pages. That
	 * was too broad to be safe: it also removed WordPress's own notices and any error, warning or
	 * security notice another plugin was showing, on screens where someone is trying to fix a
	 * problem. Notices load on our screens exactly as they do everywhere else in the admin; the
	 * footer text below is cosmetic and safe to drop.
	 */
	public function quiet_screen(): void {
		$key = self::current_screen_key();
		if ( null === $key ) {
			return;
		}

		// Hidden screens have no menu entry, so WordPress can't derive their title.
		if ( self::is_hidden_screen() ) {
			global $title;
			$title = self::screens()[ $key ]['title']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin-header.php reads it.
		}

		add_filter( 'admin_footer_text', '__return_empty_string', 99 );
		add_filter( 'update_footer', '__return_empty_string', 99 );
	}

	/**
	 * Adds a body class used to reset WP admin padding on our screens.
	 *
	 * @param string $classes Existing classes.
	 */
	public function body_class( string $classes ): string {
		return null === self::current_screen_key() ? $classes : $classes . ' zestcart-admin ';
	}

	/**
	 * Screen key for the current request, or null when not a ZestCart page.
	 */
	public static function current_screen_key(): ?string {
		// ZestCart's screens are all admin.php?page=…; the same page argument on another admin
		// file (options.php?page=zestcart, say) is not ours, so nothing of ours loads there.
		global $pagenow;
		if ( ! is_admin() || 'admin.php' !== $pagenow ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		foreach ( self::screens() as $key => $screen ) {
			if ( $screen['slug'] === $page ) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * Menu icon: a citrus slice, as a data URI so WordPress tints it to the admin colour scheme.
	 */
	private static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M10 1.5a8.5 8.5 0 1 1 0 17 8.5 8.5 0 0 1 0-17Zm0 2a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13Zm-.75 1.06V9.2L5.3 6.92a5.5 5.5 0 0 1 3.95-2.36Zm1.5 0a5.5 5.5 0 0 1 3.95 2.36l-3.95 2.28V4.56Zm4.7 3.66a5.5 5.5 0 0 1 0 3.56L11.5 10l3.95-1.78Zm-.75 4.86a5.5 5.5 0 0 1-3.95 2.36V10.8l3.95 2.28Zm-5.45 2.36a5.5 5.5 0 0 1-3.95-2.36L9.25 10.8v4.64Zm-4.7-3.66a5.5 5.5 0 0 1 0-3.56L8.5 10l-3.95 1.78Z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
