<?php
/**
 * Theme template overrides.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Themes override a ZestCart template by copying it to `{theme}/zestcart/{name}`.
 * Lookup order: child theme, parent theme, then the plugin's own `templates/`.
 *
 * Overridable today:
 * - classic-product.php           Product page on classic (non-block) themes.
 * - emails/layout.php             The frame around every email ($heading, $body, $preheader, $settings, $store, $logo).
 * - emails/{email id}.php         One email's content ($order, $args, $email, $t, $intro). E.g. emails/order_confirmation.php.
 *
 * Block themes customise the product page in the Site Editor (template "single-zestcart-product").
 */
final class Templates {

	/**
	 * Full path of a template, or '' if neither the theme nor the plugin has it.
	 *
	 * @param string $name Relative name, e.g. "emails/layout.php".
	 */
	public static function locate( string $name ): string {
		$name = ltrim( str_replace( '..', '', $name ), '/' );
		$path = (string) locate_template( array( 'zestcart/' . $name ) );
		if ( '' === $path && is_readable( ZESTCART_DIR . 'templates/' . $name ) ) {
			$path = ZESTCART_DIR . 'templates/' . $name;
		}

		/**
		 * Filters where a template is loaded from (e.g. an add-on shipping its own email designs).
		 *
		 * @param string $path Full path, or '' if none.
		 * @param string $name Relative name.
		 */
		return (string) apply_filters( 'zestcart_locate_template', $path, $name );
	}

	/**
	 * Whether the active theme (or an add-on) overrides a template.
	 *
	 * @param string $name Relative name.
	 */
	public static function overridden( string $name ): bool {
		$path = self::locate( $name );
		return '' !== $path && ! str_starts_with( $path, ZESTCART_DIR );
	}

	/**
	 * Renders a template with variables and returns the output ('' if there's no template).
	 *
	 * @param string               $name Relative name.
	 * @param array<string, mixed> $vars Variables available inside the template.
	 */
	public static function render( string $name, array $vars ): string {
		$path = self::locate( $name );
		if ( '' === $path ) {
			return '';
		}
		ob_start();
		( static function ( string $zestcart_template_path, array $zestcart_vars ): void {
			extract( $zestcart_vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- template variables, documented above.
			include $zestcart_template_path;
		} )( $path, $vars );
		return (string) ob_get_clean();
	}
}
