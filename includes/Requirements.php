<?php
/**
 * What ZestCart needs from the server.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart;

defined( 'ABSPATH' ) || exit;

/**
 * PHP, WordPress and PHP extension requirements.
 *
 * WordPress itself refuses to activate a plugin whose "Requires PHP" or "Requires at least" isn't
 * met; this also covers the PHP extensions, and a server that changes after activation.
 */
final class Requirements {

	public const PHP = '8.1';
	public const WP  = '6.7';

	/**
	 * PHP extensions ZestCart can't run without. (PDF invoices also need dom; Invoices says so
	 * when it's missing instead of stopping the whole store.)
	 */
	public const EXTENSIONS = array( 'json', 'mbstring', 'ctype' );

	/**
	 * What's missing, in words; empty when everything is there.
	 *
	 * @return array<int, string>
	 */
	public static function problems(): array {
		$problems = array();
		$php      = (string) phpversion();
		if ( version_compare( $php, self::PHP, '<' ) ) {
			/* translators: 1: PHP version needed, 2: PHP version on this site. */
			$problems[] = sprintf( __( 'ZestCart needs PHP %1$s or newer. This site runs PHP %2$s.', 'zestcart' ), self::PHP, $php );
		}
		$wp = (string) get_bloginfo( 'version' );
		if ( version_compare( $wp, self::WP, '<' ) ) {
			/* translators: 1: WordPress version needed, 2: WordPress version on this site. */
			$problems[] = sprintf( __( 'ZestCart needs WordPress %1$s or newer. This site runs WordPress %2$s.', 'zestcart' ), self::WP, $wp );
		}
		$missing = array_values( array_filter( self::EXTENSIONS, static fn( string $ext ): bool => ! extension_loaded( $ext ) ) );
		if ( $missing ) {
			/* translators: %s: PHP extension names, e.g. "mbstring, ctype". */
			$problems[] = sprintf( __( 'ZestCart needs these PHP extensions, which aren’t turned on: %s. Your host can turn them on.', 'zestcart' ), implode( ', ', $missing ) );
		}
		return $problems;
	}

	/**
	 * Activation: stops with a message when the server can't run ZestCart (the plugin stays inactive).
	 */
	public static function check_on_activation(): void {
		$problems = self::problems();
		if ( ! $problems ) {
			return;
		}
		wp_die(
			'<p>' . implode( '</p><p>', array_map( 'esc_html', $problems ) ) . '</p>',
			esc_html__( 'ZestCart can’t be activated', 'zestcart' ),
			array(
				'response'  => 200,
				'back_link' => true,
			)
		);
	}

	/**
	 * Admin notice while ZestCart is active but can't run (it doesn't load its store until fixed).
	 */
	public static function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'ZestCart is paused.', 'zestcart' ) . '</strong></p>';
		foreach ( self::problems() as $problem ) {
			echo '<p>' . esc_html( $problem ) . '</p>';
		}
		echo '</div>';
	}
}
