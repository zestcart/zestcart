<?php
/**
 * Slots: named places in ZestCart's admin where add-ons show a panel.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Extensions;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * An add-on describes a panel as data; ZestCart draws it with the UI kit, so it looks
 * native in light and dark mode and can't break the page.
 *
 * Slots:
 *   order.sidebar    order detail, right column        callback( array $order )
 *   product.sidebar  product editor, right column      callback( array $product )
 *   dashboard.cards  dashboard, under today's numbers  callback()
 *
 * The callback returns null (nothing to show) or:
 *   title        string
 *   description  string (optional)
 *   badge        { label, tone: neutral|info|success|warning|danger } (optional)
 *   rows         [ { label, value, url? } ] (optional)
 *   text         string (optional)
 *   actions      [ { label, url } | { label, rest: "my-addon/v1/path", method?: POST|PUT|DELETE, confirm? } ] (optional)
 *
 * A REST action is called with the admin's nonce; its JSON `message` is shown as a
 * toast and the screen reloads its data. A callback that throws is skipped (and
 * logged), never taking the screen down. Add-ons that need interactive UI register a
 * component for the same slot from their admin script instead:
 * zestcart.slots.register( 'order.sidebar', 'my-addon', Component ).
 */
final class Panels {

	public const SLOTS = array( 'order.sidebar', 'product.sidebar', 'dashboard.cards' );
	public const TONES = array( 'neutral', 'info', 'success', 'warning', 'danger' );

	/**
	 * Registered panels: slot → id → [callback, priority].
	 *
	 * @var array<string, array<string, array{0: callable, 1: int}>>
	 */
	private array $panels = array();

	/**
	 * Adds a panel to a slot.
	 *
	 * @param string   $slot     One of SLOTS.
	 * @param string   $id       Unique within the slot, e.g. "my-addon-tracking".
	 * @param callable $callback Returns the panel (see class doc) or null.
	 * @param int      $priority Lower first.
	 */
	public function add( string $slot, string $id, callable $callback, int $priority = 10 ): bool {
		if ( ! in_array( $slot, self::SLOTS, true ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $id ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Unknown slot "%s" or bad panel id "%s".', $slot, $id ) ), '0.1.0' );
			return false;
		}
		$this->panels[ $slot ][ $id ] = array( $callback, $priority );
		return true;
	}

	/**
	 * Removes a panel.
	 *
	 * @param string $slot Slot.
	 * @param string $id   Panel id.
	 */
	public function remove( string $slot, string $id ): void {
		unset( $this->panels[ $slot ][ $id ] );
	}

	/**
	 * Builds a slot's panels for the admin API.
	 *
	 * @param string $slot    Slot.
	 * @param mixed  ...$args Context passed to callbacks (the order, the product…).
	 * @return array<int, array<string, mixed>>
	 */
	public function render( string $slot, ...$args ): array {
		$list = $this->panels[ $slot ] ?? array();
		uasort( $list, static fn( $a, $b ) => $a[1] <=> $b[1] );
		$out = array();
		foreach ( $list as $id => [ $callback ] ) {
			try {
				$panel = $callback( ...$args );
			} catch ( Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( sprintf( 'ZestCart panel %s/%s failed: %s', $slot, $id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
				continue;
			}
			if ( is_array( $panel ) && '' !== trim( (string) ( $panel['title'] ?? '' ) ) ) {
				$out[] = self::clean( (string) $id, $panel );
			}
		}
		return $out;
	}

	/**
	 * Keeps only the documented keys, as plain text (the admin escapes on display).
	 *
	 * @param string               $id    Panel id.
	 * @param array<string, mixed> $panel Panel.
	 * @return array<string, mixed>
	 */
	private static function clean( string $id, array $panel ): array {
		$text  = static fn( $v, int $max = 500 ): string => mb_substr( wp_strip_all_tags( (string) $v ), 0, $max );
		$url   = static fn( $v ): string => esc_url_raw( (string) $v, array( 'http', 'https' ) );
		$clean = array(
			'id'          => $id,
			'title'       => $text( $panel['title'], 120 ),
			'description' => $text( $panel['description'] ?? '' ),
			'text'        => $text( $panel['text'] ?? '', 2000 ),
			'badge'       => null,
			'rows'        => array(),
			'actions'     => array(),
		);
		if ( is_array( $panel['badge'] ?? null ) && '' !== (string) ( $panel['badge']['label'] ?? '' ) ) {
			$clean['badge'] = array(
				'label' => $text( $panel['badge']['label'], 60 ),
				'tone'  => in_array( $panel['badge']['tone'] ?? '', self::TONES, true ) ? $panel['badge']['tone'] : 'neutral',
			);
		}
		foreach ( array_slice( (array) ( $panel['rows'] ?? array() ), 0, 20 ) as $row ) {
			if ( is_array( $row ) ) {
				$clean['rows'][] = array(
					'label' => $text( $row['label'] ?? '', 80 ),
					'value' => $text( $row['value'] ?? '', 300 ),
					'url'   => $url( $row['url'] ?? '' ),
				);
			}
		}
		foreach ( array_slice( (array) ( $panel['actions'] ?? array() ), 0, 4 ) as $action ) {
			if ( ! is_array( $action ) || '' === (string) ( $action['label'] ?? '' ) ) {
				continue;
			}
			if ( ! empty( $action['rest'] ) && preg_match( '#^[a-z0-9-]+/v\d+/[A-Za-z0-9/_\-.]+$#', (string) $action['rest'] ) ) {
				$clean['actions'][] = array(
					'label'   => $text( $action['label'], 40 ),
					'rest'    => (string) $action['rest'],
					'method'  => in_array( strtoupper( (string) ( $action['method'] ?? 'POST' ) ), array( 'POST', 'PUT', 'DELETE' ), true ) ? strtoupper( (string) ( $action['method'] ?? 'POST' ) ) : 'POST',
					'confirm' => $text( $action['confirm'] ?? '', 200 ),
				);
			} elseif ( '' !== $url( $action['url'] ?? '' ) ) {
				$clean['actions'][] = array(
					'label' => $text( $action['label'], 40 ),
					'url'   => $url( $action['url'] ),
				);
			}
		}
		return $clean;
	}
}
