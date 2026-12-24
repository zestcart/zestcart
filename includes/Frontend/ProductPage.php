<?php
/**
 * The parts of a product page below and beside the buy box: tabs (description, details, reviews,
 * custom tabs), related products and share links. Blocks::render_product() prints them.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Product page sections.
 */
final class ProductPage {

	/** Product meta: the product's own tabs. */
	public const TABS_META = '_tabs';

	/** Product meta: products picked as related. */
	public const RELATED_META = '_related';

	/** Most custom tabs per product, and store-wide. */
	public const MAX_TABS = 6;

	/** Most picked related products. */
	public const MAX_RELATED = 12;

	/**
	 * Share networks: key => [label, link pattern]. {url}, {title} and {image} are filled in, encoded.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function networks(): array {
		return array(
			'facebook'  => array( 'Facebook', 'https://www.facebook.com/sharer/sharer.php?u={url}' ),
			'x'         => array( 'X', 'https://x.com/intent/post?url={url}&text={title}' ),
			'pinterest' => array( 'Pinterest', 'https://pinterest.com/pin/create/button/?url={url}&media={image}&description={title}' ),
			'whatsapp'  => array( 'WhatsApp', 'https://wa.me/?text={title}%20{url}' ),
			'telegram'  => array( 'Telegram', 'https://t.me/share/url?url={url}&text={title}' ),
			'linkedin'  => array( 'LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url={url}' ),
			'email'     => array( 'Email', 'mailto:?subject={title}&body={url}' ),
			'copy'      => array( 'Copy link', '' ),
		);
	}

	/**
	 * Cleans a list of tabs: [{title, content, physical_only?}], at most MAX_TABS, empty ones dropped.
	 *
	 * @param mixed $value      Raw list.
	 * @param bool  $store_wide Store-wide tabs can be limited to physical products.
	 * @return array<int, array{title: string, content: string, physical_only?: bool}>
	 */
	public static function clean_tabs( $value, bool $store_wide = false ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $tab ) {
			if ( ! is_array( $tab ) ) {
				continue;
			}
			$title   = mb_substr( trim( sanitize_text_field( (string) ( $tab['title'] ?? '' ) ) ), 0, 60 );
			$content = trim( wp_kses_post( (string) ( $tab['content'] ?? '' ) ) );
			if ( '' === $title || '' === $content ) {
				continue;
			}
			$clean = array(
				'title'   => $title,
				'content' => $content,
			);
			if ( $store_wide ) {
				$clean['physical_only'] = ! empty( $tab['physical_only'] );
			}
			$out[] = $clean;
			if ( count( $out ) >= self::MAX_TABS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Settings schema cleaner for the store-wide tabs.
	 *
	 * @param mixed $value Raw list.
	 * @return array<int, array<string, mixed>>
	 */
	public static function clean_store_tabs( $value ): array {
		return self::clean_tabs( $value, true );
	}

	/**
	 * Settings schema cleaner for the share networks: known keys, in the order given.
	 *
	 * @param mixed $value Raw list.
	 * @return array<int, string>
	 */
	public static function clean_networks( $value ): array {
		$known = array_keys( self::networks() );
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', is_array( $value ) ? $value : array() ), static fn( $k ) => in_array( $k, $known, true ) ) ) );
	}

	/**
	 * Cleans picked related product IDs.
	 *
	 * @param mixed $value Raw list.
	 * @return array<int, int>
	 */
	public static function clean_ids( $value ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', is_array( $value ) ? $value : array() ), static fn( $id ) => $id > 0 ) ) );
		return array_slice( $ids, 0, self::MAX_RELATED );
	}

	/**
	 * Whether a product is sent to the buyer (so shipping and returns tabs apply).
	 *
	 * @param array<string, mixed> $p Product.
	 */
	public static function is_physical( array $p ): bool {
		return ! in_array( $p['type'] ?? '', array( 'digital', 'external' ), true ) && empty( $p['digital'] );
	}

	/**
	 * The product's tabs, in order: Description, Additional information, the product's own tabs,
	 * the store-wide tabs, Reviews. Tabs with nothing to show are left out.
	 *
	 * @param array<string, mixed> $p       Product.
	 * @param string               $reviews Reviews section HTML ('' when reviews are off).
	 * @return array<int, array{id: string, title: string, content: string, count?: int}>
	 */
	public static function tabs( array $p, string $reviews ): array {
		$tabs = array();
		if ( '' !== trim( (string) $p['description'] ) ) {
			$tabs[] = array(
				'id'      => 'description',
				'title'   => __( 'Description', 'zestcart' ),
				'content' => wp_kses_post( wpautop( (string) $p['description'] ) ),
			);
		}
		$details = self::details( $p );
		if ( '' !== $details ) {
			$tabs[] = array(
				'id'      => 'details',
				'title'   => __( 'Additional information', 'zestcart' ),
				'content' => $details,
			);
		}
		$custom = (array) ( $p['tabs'] ?? array() );
		foreach ( (array) zestcart()->settings->get( 'product_tabs' ) as $tab ) {
			if ( empty( $tab['physical_only'] ) || self::is_physical( $p ) ) {
				$custom[] = $tab;
			}
		}
		$used = array();
		foreach ( $custom as $tab ) {
			$id          = 'tab-' . sanitize_title( (string) ( $tab['title'] ?? '' ) );
			$id          = isset( $used[ $id ] ) ? $id . '-' . count( $used ) : $id;
			$used[ $id ] = true;
			$tabs[]      = array(
				'id'      => $id,
				'title'   => (string) $tab['title'],
				'content' => wp_kses_post( wpautop( (string) $tab['content'] ) ),
			);
		}
		if ( '' !== $reviews ) {
			$tabs[] = array(
				'id'      => 'reviews',
				'title'   => __( 'Reviews', 'zestcart' ),
				'content' => $reviews,
				'count'   => (int) ( $p['rating_count'] ?? 0 ),
			);
		}

		/**
		 * Filters the tabs below a product: add, remove or reorder them. Each tab is
		 * { id, title, content (HTML, escaped by you), count? (shown beside the title) }.
		 *
		 * @param array $tabs    Tabs.
		 * @param array $product Product.
		 */
		$tabs = (array) apply_filters( 'zestcart_product_tabs', $tabs, $p );
		return array_values( array_filter( $tabs, static fn( $t ) => is_array( $t ) && '' !== (string) ( $t['title'] ?? '' ) && '' !== trim( (string) ( $t['content'] ?? '' ) ) ) );
	}

	/**
	 * Tabs as HTML: a tab list and one panel per tab. With one tab, just its panel and heading.
	 *
	 * @param array<int, array<string, mixed>> $tabs Tabs from tabs().
	 */
	public static function tabs_html( array $tabs ): string {
		if ( ! $tabs ) {
			return '';
		}
		// A second product on the same page numbers its tab IDs, so each tab controls its own panel.
		static $printed = 0;
		++$printed;
		$suffix = $printed > 1 ? '-' . $printed : '';
		$single = 1 === count( $tabs );
		$list   = '';
		$panels = '';
		foreach ( $tabs as $i => $tab ) {
			$id     = 'zc-tab-' . sanitize_html_class( (string) $tab['id'] ) . $suffix;
			$count  = isset( $tab['count'] ) && $tab['count'] > 0 ? ' <span class="zc-tabs__count">' . esc_html( number_format_i18n( (int) $tab['count'] ) ) . '</span>' : '';
			$active = 0 === $i;
			$list  .= sprintf(
				'<button type="button" role="tab" id="%1$s-tab" class="zc-ptabs__tab" aria-controls="%1$s" aria-selected="%2$s" tabindex="%3$s" %4$s data-wp-on--click="actions.selectTab" data-wp-on--keydown="actions.tabKey" data-wp-bind--aria-selected="state.isTabSelected" data-wp-bind--tabindex="state.tabIndex">%5$s%6$s</button>',
				esc_attr( $id ),
				$active ? 'true' : 'false',
				$active ? '0' : '-1',
				wp_interactivity_data_wp_context( array( 'tab' => $id ) ),
				esc_html( (string) $tab['title'] ),
				$count // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
			// One tab alone is a plain section with its heading; several are tab panels.
			$panels .= $single
				? sprintf(
					'<section id="%1$s" class="zc-ptabs__panel"><h2 class="zc-ptabs__heading">%2$s</h2>%3$s</section>',
					esc_attr( $id ),
					esc_html( (string) $tab['title'] ),
					$tab['content'] // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built (see zestcart_product_tabs).
				)
				: sprintf(
					'<section role="tabpanel" id="%1$s" class="zc-ptabs__panel" aria-labelledby="%1$s-tab" tabindex="0" %2$s data-wp-bind--hidden="!state.isTabSelected"%3$s><h2 class="zc-ptabs__heading">%4$s</h2>%5$s</section>',
					esc_attr( $id ),
					wp_interactivity_data_wp_context( array( 'tab' => $id ) ),
					$active ? '' : ' hidden',
					esc_html( (string) $tab['title'] ),
					$tab['content'] // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built (see zestcart_product_tabs).
				);
		}
		$first = 'zc-tab-' . sanitize_html_class( (string) $tabs[0]['id'] ) . $suffix;
		if ( $single ) {
			return '<div class="zc-ptabs is-single">' . $panels . '</div>';
		}
		return sprintf(
			'<div class="zc-ptabs" %1$s data-wp-init="callbacks.tabFromHash"><div class="zc-ptabs__list" role="tablist" aria-label="%2$s">%3$s</div>%4$s</div>',
			wp_interactivity_data_wp_context( array( 'activeTab' => $first ) ),
			esc_attr__( 'Product information', 'zestcart' ),
			$list, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above.
			$panels // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above.
		);
	}

	/**
	 * Additional information: weight, dimensions, the options a buyer can choose, brand.
	 *
	 * @param array<string, mixed> $p Product.
	 */
	public static function details( array $p ): string {
		$rows  = array();
		$units = array(
			'weight'    => (string) zestcart()->settings->get( 'weight_unit' ),
			'dimension' => (string) zestcart()->settings->get( 'dimension_unit' ),
		);
		if ( self::is_physical( $p ) ) {
			if ( null !== ( $p['weight'] ?? null ) && $p['weight'] > 0 ) {
				$rows[ __( 'Weight', 'zestcart' ) ] = trim( self::num( (float) $p['weight'] ) . ' ' . $units['weight'] );
			}
			$dims = array_filter( array( $p['length'] ?? null, $p['width'] ?? null, $p['height'] ?? null ), static fn( $d ) => null !== $d && $d > 0 );
			if ( 3 === count( $dims ) ) {
				$rows[ __( 'Dimensions', 'zestcart' ) ] = trim( implode( ' × ', array_map( array( self::class, 'num' ), array_map( 'floatval', $dims ) ) ) . ' ' . $units['dimension'] );
			}
		}
		if ( 'variable' === ( $p['type'] ?? '' ) ) {
			foreach ( (array) ( $p['options'] ?? array() ) as $option ) {
				if ( ! empty( $option['name'] ) && ! empty( $option['values'] ) ) {
					$rows[ Blocks::option_label( $p, (string) $option['name'] ) ] = implode( ', ', array_map( static fn( $v ) => Blocks::option_label( $p, (string) $v ), (array) $option['values'] ) );
				}
			}
		}
		if ( ! empty( $p['brand']['name'] ) ) {
			$rows[ __( 'Brand', 'zestcart' ) ] = (string) $p['brand']['name'];
		}

		/**
		 * Filters the rows of the Additional information tab (label => value, plain text).
		 *
		 * @param array $rows    Rows.
		 * @param array $product Product.
		 */
		$rows = (array) apply_filters( 'zestcart_product_details', $rows, $p );
		if ( ! $rows ) {
			return '';
		}
		$html = '';
		foreach ( $rows as $label => $value ) {
			$html .= '<tr><th scope="row">' . esc_html( (string) $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
		}
		return '<table class="zc-details"><tbody>' . $html . '</tbody></table>';
	}

	/**
	 * Related products: the ones picked on the product first, then others from its categories.
	 *
	 * @param array<string, mixed> $p     Product.
	 * @param int                  $count How many.
	 * @return array<int, array<string, mixed>> Product list rows (as the grid uses).
	 */
	public static function related( array $p, int $count ): array {
		if ( $count < 1 ) {
			return array();
		}
		$repo  = zestcart()->products;
		$base  = array(
			'status'     => 'active',
			'visibility' => 'visible',
			'per_page'   => $count,
		);
		$items = array();
		$picks = array_values( array_diff( self::clean_ids( $p['related_ids'] ?? array() ), array( (int) $p['id'] ) ) );
		if ( $picks ) {
			$items = $repo->list(
				$base + array(
					'include' => $picks,
					'orderby' => 'include',
				)
			)['items'];
		}
		$seen = array_merge( array( (int) $p['id'] ), array_map( static fn( $i ) => (int) $i['id'], $items ) );
		foreach ( (array) ( $p['category_ids'] ?? array() ) as $cat ) {
			if ( count( $items ) >= $count ) {
				break;
			}
			// Asks for enough to skip the products already shown, then skips them here.
			$more  = $repo->list(
				array_merge(
					$base,
					array(
						'category' => (int) $cat,
						'per_page' => min( 100, $count - count( $items ) + count( $seen ) ),
						'orderby'  => 'rating',
					)
				)
			)['items'];
			$more  = array_slice( array_values( array_filter( $more, static fn( $i ) => ! in_array( (int) $i['id'], $seen, true ) ) ), 0, $count - count( $items ) );
			$items = array_merge( $items, $more );
			$seen  = array_merge( $seen, array_map( static fn( $i ) => (int) $i['id'], $more ) );
		}

		/**
		 * Filters the related products under a product (product list rows).
		 *
		 * @param array $items   Products.
		 * @param array $product The product being viewed.
		 * @param int   $count   How many the store shows.
		 */
		return array_slice( (array) apply_filters( 'zestcart_related_products', $items, $p, $count ), 0, max( $count, 0 ) );
	}

	/**
	 * Share links for a product, or '' when the store shows none.
	 *
	 * @param array<string, mixed> $p   Product.
	 * @param string               $url Product address.
	 */
	public static function share_html( array $p, string $url ): string {
		$chosen = self::clean_networks( zestcart()->settings->get( 'product_share' ) );
		if ( ! $chosen ) {
			return '';
		}
		$all   = self::networks();
		$image = ! empty( $p['image_id'] ) ? (string) wp_get_attachment_image_url( (int) $p['image_id'], 'large' ) : '';
		$links = '';
		foreach ( $chosen as $key ) {
			$label = $all[ $key ][0];
			/* translators: %s: a network such as Facebook. */
			$aria = 'copy' === $key ? __( 'Copy link', 'zestcart' ) : sprintf( __( 'Share on %s', 'zestcart' ), $label );
			if ( 'email' === $key ) {
				$aria = __( 'Share by email', 'zestcart' );
			}
			if ( 'copy' === $key ) {
				$links .= sprintf(
					'<li><button type="button" class="zc-share__link zc-share__link--copy" aria-label="%1$s" title="%1$s" %2$s data-wp-on--click="actions.copyLink">%3$s<span class="zc-share__done" role="status" data-wp-text="context.copied"></span></button></li>',
					esc_attr( $aria ),
					wp_interactivity_data_wp_context(
						array(
							'url'    => $url,
							'copied' => '',
							'done'   => __( 'Copied', 'zestcart' ),
						)
					),
					self::icon( $key ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
				);
				continue;
			}
			$href   = strtr(
				$all[ $key ][1],
				array(
					'{url}'   => rawurlencode( $url ),
					'{title}' => rawurlencode( (string) $p['name'] ),
					'{image}' => rawurlencode( $image ),
				)
			);
			$links .= sprintf(
				'<li><a class="zc-share__link zc-share__link--' . esc_attr( $key ) . '" href="%1$s" aria-label="%2$s" title="%2$s"%3$s>%4$s</a></li>',
				esc_url( $href, array( 'https', 'mailto' ) ),
				esc_attr( $aria ),
				'email' === $key ? '' : ' target="_blank" rel="noopener nofollow"',
				self::icon( $key ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
			);
		}
		$settings = zestcart()->settings;
		$classes  = array(
			'zc-share',
			'is-' . sanitize_html_class( (string) $settings->get( 'product_share_style' ) ),
			'is-' . sanitize_html_class( (string) $settings->get( 'product_share_shape' ) ),
			'is-' . sanitize_html_class( (string) $settings->get( 'product_share_size' ) ),
		);
		$label    = $settings->get( 'product_share_label' )
			? '<span class="zc-share__label">' . esc_html__( 'Share:', 'zestcart' ) . '</span>'
			: '';
		return '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">' . $label . '<ul class="zc-share__list" aria-label="' . esc_attr__( 'Share', 'zestcart' ) . '">' . $links . '</ul></div>';
	}

	/**
	 * A small monochrome icon for a share network.
	 *
	 * @param string $key Network.
	 */
	private static function icon( string $key ): string {
		$paths = array(
			'facebook'  => '<path fill="currentColor" d="M13.5 21v-7.5h2.6l.4-3h-3V8.6c0-.9.3-1.5 1.5-1.5h1.6V4.4c-.3 0-1.2-.1-2.3-.1-2.3 0-3.8 1.4-3.8 3.9v2.3H8v3h2.6V21h2.9Z"/>',
			'x'         => '<path fill="currentColor" d="M17.8 3.5h2.8l-6.1 7 7.2 9.5h-5.6l-4.4-5.8-5 5.8H3.9l6.5-7.5L3.5 3.5h5.8l4 5.3 4.5-5.3Zm-1 14.8h1.6L8.3 5.1H6.6l10.2 13.2Z"/>',
			'pinterest' => '<path fill="currentColor" d="M12 2.5a9.5 9.5 0 0 0-3.5 18.3c-.1-.8-.2-2 0-2.8l1.2-5s-.3-.6-.3-1.5c0-1.4.8-2.5 1.8-2.5.9 0 1.3.7 1.3 1.4 0 .9-.6 2.2-.9 3.4-.2 1 .5 1.9 1.6 1.9 1.9 0 3.3-2 3.3-4.8 0-2.5-1.8-4.3-4.4-4.3-3 0-4.8 2.3-4.8 4.6 0 .9.3 1.9.8 2.4.1.1.1.2.1.3l-.3 1.2c0 .2-.2.2-.4.1-1.3-.6-2.2-2.6-2.2-4.2 0-3.4 2.5-6.6 7.2-6.6 3.8 0 6.7 2.7 6.7 6.3 0 3.8-2.4 6.8-5.7 6.8-1.1 0-2.2-.6-2.5-1.3l-.7 2.6c-.2 1-.9 2.2-1.4 2.9A9.5 9.5 0 1 0 12 2.5Z"/>',
			'whatsapp'  => '<path fill="currentColor" d="M12 2.6a9.3 9.3 0 0 0-8 14.1L2.7 21.4l4.8-1.3A9.3 9.3 0 1 0 12 2.6Zm0 17a7.7 7.7 0 0 1-4-1.1l-.3-.2-2.8.8.8-2.8-.2-.3A7.7 7.7 0 1 1 12 19.6Zm4.2-5.8c-.2-.1-1.4-.7-1.6-.8-.2-.1-.4-.1-.5.1l-.7.9c-.1.2-.3.2-.5.1a6.3 6.3 0 0 1-3.1-2.7c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.7-1.7c-.2-.4-.4-.4-.5-.4h-.5a.9.9 0 0 0-.7.3 2.8 2.8 0 0 0-.9 2.1c0 1.2.9 2.4 1 2.6.1.2 1.8 2.7 4.3 3.8 1.6.7 2.2.7 3 .6.5-.1 1.4-.6 1.6-1.1.2-.6.2-1 .1-1.1l-.5-.1Z"/>',
			'telegram'  => '<path fill="currentColor" d="M20.7 4.2 3.4 10.9c-1.2.5-1.2 1.2-.2 1.5l4.4 1.4 1.7 5.2c.2.6.1.8.7.8.5 0 .7-.2 1-.5l2.1-2.1 4.5 3.3c.8.5 1.4.2 1.6-.8l2.9-13.8c.3-1.2-.4-1.8-1.4-1.3ZM8.6 13.5l9.6-6.1c.5-.3.9-.1.5.2l-8.2 7.4-.3 3.4-1.6-4.9Z"/>',
			'linkedin'  => '<path fill="currentColor" d="M6.5 8.8H3.3V20h3.2V8.8ZM4.9 3.5a1.9 1.9 0 1 0 0 3.8 1.9 1.9 0 0 0 0-3.8ZM20.7 13.6c0-3-.7-5.1-4.1-5.1-1.7 0-2.8.9-3.2 1.8h-.1V8.8h-3.1V20h3.2v-5.5c0-1.5.3-2.9 2.1-2.9 1.8 0 1.8 1.7 1.8 3V20h3.3l.1-6.4Z"/>',
			'email'     => '<path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" d="M3.5 6h17v12h-17zM3.5 6.5 12 13l8.5-6.5"/>',
			'copy'      => '<path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3A4 4 0 0 0 11 18.7l1-1"/>',
		);
		return '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' . ( $paths[ $key ] ?? '' ) . '</svg>';
	}

	/**
	 * A measurement without trailing zeros.
	 *
	 * @param float $n Number.
	 */
	private static function num( float $n ): string {
		global $wp_locale;
		$point = isset( $wp_locale->number_format['decimal_point'] ) ? (string) $wp_locale->number_format['decimal_point'] : '.';
		$text  = number_format_i18n( $n, 2 );
		return str_contains( $text, $point ) ? rtrim( rtrim( $text, '0' ), $point ) : $text;
	}
}
