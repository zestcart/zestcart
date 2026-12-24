<?php
/**
 * JSON that is safe to print inside a script block.
 *
 * `wp_json_encode()` on its own is not enough for inline scripts. The default flags escape
 * slashes, which is safe but noisy; the tempting combination of `JSON_UNESCAPED_UNICODE |
 * JSON_UNESCAPED_SLASHES` leaves `</script>` intact in a value, and a translation, a product
 * title or a review body containing that text closes the tag and everything after it is parsed
 * as markup — a stored-XSS hole handed to whoever can influence the data.
 *
 * `JSON_HEX_TAG` escapes `<` and `>` as `\u003C` / `\u003E`, so the sequence cannot occur. The
 * other hex flags do the same for `&`, `'` and `"`, which keeps a value from ending a quoted
 * attribute if the block is ever moved into one.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Encoding for JSON embedded directly in a script element.
 */
final class Json {

	/**
	 * Flags for JSON printed inside a script block.
	 *
	 * Only escaping flags: slashes and non-ASCII characters stay escaped (wp_json_encode()'s
	 * defaults), and the hex flags escape `<`, `>`, `&`, `'` and `"` on top.
	 */
	public const SCRIPT_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

	/**
	 * Encodes a value for a script block, or an empty JSON object if encoding fails.
	 *
	 * @param mixed $data Value to encode.
	 */
	public static function for_script( $data ): string {
		$json = wp_json_encode( $data, self::SCRIPT_FLAGS );

		// wp_json_encode() returns false on malformed UTF-8. Print a valid empty object rather
		// than an empty string, which would leave the surrounding statement broken.
		return false === $json ? '{}' : $json;
	}
}
