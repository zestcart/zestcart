<?php
/**
 * Product input validation.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Catalog;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Turns untrusted input (REST body) into a clean product array, or field errors.
 *
 * Error keys match the input paths the admin UI uses: `name`, `price`,
 * `variants.2.price`, `options.0.values`.
 */
final class ProductValidator {

	public const TYPES    = array( 'simple', 'variable', 'digital', 'external' );
	public const STATUSES = array( 'draft', 'active', 'archived' );

	/**
	 * Most option axes a variable product may have (Size × Colour × Material).
	 */
	private const MAX_OPTIONS = 3;

	/**
	 * Most variants per product, to keep the editor and the cart fast.
	 */
	private const MAX_VARIANTS = 100;

	/**
	 * Field errors collected during validation.
	 *
	 * @var array<string, string>
	 */
	private array $errors = array();

	/**
	 * Validates a full product payload.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>|WP_Error Clean product, or `zestcart_invalid_product` with data.fields.
	 */
	public function validate( array $input ) {
		$this->errors = array();

		$type = $this->enum( 'type', $input['type'] ?? 'simple', self::TYPES );

		$product = array(
			'type'                => $type,
			// Products with variants can be delivered as downloads instead of shipped.
			'digital'             => 'variable' === $type && ! empty( $input['digital'] ),
			'status'              => $this->enum( 'status', $input['status'] ?? 'draft', self::STATUSES ),
			'visibility'          => 'hidden' === ( $input['visibility'] ?? '' ) ? 'hidden' : 'visible',
			// A shipping class slug from Settings → Shipping, or '' for none.
			'shipping_class'      => \ZestCart\Shipping\ShippingClasses::exists( sanitize_key( (string) ( $input['shipping_class'] ?? '' ) ) ) ? sanitize_key( (string) $input['shipping_class'] ) : '',
			'name'                => $this->text( 'name', $input['name'] ?? '', 255, true ),
			'slug'                => sanitize_title( (string) ( $input['slug'] ?? '' ) ),
			'sku'                 => $this->sku( 'sku', $input['sku'] ?? null ),
			'description'         => wp_kses_post( (string) ( $input['description'] ?? '' ) ),
			'short_description'   => wp_kses_post( (string) ( $input['short_description'] ?? '' ) ),
			'price'               => $this->money( 'price', $input['price'] ?? null, 'variable' !== $type ),
			'compare_at_price'    => $this->money( 'compare_at_price', $input['compare_at_price'] ?? null, false ),
			// What the item costs the store, in the store currency; only used for profit reports.
			'cost_price'          => $this->money( 'cost_price', $input['cost_price'] ?? null, false ),
			'manage_stock'        => ! empty( $input['manage_stock'] ),
			'stock_quantity'      => $this->int_or_null( 'stock_quantity', $input['stock_quantity'] ?? null, null ),
			'stock_status'        => $this->enum( 'stock_status', $input['stock_status'] ?? 'in_stock', array( 'in_stock', 'out_of_stock', 'backorder' ) ),
			'allow_backorders'    => ! empty( $input['allow_backorders'] ),
			'low_stock_threshold' => $this->int_or_null( 'low_stock_threshold', $input['low_stock_threshold'] ?? null, 0 ),
			// Quantity rules: blank for none. Checked together below.
			'quantity_min'        => $this->int_or_null( 'quantity_min', $input['quantity_min'] ?? null, 1 ),
			'quantity_max'        => $this->int_or_null( 'quantity_max', $input['quantity_max'] ?? null, 1 ),
			'quantity_step'       => $this->int_or_null( 'quantity_step', $input['quantity_step'] ?? null, 1 ),
			'order_limits_exempt' => ! empty( $input['order_limits_exempt'] ),
			'weight'              => $this->decimal( 'weight', $input['weight'] ?? null ),
			'length'              => $this->decimal( 'length', $input['length'] ?? null ),
			'width'               => $this->decimal( 'width', $input['width'] ?? null ),
			'height'              => $this->decimal( 'height', $input['height'] ?? null ),
			'tax_class'           => $this->enum( 'tax_class', $input['tax_class'] ?? 'standard', \ZestCart\Tax\TaxService::CLASSES ),
			'image_id'            => $this->attachment( $input['image_id'] ?? null ),
			'gallery_ids'         => array_values( array_filter( array_map( array( $this, 'attachment' ), (array) ( $input['gallery_ids'] ?? array() ) ) ) ),
			'external_url'        => null,
			// Null when the input leaves categories out, so saving keeps the product's own.
			'category_ids'        => array_key_exists( 'category_ids', $input ) ? zestcart()->categories->clean_ids( $input['category_ids'] ) : null,
			// Tag names; null when left out, so saving keeps the product's own. New names become new tags.
			'tags'                => array_key_exists( 'tags', $input ) ? TagRepository::clean_names( $input['tags'] ) : null,
			// Brand ID, name or { id, name }; null when left out, so saving keeps the product's own.
			'brand'               => array_key_exists( 'brand', $input ) ? $input['brand'] : ( array_key_exists( 'brand_id', $input ) ? $input['brand_id'] : null ),
			// The product's own tabs [{title, content}]; null when left out, so saving keeps them.
			'tabs'                => array_key_exists( 'tabs', $input ) ? \ZestCart\Frontend\ProductPage::clean_tabs( $input['tabs'] ) : null,
			// Products picked to show under this one; null when left out, so saving keeps them.
			'related_ids'         => array_key_exists( 'related_ids', $input ) ? \ZestCart\Frontend\ProductPage::clean_ids( $input['related_ids'] ) : null,
			'options'             => array(),
			'variants'            => array(),
			'downloads'           => array(
				'files'       => array(),
				'limit'       => null,
				'expiry_days' => null,
			),
		);

		if ( 'digital' === $type || $product['digital'] ) {
			$product['downloads'] = Downloads::clean_settings( $input['downloads'] ?? array(), $this->errors );
		}
		$product['subscription'] = \ZestCart\Subscriptions\Plan::clean( $input['subscription'] ?? array(), $type, $this->errors );

		if ( null !== $product['compare_at_price'] && null !== $product['price'] && $product['compare_at_price'] <= $product['price'] ) {
			$this->errors['compare_at_price'] = __( 'Compare-at price must be higher than the price.', 'zestcart' );
		}

		if ( $product['manage_stock'] && null === $product['stock_quantity'] && 'variable' !== $type ) {
			$product['stock_quantity'] = 0;
		}

		$this->quantity_rules( '', $product, null );

		if ( 'external' === $type ) {
			$url = esc_url_raw( (string) ( $input['external_url'] ?? '' ), array( 'http', 'https' ) );
			if ( '' === $url ) {
				$this->errors['external_url'] = __( 'Enter the full link to where this product is sold.', 'zestcart' );
			}
			$product['external_url'] = $url;
			$product['manage_stock'] = false;
		}

		if ( 'variable' === $type ) {
			$product['options']  = $this->options( $input['options'] ?? array() );
			$product['variants'] = $this->variants( $input['variants'] ?? array(), $product['options'] );
			foreach ( $product['variants'] as $i => $variant ) {
				$this->quantity_rules( "variants.$i.", $product, $variant );
			}
			// Product-level stock fields are derived from variants.
			$product['manage_stock']   = false;
			$product['stock_quantity'] = null;
		}

		// Files kept for some options only: those options must still exist.
		if ( $product['digital'] ) {
			$labels = array_map( static fn( $v ) => implode( ' / ', array_values( (array) $v['attributes'] ) ), $product['variants'] );
			foreach ( $product['downloads']['files'] as $i => $file ) {
				if ( ! $file['variants'] ) {
					continue;
				}
				$keep = array_values( array_intersect( $file['variants'], $labels ) );
				if ( ! $keep ) {
					$this->errors[ "downloads.files.$i" ] = __( 'Choose which options get this file: the ones it had are gone.', 'zestcart' );
				}
				$product['downloads']['files'][ $i ]['variants'] = $keep;
			}
		} elseif ( 'digital' === $type ) {
			foreach ( $product['downloads']['files'] as $i => $file ) {
				$product['downloads']['files'][ $i ]['variants'] = array();
			}
		}

		if ( 'active' === $product['status'] && 'variable' === $type && array() === $product['variants'] && ! $this->has_error( 'variants' ) ) {
			$this->errors['variants'] = __( 'Add at least one variant before making this product active.', 'zestcart' );
		}

		/**
		 * Filters product validation errors. Add-ons with extra product fields validate them here.
		 *
		 * @param array<string, string> $errors  Errors keyed by input path.
		 * @param array                 $product Cleaned product.
		 * @param array                 $input   Raw input.
		 */
		$this->errors = (array) apply_filters( 'zestcart_product_validation_errors', $this->errors, $product, $input );

		if ( $this->errors ) {
			return new WP_Error(
				'zestcart_invalid_product',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $this->errors,
				)
			);
		}

