<?php
/**
 * Output escaping for storefront HTML.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Escapes HTML that ZestCart hands back to WordPress from an output callback (a block's render
 * callback, a shortcode, a content or title filter).
 *
 * ZestCart escapes every value where it builds its markup. This is the last step on the way out:
 * the finished HTML, add-on output included, goes through wp_kses() with the tags and attributes
 * a store needs (forms, inline SVG icons, the Interactivity API's data-wp-* directives). Anything
 * else, such as a script element (removed with its code), an iframe or an on* handler, is
 * removed. Add-ons that need a script enqueue it instead of printing it. CSS an add-on prints in
 * a style element is taken out of the HTML and added with wp_add_inline_style().
 */
final class Html {

	/**
	 * Allowed tags and attributes, built once per request.
	 *
	 * @var array<string, array<string, bool>>|null
	 */
	private static ?array $allowed = null;

	/**
	 * Escapes storefront HTML.
	 *
	 * @param string $html HTML.
	 */
	public static function kses( string $html ): string {
		if ( '' === $html ) {
			return '';
		}
		// wp_kses() removes a disallowed tag but keeps its text, which for a script would show the
		// code on the page: drop scripts and embeds whole, code included.
		$html = (string) preg_replace( '#<(script|iframe|object|embed|applet|frameset|frame)\b[^>]*>.*?</\1\s*>#is', '', $html );

		// An add-on's style element: its CSS goes to wp_add_inline_style() (as plain text, no "<"),
		// and the element leaves the HTML.
		$html = (string) preg_replace_callback(
			'#<style\b[^>]*>(.*?)</style\s*>#is',
			static function ( array $m ): string {
				self::add_style( (string) $m[1] );
				return '';
			},
			$html
		);

		// wp_kses() drops everything after a <noscript> tag (it reads the element as raw text), so a
		// notice inside a form would take the rest of the form with it. Each noscript's inside is
		// filtered on its own and put back after the rest has been filtered.
		$allowed  = self::allowed();
		$noscript = array();
		$html     = (string) preg_replace_callback(
			'#<noscript\b[^>]*>(.*?)</noscript\s*>#is',
			static function ( array $m ) use ( &$noscript, $allowed ): string {
				$inner = $allowed;
				unset( $inner['noscript'] );
				$noscript[] = '<noscript>' . wp_kses( (string) $m[1], $inner ) . '</noscript>';
				return 'zcnoscript' . ( count( $noscript ) - 1 ) . 'zcnoscript';
			},
			$html
		);
		$html     = wp_kses( $html, $allowed );
		foreach ( $noscript as $i => $block ) {
			$html = str_replace( 'zcnoscript' . $i . 'zcnoscript', $block, $html );
		}
		return $html;
	}

	/**
	 * Adds CSS to the page through WordPress (printed with the late styles when the head is done).
	 *
	 * @param string $css CSS.
	 */
	private static function add_style( string $css ): void {
		$css = trim( str_replace( '<', '', wp_strip_all_tags( $css ) ) );
		if ( '' === $css ) {
			return;
		}
		if ( ! wp_style_is( 'zestcart-addon-styles', 'registered' ) ) {
			wp_register_style( 'zestcart-addon-styles', false, array(), ZESTCART_VERSION );
		}
		wp_enqueue_style( 'zestcart-addon-styles' );
		wp_add_inline_style( 'zestcart-addon-styles', $css );
	}

