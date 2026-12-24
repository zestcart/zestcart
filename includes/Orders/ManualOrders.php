<?php
/**
 * Orders created by the store team.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Orders;

use WP_Error;
use ZestCart\Catalog\Purchasable;
use ZestCart\Customers\CustomerRepository;
use ZestCart\Support\Address;
use ZestCart\Tax\TaxService;

defined( 'ABSPATH' ) || exit;

/**
 * Phone, WhatsApp and in-person sales: the team picks a customer and products,
 * may change prices, adds delivery and a discount, and chooses whether the order
 * is already paid or should be paid online through a payment link.
 *
 * Totals follow the same rules as checkout: discount before tax, tax from the
 * delivery (or billing) address, prices with or without tax per the store setting.
 */
final class ManualOrders {

	private const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'line1', 'line2', 'city', 'state', 'postcode', 'country', 'phone' );

	public const STATUSES = array( 'pending', 'processing', 'on-hold', 'completed' );

	/**
	 * Orders.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * Customers.
	 *
	 * @var CustomerRepository
	 */
	private CustomerRepository $customers;

	/**
	 * Line resolver.
	 *
	 * @var Purchasable
	 */
	private Purchasable $purchasable;

	/**
	 * Tax.
	 *
	 * @var TaxService
	 */
	private TaxService $tax;

	/**
	 * Constructor.
	 *
	 * @param OrderRepository    $orders      Orders.
	 * @param CustomerRepository $customers   Customers.
	 * @param Purchasable        $purchasable Line resolver.
	 * @param TaxService         $tax         Tax.
	 */
	public function __construct( OrderRepository $orders, CustomerRepository $customers, Purchasable $purchasable, TaxService $tax ) {
		$this->orders      = $orders;
		$this->customers   = $customers;
		$this->purchasable = $purchasable;
		$this->tax         = $tax;
	}

	/**
	 * Works out lines and totals without saving (for the live summary while editing).
	 *
	 * @param array<string, mixed> $input See create().
	 * @return array<string, mixed> lines, totals, tax_lines, errors (field => message).
	 */
	public function quote( array $input ): array {
		$errors   = array();
		$currency = (string) zestcart()->settings->get( 'currency' );
		$lines    = array();

		foreach ( array_values( (array) ( $input['items'] ?? array() ) ) as $i => $item ) {
			$qty  = (int) ( $item['quantity'] ?? 1 );
			$line = $this->purchasable->resolve( (int) ( $item['product_id'] ?? 0 ), empty( $item['variant_id'] ) ? null : (int) $item['variant_id'] );
			if ( $line['error'] ) {
				$errors[ "items.$i" ] = $line['error'];
				continue;
			}
			if ( $qty < 1 || $qty > 9999 ) {
				$errors[ "items.$i.quantity" ] = __( 'Enter a quantity of at least 1.', 'zestcart' );
				continue;
			}
			if ( null !== $line['max_quantity'] && $qty > $line['max_quantity'] ) {
				/* translators: %d: units in stock. */
				$errors[ "items.$i.quantity" ] = sprintf( _n( 'Only %d in stock.', 'Only %d in stock.', (int) $line['max_quantity'], 'zestcart' ), (int) $line['max_quantity'] );
			}
			$price = $line['unit_price'];
			if ( isset( $item['unit_price'] ) && '' !== $item['unit_price'] ) {
				if ( ! is_numeric( $item['unit_price'] ) || (int) $item['unit_price'] < 0 ) {
					$errors[ "items.$i.unit_price" ] = __( 'Enter a price of 0 or more.', 'zestcart' );
				} else {
					$price = (int) $item['unit_price'];
				}
			}
			$lines[] = array(
				'key'            => 'm' . $i,
				'product_id'     => $line['product_id'],
				'variant_id'     => $line['variant_id'],
				'name'           => $line['name'],
				'variant_label'  => $line['variant_label'],
				'sku'            => $line['sku'],
				'image'          => $line['image'],
				'quantity'       => $qty,
				'unit_price'     => $price,
				'list_price'     => $line['unit_price'],
				'line_total'     => $price * $qty,
				'needs_shipping' => $line['needs_shipping'],
				'tax_class'      => $line['tax_class'],
				'discount'       => 0,
				'tax'            => 0,
			);
		}
		if ( ! $lines && ! isset( $errors['items'] ) && ! array_filter( array_keys( $errors ), static fn( $k ) => str_starts_with( $k, 'items.' ) ) ) {
			$errors['items'] = __( 'Add at least one product.', 'zestcart' );
		}

		$subtotal = (int) array_sum( array_column( $lines, 'line_total' ) );
		$discount = max( 0, (int) ( $input['discount'] ?? 0 ) );
		if ( $discount > $subtotal ) {
			$errors['discount'] = __( 'The discount can’t be more than the subtotal.', 'zestcart' );
			$discount           = $subtotal;
		}
		// Spread the discount across lines by value (the last line takes the remainder), as fixed-cart coupons do.
		$given = 0;
		foreach ( $lines as $i => $l ) {
			$share                   = count( $lines ) - 1 === $i ? $discount - $given : ( $subtotal ? (int) floor( $discount * $l['line_total'] / $subtotal ) : 0 );
			$lines[ $i ]['discount'] = $share;
			$given                  += $share;
		}

		$shipping_cost = max( 0, (int) ( $input['shipping']['cost'] ?? 0 ) );
		$billing       = $this->address( (array) ( $input['billing'] ?? array() ) );
		$shipping_addr = ! empty( $input['ship_to_billing'] ) || empty( $input['shipping_address'] ) ? $billing : $this->address( (array) $input['shipping_address'] );
		$destination   = Address::destination( $shipping_addr );
		$inclusive     = (bool) zestcart()->settings->get( 'prices_include_tax' );

		$tax = array(
			'lines'     => array(),
			'shipping'  => 0,
			'total'     => 0,
			'breakdown' => array(),
		);
		if ( ! empty( $input['apply_tax'] ) && '' !== $destination['country'] ) {
			$tax = $this->tax->calculate(
				array_map(
					static fn( $l ) => array(
						'key'       => $l['key'],
						'amount'    => $l['line_total'] - $l['discount'],
						'tax_class' => $l['tax_class'],
					),
					$lines
				),
				$shipping_cost,
				$destination,
				$inclusive
			);
		}
		foreach ( $lines as $i => $l ) {
			$lines[ $i ]['tax'] = (int) ( $tax['lines'][ $l['key'] ] ?? 0 );
		}

		return array(
			'lines'     => $lines,
			'currency'  => $currency,
			'totals'    => array(
				'subtotal'     => $subtotal,
				'discount'     => $discount,
				'shipping'     => $shipping_cost,
				'shipping_tax' => (int) $tax['shipping'],
				'tax'          => (int) $tax['total'],
				'total'        => $subtotal - $discount + $shipping_cost + ( $inclusive ? 0 : (int) $tax['total'] ),
			),
			'tax_lines' => $tax['breakdown'],
			'inclusive' => $inclusive,
			'billing'   => $billing,
			'shipping'  => $shipping_addr,
			'errors'    => $errors,
		);
	}

	/**
	 * Creates the order.
	 *
	 * @param array<string, mixed> $input email, billing{}, ship_to_billing, shipping_address{}, items[{product_id, variant_id?, quantity, unit_price?}],
	 *                                    shipping{label, cost}, discount, apply_tax, status, payment_method, customer_note, send_payment_link.
	 * @return array<string, mixed>|WP_Error The order.
	 */
	public function create( array $input ) {
		$quote  = $this->quote( $input );
		$errors = $quote['errors'];
		$email  = strtolower( sanitize_email( (string) ( $input['email'] ?? '' ) ) );
		if ( ! is_email( $email ) ) {
			$errors['email'] = __( 'Enter the customer’s email address.', 'zestcart' );
		}
		foreach ( array( 'first_name', 'last_name', 'country' ) as $f ) {
			if ( '' === $quote['billing'][ $f ] ) {
				$errors[ "billing.$f" ] = __( 'This field is required.', 'zestcart' );
			}
		}
		$status = (string) ( $input['status'] ?? 'pending' );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			$errors['status'] = __( 'Choose a status.', 'zestcart' );
		}
		$method = sanitize_key( (string) ( $input['payment_method'] ?? '' ) );
		if ( '' !== $method && 'manual' !== $method && ! zestcart()->gateways->get( $method ) ) {
			$errors['payment_method'] = __( 'Choose a payment method.', 'zestcart' );
		}
		$needs_shipping = in_array( true, array_column( $quote['lines'], 'needs_shipping' ), true );
		if ( $needs_shipping ) {
			foreach ( array( 'line1', 'city', 'postcode' ) as $f ) {
				if ( '' === $quote['shipping'][ $f ] ) {
					$errors[ ( ! empty( $input['ship_to_billing'] ) || empty( $input['shipping_address'] ) ? 'billing' : 'shipping_address' ) . ".$f" ] = __( 'This field is required.', 'zestcart' );
				}
			}
		}
		if ( $errors ) {
			return new WP_Error(
				'zestcart_invalid_order',
				__( 'Some fields need fixing.', 'zestcart' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		$billing     = $quote['billing'];
		$customer_id = $this->customers->upsert(
			$email,
			array(
				'first_name' => $billing['first_name'],
				'last_name'  => $billing['last_name'],
				'phone'      => $billing['phone'],
				'billing'    => $billing,
				'shipping'   => $needs_shipping ? $quote['shipping'] : array(),
			)
		);
		$addresses   = array( 'billing' => $billing + array( 'email' => $email ) );
		if ( $needs_shipping ) {
			$addresses['shipping'] = $quote['shipping'];
		}

		$label = trim( sanitize_text_field( (string) ( $input['shipping']['label'] ?? '' ) ) );
		$order = $this->orders->create(
			array(
				'customer_id'     => $customer_id,
				'email'           => $email,
				'currency'        => $quote['currency'],
				'totals'          => $quote['totals'],
				'payment_method'  => 'manual' === $method ? '' : $method,
				'shipping_method' => $needs_shipping ? ( '' !== $label ? $label : __( 'Delivery', 'zestcart' ) ) : '',
				'tax_lines'       => $quote['tax_lines'],
				'customer_note'   => sanitize_textarea_field( (string) ( $input['customer_note'] ?? '' ) ),
				'created_via'     => 'admin',
			),
			$quote['lines'],
			$addresses
		);
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$user = wp_get_current_user();
		$this->orders->add_note(
			(int) $order['id'],
			/* translators: %s: staff member. */
			sprintf( __( 'Created by %s in the admin.', 'zestcart' ), $user->display_name ),
			false,
			$user->ID ? (int) $user->ID : null
		);
		foreach ( $quote['lines'] as $l ) {
			if ( $l['unit_price'] !== $l['list_price'] ) {
				$this->orders->add_note(
					(int) $order['id'],
					/* translators: 1: product, 2: new price, 3: catalogue price. */
					sprintf( __( 'Price of %1$s set to %2$s (catalogue price %3$s).', 'zestcart' ), $l['name'], \ZestCart\Support\Money::format( $l['unit_price'], $quote['currency'] ), \ZestCart\Support\Money::format( $l['list_price'], $quote['currency'] ) )
				);
			}
		}

		if ( 'pending' !== $status ) {
			$step = 'completed' === $status ? array( 'processing', 'completed' ) : array( $status );
			foreach ( $step as $s ) {
				$moved = $this->orders->set_status( (int) $order['id'], $s );
				if ( is_wp_error( $moved ) ) {
					return $moved;
				}
			}
		} elseif ( ! empty( $input['send_payment_link'] ) ) {
			zestcart()->emails->queue( 'payment_request', (int) $order['id'] );
		}

		/**
		 * Fires after the team creates an order in the admin.
		 *
		 * @param array $order The order.
		 */
		do_action( 'zestcart_manual_order_created', $order );
		return (array) $this->orders->find( (int) $order['id'] );
	}

	/**
	 * Cleans an address.
	 *
	 * @param array<string, mixed> $raw Raw.
	 * @return array<string, string>
	 */
	private function address( array $raw ): array {
		$clean = array();
		foreach ( self::ADDRESS_FIELDS as $f ) {
			$v           = trim( sanitize_text_field( (string) ( $raw[ $f ] ?? '' ) ) );
			$clean[ $f ] = mb_substr( 'country' === $f ? strtoupper( $v ) : $v, 0, in_array( $f, array( 'line1', 'line2' ), true ) ? 255 : 100 );
		}
		return $clean;
	}
}