		return $product;
	}

	/**
	 * Whether a field already has an error.
	 *
	 * @param string $field Field key.
	 */
	private function has_error( string $field ): bool {
		return isset( $this->errors[ $field ] );
	}

	/**
	 * Option axes: [ { name: "Size", values: ["S","M"] } ].
	 *
	 * @param mixed $raw Raw options.
	 * @return array<int, array{name: string, values: array<int, string>}>
	 */
	private function options( $raw ): array {
		$options = array();
		$names   = array();
		foreach ( array_values( (array) $raw ) as $i => $opt ) {
			$opt  = (array) $opt;
			$name = trim( sanitize_text_field( (string) ( $opt['name'] ?? '' ) ) );
			if ( '' === $name ) {
				$this->errors[ "options.$i.name" ] = __( 'Name this option, for example Size or Colour.', 'zestcart' );
				continue;
			}
			if ( in_array( mb_strtolower( $name ), $names, true ) ) {
				$this->errors[ "options.$i.name" ] = __( 'Each option needs a different name.', 'zestcart' );
				continue;
			}
			$values = array();
			foreach ( (array) ( $opt['values'] ?? array() ) as $value ) {
				$value = trim( sanitize_text_field( (string) $value ) );
				if ( '' !== $value && ! in_array( $value, $values, true ) ) {
					$values[] = mb_substr( $value, 0, 100 );
				}
			}
			if ( array() === $values ) {
				$this->errors[ "options.$i.values" ] = __( 'Add at least one value.', 'zestcart' );
				continue;
			}
			$names[]   = mb_strtolower( $name );
			$options[] = array(
				'name'   => mb_substr( $name, 0, 50 ),
				'values' => $values,
			);
		}
		if ( count( $options ) > self::MAX_OPTIONS ) {
			/* translators: %d: maximum number of options. */
			$this->errors['options'] = sprintf( __( 'Use at most %d options.', 'zestcart' ), self::MAX_OPTIONS );
		}
		return $options;
	}

	/**
	 * Variants: each has attributes matching the options, its own price, SKU and stock.
	 *
	 * @param mixed                                                       $raw     Raw variants.
	 * @param array<int, array{name: string, values: array<int, string>}> $options Clean options.
	 * @return array<int, array<string, mixed>>
	 */
	private function variants( $raw, array $options ): array {
		$raw = array_values( (array) $raw );
		if ( count( $raw ) > self::MAX_VARIANTS ) {
			/* translators: %d: maximum number of variants. */
			$this->errors['variants'] = sprintf( __( 'A product can have at most %d variants.', 'zestcart' ), self::MAX_VARIANTS );
			return array();
		}

		$variants = array();
		$seen     = array();
		foreach ( $raw as $i => $v ) {
			$v     = (array) $v;
			$attrs = array();
			foreach ( $options as $opt ) {
				$value = (string) ( ( (array) ( $v['attributes'] ?? array() ) )[ $opt['name'] ] ?? '' );
				if ( ! in_array( $value, $opt['values'], true ) ) {
					/* translators: %s: option name, e.g. Size. */
					$this->errors[ "variants.$i.attributes" ] = sprintf( __( 'Choose a %s for this variant.', 'zestcart' ), $opt['name'] );
					continue 2;
				}
				$attrs[ $opt['name'] ] = $value;
			}
			$key = wp_json_encode( $attrs );
			if ( isset( $seen[ $key ] ) ) {
				$this->errors[ "variants.$i.attributes" ] = __( 'This combination is already listed.', 'zestcart' );
				continue;
			}
			$seen[ $key ] = true;

			$manage = ! empty( $v['manage_stock'] );
			$qty    = $this->int_or_null( "variants.$i.stock_quantity", $v['stock_quantity'] ?? null, null );

			$variants[] = array(
				'id'               => isset( $v['id'] ) ? absint( $v['id'] ) : 0,
				'attributes'       => $attrs,
				'sku'              => $this->sku( "variants.$i.sku", $v['sku'] ?? null ),
				'price'            => $this->money( "variants.$i.price", $v['price'] ?? null, true ),
				'compare_at_price' => $this->money( "variants.$i.compare_at_price", $v['compare_at_price'] ?? null, false ),
				'cost_price'       => $this->money( "variants.$i.cost_price", $v['cost_price'] ?? null, false ),
				'manage_stock'     => $manage,
				'stock_quantity'   => $manage ? ( $qty ?? 0 ) : null,
				'stock_status'     => $this->enum( "variants.$i.stock_status", $v['stock_status'] ?? 'in_stock', array( 'in_stock', 'out_of_stock', 'backorder' ) ),
				'weight'           => $this->decimal( "variants.$i.weight", $v['weight'] ?? null ),
				'image_id'         => $this->attachment( $v['image_id'] ?? null ),
				// Blank: the product's own rule.
				'quantity_min'     => $this->int_or_null( "variants.$i.quantity_min", $v['quantity_min'] ?? null, 1 ),
				'quantity_max'     => $this->int_or_null( "variants.$i.quantity_max", $v['quantity_max'] ?? null, 1 ),
				'quantity_step'    => $this->int_or_null( "variants.$i.quantity_step", $v['quantity_step'] ?? null, 1 ),
			);
		}
		return $variants;
	}

	/**
	 * Checks that quantity rules fit together: the minimum and maximum are multiples of the pack
	 * size, and the minimum isn't above the maximum. A variant is checked with the product's rules
	 * filling in what it leaves blank.
	 *
	 * @param string                    $prefix  Error key prefix, e.g. "variants.2.".
	 * @param array<string, mixed>      $product Clean product.
	 * @param array<string, mixed>|null $variant Clean variant.
	 */
	private function quantity_rules( string $prefix, array $product, ?array $variant ): void {
		$own = $variant ?? $product;
		if ( $variant && null === $variant['quantity_min'] && null === $variant['quantity_max'] && null === $variant['quantity_step'] ) {
			return; // Same rules as the product, already checked.
		}
		$pick = static fn( string $f ) => $variant[ $f ] ?? $product[ $f ] ?? null;
		$min  = $pick( 'quantity_min' );
		$max  = $pick( 'quantity_max' );
		$step = $pick( 'quantity_step' );
		if ( isset( $this->errors[ $prefix . 'quantity_min' ] ) || isset( $this->errors[ $prefix . 'quantity_max' ] ) || isset( $this->errors[ $prefix . 'quantity_step' ] ) ) {
			return;
		}
		// Blame the field this product or variant set itself; a variant's inherited value isn't its own.
		$field = static fn( string $f ) => $prefix . ( null !== ( $own[ $f ] ?? null ) ? $f : ( null !== ( $own['quantity_step'] ?? null ) ? 'quantity_step' : $f ) );
		if ( null !== $min && null !== $max && $min > $max ) {
			$this->errors[ $field( 'quantity_max' ) ] = __( 'The maximum can’t be below the minimum.', 'zestcart' );
			return;
		}
		if ( null !== $step && $step > 1 ) {
			if ( null !== $min && 0 !== $min % $step ) {
				/* translators: %d: pack size. */
				$this->errors[ $field( 'quantity_min' ) ] = sprintf( __( 'Use a multiple of the pack size (%d).', 'zestcart' ), $step );
			} elseif ( null !== $max && 0 !== $max % $step ) {
				/* translators: %d: pack size. */
				$this->errors[ $field( 'quantity_max' ) ] = sprintf( __( 'Use a multiple of the pack size (%d).', 'zestcart' ), $step );
			}
		}
	}

	/**
	 * Required/optional plain text.
	 *
	 * @param string $field    Field key.
	 * @param mixed  $value    Raw value.
	 * @param int    $max      Max length.
	 * @param bool   $required Whether empty is an error.
	 */
	private function text( string $field, $value, int $max, bool $required ): string {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( $required && '' === $value ) {
			$this->errors[ $field ] = __( 'This field is required.', 'zestcart' );
		}
		return mb_substr( $value, 0, $max );
	}

	/**
	 * Value from a fixed list.
	 *
	 * @param string             $field   Field key.
	 * @param mixed              $value   Raw value.
	 * @param array<int, string> $allowed Allowed values.
	 */
	private function enum( string $field, $value, array $allowed ): string {
		$value = (string) $value;
		if ( ! in_array( $value, $allowed, true ) ) {
			$this->errors[ $field ] = __( 'Choose one of the listed options.', 'zestcart' );
			return $allowed[0];
		}
		return $value;
	}

	/**
	 * SKU: optional, trimmed, max 100 chars, no spaces.
	 *
	 * @param string $field Field key.
	 * @param mixed  $value Raw value.
	 */
	private function sku( string $field, $value ): ?string {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $value ) {
			return null;
		}
		if ( preg_match( '/\s/', $value ) ) {
			$this->errors[ $field ] = __( 'SKUs can’t contain spaces.', 'zestcart' );
		}
		return mb_substr( $value, 0, 100 );
	}

	/**
	 * Money in minor units (non-negative integer).
	 *
	 * @param string $field    Field key.
	 * @param mixed  $value    Raw value.
	 * @param bool   $required Whether null is an error.
	 */
	private function money( string $field, $value, bool $required ): ?int {
		if ( null === $value || '' === $value ) {
			if ( $required ) {
				$this->errors[ $field ] = __( 'Enter a price.', 'zestcart' );
			}
			return null;
		}
		if ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < 0 ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "12.0" is fine, "12.5" minor units is not.
			$this->errors[ $field ] = __( 'Enter a valid amount.', 'zestcart' );
			return null;
		}
		return (int) $value;
	}

	/**
	 * Integer or null.
	 *
	 * @param string   $field Field key.
	 * @param mixed    $value Raw value.
	 * @param int|null $min   Minimum allowed value.
	 */
	private function int_or_null( string $field, $value, ?int $min ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (int) $value != $value ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
			$this->errors[ $field ] = __( 'Enter a whole number.', 'zestcart' );
			return null;
		}
		$int = (int) $value;
		if ( null !== $min && $int < $min ) {
			/* translators: %d: minimum value. */
			$this->errors[ $field ] = sprintf( __( 'Must be %d or more.', 'zestcart' ), $min );
		}
		return $int;
	}

	/**
	 * Non-negative decimal (weight, dimensions) or null.
	 *
	 * @param string $field Field key.
	 * @param mixed  $value Raw value.
	 */
	private function decimal( string $field, $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (float) $value < 0 ) {
			$this->errors[ $field ] = __( 'Enter a number of 0 or more.', 'zestcart' );
			return null;
		}
		return number_format( (float) $value, 3, '.', '' );
	}

	/**
	 * Attachment ID that exists and is an image, else null.
	 *
	 * @param mixed $value Raw value.
	 */
	private function attachment( $value ): ?int {
		$id = absint( $value );
		return ( $id && wp_attachment_is_image( $id ) ) ? $id : null;
	}
}