	/**
	 * The tags and attributes storefront HTML may use.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		if ( null !== self::$allowed ) {
			return self::$allowed;
		}

		// Attributes any element may carry. data-* covers the Interactivity API's directives.
		$global = array_fill_keys(
			array(
				'class',
				'id',
				'style',
				'title',
				'role',
				'dir',
				'lang',
				'hidden',
				'tabindex',
				'inert',
				'data-*',
				'aria-atomic',
				'aria-busy',
				'aria-checked',
				'aria-controls',
				'aria-current',
				'aria-describedby',
				'aria-details',
				'aria-disabled',
				'aria-expanded',
				'aria-haspopup',
				'aria-hidden',
				'aria-invalid',
				'aria-label',
				'aria-labelledby',
				'aria-live',
				'aria-modal',
				'aria-orientation',
				'aria-pressed',
				'aria-relevant',
				'aria-required',
				'aria-selected',
				'aria-sort',
				'aria-valuemax',
				'aria-valuemin',
				'aria-valuenow',
				'aria-valuetext',
			),
			true
		);
		$with   = static fn( array $names ): array => array_merge( $global, array_fill_keys( $names, true ) );

		$tags = array();
		foreach ( wp_kses_allowed_html( 'post' ) as $tag => $attributes ) {
			$tags[ $tag ] = array_merge( $global, is_array( $attributes ) ? $attributes : array() );
		}

		$svg_paint = array( 'fill', 'fill-rule', 'fill-opacity', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'transform', 'vector-effect' );

		$extra = array(
			'a'        => $with( array( 'href', 'rel', 'target', 'download', 'hreflang', 'type', 'name' ) ),
			'img'      => $with( array( 'src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding', 'fetchpriority' ) ),
			'form'     => $with( array( 'action', 'method', 'name', 'novalidate', 'autocomplete', 'target', 'enctype', 'accept-charset' ) ),
			'input'    => $with( array( 'type', 'name', 'value', 'placeholder', 'required', 'checked', 'disabled', 'readonly', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'size', 'autocomplete', 'inputmode', 'enterkeyhint', 'autocapitalize', 'spellcheck', 'form', 'list', 'accept', 'multiple' ) ),
			'select'   => $with( array( 'name', 'required', 'disabled', 'multiple', 'size', 'autocomplete', 'form' ) ),
			'option'   => $with( array( 'value', 'selected', 'disabled', 'label' ) ),
			'optgroup' => $with( array( 'label', 'disabled' ) ),
			'textarea' => $with( array( 'name', 'rows', 'cols', 'placeholder', 'required', 'disabled', 'readonly', 'minlength', 'maxlength', 'autocomplete', 'spellcheck', 'form' ) ),
			'button'   => $with( array( 'type', 'name', 'value', 'disabled', 'form', 'formaction', 'formmethod', 'formnovalidate' ) ),
			'label'    => $with( array( 'for', 'form' ) ),
			'fieldset' => $with( array( 'name', 'disabled', 'form' ) ),
			'legend'   => $global,
			'output'   => $with( array( 'for', 'name', 'form' ) ),
			'progress' => $with( array( 'value', 'max' ) ),
			'meter'    => $with( array( 'value', 'min', 'max', 'low', 'high', 'optimum' ) ),
			'template' => $global,
			'noscript' => $global,
			'details'  => $with( array( 'open', 'name' ) ),
			'summary'  => $global,
			'dialog'   => $with( array( 'open' ) ),
			'time'     => $with( array( 'datetime' ) ),
			'data'     => $with( array( 'value' ) ),
			'picture'  => $global,
			'source'   => $with( array( 'srcset', 'sizes', 'media', 'type', 'width', 'height' ) ),
			'svg'      => $with( array_merge( array( 'xmlns', 'viewbox', 'width', 'height', 'focusable', 'preserveaspectratio', 'version' ), $svg_paint ) ),
			'g'        => $with( $svg_paint ),
			'path'     => $with( array_merge( array( 'd', 'pathlength' ), $svg_paint ) ),
			'circle'   => $with( array_merge( array( 'cx', 'cy', 'r' ), $svg_paint ) ),
			'ellipse'  => $with( array_merge( array( 'cx', 'cy', 'rx', 'ry' ), $svg_paint ) ),
			'rect'     => $with( array_merge( array( 'x', 'y', 'width', 'height', 'rx', 'ry' ), $svg_paint ) ),
			'line'     => $with( array_merge( array( 'x1', 'y1', 'x2', 'y2' ), $svg_paint ) ),
			'polyline' => $with( array_merge( array( 'points' ), $svg_paint ) ),
			'polygon'  => $with( array_merge( array( 'points' ), $svg_paint ) ),
			'title'    => $global,
		);
		foreach ( $extra as $tag => $attributes ) {
			$tags[ $tag ] = array_merge( $tags[ $tag ] ?? array(), $attributes );
		}

		/**
		 * Filters the tags and attributes ZestCart's storefront HTML may use.
		 *
		 * @param array<string, array<string, bool>> $tags wp_kses() allowed HTML.
		 */
		self::$allowed = (array) apply_filters( 'zestcart_allowed_html', $tags );
		return self::$allowed;
	}
}
