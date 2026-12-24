<?php
/**
 * Translations for ZestCart's JavaScript.
 *
 * WordPress's own loader (wp_set_script_translations) finds a translation file by the path of
 * the one script it belongs to, so screens that load later as separate chunks would stay in
 * English. Instead, every JavaScript translation for the user's language is merged and handed to
 * wp.i18n before ZestCart's scripts run: the file shipped in /languages, language packs from
 * translate.wordpress.org (one file per script, in wp-content/languages/plugins), and a
 * zestcart-{locale}.json placed there by hand. Later sources win.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Loads JavaScript translations into wp.i18n.
 */
final class ScriptTranslations {

	public const DOMAIN = 'zestcart';

	/**
	 * Translations for a locale, in Jed format, or null for English.
	 *
	 * @param string|null $locale Locale (default: the current user's).
	 * @return array<string, mixed>|null
	 */
	public static function data( ?string $locale = null ): ?array {
		$locale = $locale ?? determine_locale();
		if ( 'en_US' === $locale || '' === $locale ) {
			return null;
		}
		$files = array_merge(
			array( ZESTCART_DIR . 'languages/' . self::DOMAIN . '-' . $locale . '.json' ),
			(array) glob( WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale . '-*.json' ),
			array( WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale . '.json' )
		);
		/**
		 * Filters the JavaScript translation files merged for a locale (later files win).
		 *
		 * @param string[] $files  Paths.
		 * @param string   $locale Locale.
		 */
		$files    = (array) apply_filters( 'zestcart_script_translation_files', $files, $locale );
		$messages = array();
		$header   = null;
		foreach ( $files as $file ) {
			if ( ! is_readable( (string) $file ) ) {
				continue;
			}
			$json = json_decode( (string) file_get_contents( (string) $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			$data = is_array( $json ) ? ( $json['locale_data'] ?? array() ) : array();
			$set  = is_array( $data ) ? ( $data[ self::DOMAIN ] ?? $data['messages'] ?? null ) : null;
			if ( ! is_array( $set ) ) {
				continue;
			}
			$header = $set[''] ?? $header;
			unset( $set[''] );
			$messages = array_merge( $messages, $set );
		}
		if ( ! $messages ) {
			return null;
		}
		$header = is_array( $header ) ? $header : array();
		return array(
			'' => array(
				'domain'       => self::DOMAIN,
				'lang'         => $header['lang'] ?? $locale,
				'plural-forms' => $header['plural-forms'] ?? $header['plural_forms'] ?? 'nplurals=2; plural=n != 1;',
			),
		) + $messages;
	}

	/**
	 * Gives a registered script the current language's translations, before it runs.
	 *
	 * @param string $handle Script handle (must depend on wp-i18n).
	 */
	public static function attach( string $handle ): void {
		$data = self::data();
		if ( null === $data ) {
			return;
		}
		wp_add_inline_script(
			$handle,
			sprintf( 'wp.i18n.setLocaleData( %s, %s );', Json::for_script( $data ), wp_json_encode( self::DOMAIN ) ),
			'before'
		);
	}
}
