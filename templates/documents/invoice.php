<?php
/**
 * Invoice (PDF). Copy to {your-theme}/zestcart/documents/invoice.php to change it.
 *
 * Variables: $order, $invoice {number, date}, $settings (invoice settings), $seller {name, email,
 * address[], tax_id}, $buyer_tax, and helpers $money( minor ), $date( iso ), $country( code ).
 *
 * @package ZestCart
 */

defined( 'ABSPATH' ) || exit;

$zestcart_india     = 'IN' === zestcart()->settings->get( 'store_country' );
$zestcart_doc_title = $zestcart_india && $seller['tax_id'] ? __( 'Tax invoice', 'zestcart' ) : __( 'Invoice', 'zestcart' );
$zestcart_billing   = (array) $order['billing'];
$zestcart_ship      = $order['shipping'] ? (array) $order['shipping'] : null;
$zestcart_address   = static function ( array $a ) use ( $country ): array {
	return array_values(
		array_filter(
			array(
				trim( ( $a['first_name'] ?? '' ) . ' ' . ( $a['last_name'] ?? '' ) ),
				$a['company'] ?? '',
				$a['line1'] ?? '',
				$a['line2'] ?? '',
				trim( ( $a['city'] ?? '' ) . ' ' . ( $a['postcode'] ?? '' ) ),
				trim( ( \ZestCart\Support\Address::states()[ $a['country'] ?? '' ][ $a['state'] ?? '' ] ?? ( $a['state'] ?? '' ) ) . ', ' . $country( (string) ( $a['country'] ?? '' ) ), ', ' ),
			)
		)
	);
};
$zestcart_supply_to = $zestcart_ship ?? $zestcart_billing;
// One block when the delivery address is the billing address.
$zestcart_same_addr = $zestcart_ship && $zestcart_address( $zestcart_ship ) === $zestcart_address( $zestcart_billing );
$zestcart_gateway   = zestcart()->gateways->get( (string) $order['payment_method'] );
?>
<!doctype html>
<html><head><meta charset="utf-8"><?php require \ZestCart\Support\Templates::locate( 'documents/_styles.php' ); ?></head>
<body>
<table class="top">
	<tr>
		<td>
			<h1><?php echo esc_html( $seller['name'] ); ?></h1>
			<?php foreach ( $seller['address'] as $zestcart_line ) : ?>
				<div><?php echo esc_html( $zestcart_line ); ?></div>
			<?php endforeach; ?>
			<div class="muted"><?php echo esc_html( $seller['email'] ); ?></div>
			<?php if ( $seller['tax_id'] ) : ?>
				<div><strong><?php echo esc_html( $settings['tax_id_label'] ); ?>:</strong> <?php echo esc_html( $seller['tax_id'] ); ?></div>
			<?php endif; ?>
		</td>
		<td class="right" style="width: 42%;">
			<h1><?php echo esc_html( $zestcart_doc_title ); ?></h1>
			<table class="meta" style="width: auto; margin-left: auto;">
				<tr><td><?php esc_html_e( 'Invoice no.', 'zestcart' ); ?></td><td class="right"><strong><?php echo esc_html( $invoice['number'] ?? '—' ); ?></strong></td></tr>
				<tr><td><?php esc_html_e( 'Invoice date', 'zestcart' ); ?></td><td class="right"><?php echo esc_html( $date( $invoice['date'] ?? null ) ); ?></td></tr>
				<tr><td><?php esc_html_e( 'Order no.', 'zestcart' ); ?></td><td class="right">#<?php echo esc_html( $order['number'] ); ?></td></tr>
				<tr><td><?php esc_html_e( 'Order date', 'zestcart' ); ?></td><td class="right"><?php echo esc_html( $date( $order['created_at'] ) ); ?></td></tr>
				<?php if ( $zestcart_india && '' !== (string) ( $zestcart_supply_to['state'] ?? '' ) ) : ?>
					<tr><td><?php esc_html_e( 'Place of supply', 'zestcart' ); ?></td><td class="right"><?php echo esc_html( \ZestCart\Support\Address::states()['IN'][ $zestcart_supply_to['state'] ] ?? $zestcart_supply_to['state'] ); ?></td></tr>
				<?php endif; ?>
			</table>
		</td>
	</tr>
</table>

<table class="parties">
	<tr>
		<td>
			<h2><?php echo esc_html( $zestcart_same_addr ? __( 'Bill and ship to', 'zestcart' ) : __( 'Bill to', 'zestcart' ) ); ?></h2>
			<?php foreach ( $zestcart_address( $zestcart_billing ) as $zestcart_line ) : ?>
				<div><?php echo esc_html( $zestcart_line ); ?></div>
			<?php endforeach; ?>
			<div class="muted"><?php echo esc_html( $order['email'] ); ?></div>
			<?php if ( '' !== $buyer_tax ) : ?>
				<div><strong><?php echo esc_html( $settings['tax_id_label'] ); ?>:</strong> <?php echo esc_html( $buyer_tax ); ?></div>
			<?php endif; ?>
		</td>
		<?php if ( $zestcart_ship && ! $zestcart_same_addr ) : ?>
			<td>
				<h2><?php esc_html_e( 'Ship to', 'zestcart' ); ?></h2>
				<?php foreach ( $zestcart_address( $zestcart_ship ) as $zestcart_line ) : ?>
					<div><?php echo esc_html( $zestcart_line ); ?></div>
				<?php endforeach; ?>
			</td>
		<?php endif; ?>
	</tr>
</table>

<table class="items">
	<thead>
		<tr>
			<th style="width: 4%;">#</th>
			<th><?php esc_html_e( 'Item', 'zestcart' ); ?></th>
			<th class="num"><?php esc_html_e( 'Qty', 'zestcart' ); ?></th>
			<th class="num"><?php esc_html_e( 'Unit price', 'zestcart' ); ?></th>
			<?php if ( (int) $order['discount_total'] > 0 ) : ?>
				<th class="num"><?php esc_html_e( 'Discount', 'zestcart' ); ?></th>
			<?php endif; ?>
			<th class="num"><?php esc_html_e( 'Amount', 'zestcart' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $order['items'] as $zestcart_i => $zestcart_item ) : ?>
			<tr>
				<td><?php echo (int) $zestcart_i + 1; ?></td>
				<td>
					<?php echo esc_html( $zestcart_item['name'] ); ?>
					<?php if ( '' !== (string) $zestcart_item['variant_label'] ) : ?>
						<div class="muted"><?php echo esc_html( $zestcart_item['variant_label'] ); ?></div>
					<?php endif; ?>
					<?php if ( '' !== (string) $zestcart_item['sku'] ) : ?>
						<div class="muted"><?php echo esc_html( sprintf( /* translators: %s: SKU. */ __( 'SKU %s', 'zestcart' ), $zestcart_item['sku'] ) ); ?></div>
					<?php endif; ?>
				</td>
				<td class="num"><?php echo (int) $zestcart_item['quantity']; ?></td>
				<td class="num"><?php echo esc_html( $money( (int) $zestcart_item['unit_price'] ) ); ?></td>
				<?php if ( (int) $order['discount_total'] > 0 ) : ?>
					<td class="num"><?php echo (int) $zestcart_item['discount'] ? '−' . esc_html( $money( (int) $zestcart_item['discount'] ) ) : '—'; ?></td>
				<?php endif; ?>
				<td class="num"><?php echo esc_html( $money( (int) $zestcart_item['total'] ) ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<table class="totals">
	<tr><td class="muted"><?php esc_html_e( 'Subtotal', 'zestcart' ); ?></td><td class="right"><?php echo esc_html( $money( (int) $order['subtotal'] - (int) $order['discount_total'] ) ); ?></td></tr>
	<?php if ( $order['shipping'] ) : ?>
		<tr><td class="muted"><?php echo esc_html( '' !== (string) $order['shipping_method'] ? $order['shipping_method'] : __( 'Delivery', 'zestcart' ) ); ?></td><td class="right"><?php echo esc_html( $order['shipping_total'] ? $money( (int) $order['shipping_total'] ) : __( 'Free', 'zestcart' ) ); ?></td></tr>
	<?php endif; ?>
	<?php foreach ( (array) $order['tax_lines'] as $zestcart_t ) : ?>
		<tr><td class="muted"><?php echo esc_html( sprintf( '%s (%s%%)', $zestcart_t['name'], rtrim( rtrim( number_format( (float) $zestcart_t['rate'], 4, '.', '' ), '0' ), '.' ) ) ); ?></td><td class="right"><?php echo esc_html( $money( (int) $zestcart_t['amount'] ) ); ?></td></tr>
	<?php endforeach; ?>
	<tr class="grand"><td><?php esc_html_e( 'Total', 'zestcart' ); ?></td><td class="right"><?php echo esc_html( $money( (int) $order['total'] ) ); ?></td></tr>
	<?php if ( (int) $order['refunded_total'] > 0 ) : ?>
		<tr><td class="muted"><?php esc_html_e( 'Refunded', 'zestcart' ); ?></td><td class="right">−<?php echo esc_html( $money( (int) $order['refunded_total'] ) ); ?></td></tr>
	<?php endif; ?>
	<?php if ( zestcart()->settings->get( 'prices_include_tax' ) && (int) $order['tax_total'] > 0 ) : ?>
		<tr><td colspan="2" class="right muted"><?php echo esc_html( sprintf( /* translators: %s: tax amount. */ __( 'Prices include %s tax.', 'zestcart' ), $money( (int) $order['tax_total'] ) ) ); ?></td></tr>
	<?php endif; ?>
</table>

<p style="margin-top: 14px;">
	<?php if ( $order['paid_at'] ) : ?>
		<span class="badge"><?php esc_html_e( 'PAID', 'zestcart' ); ?></span>
		<?php echo esc_html( sprintf( /* translators: 1: payment method, 2: date. */ __( '%1$s on %2$s', 'zestcart' ), $zestcart_gateway ? $zestcart_gateway->title() : (string) $order['payment_method'], $date( $order['paid_at'] ) ) ); ?>
	<?php elseif ( $zestcart_gateway ) : ?>
		<?php echo esc_html( sprintf( /* translators: %s: payment method. */ __( 'Payment: %s', 'zestcart' ), $zestcart_gateway->title() ) ); ?>
	<?php endif; ?>
</p>

<?php if ( '' !== trim( (string) $settings['notes'] ) ) : ?>
	<div class="notes"><?php echo nl2br( esc_html( $settings['notes'] ) ); ?></div>
<?php endif; ?>
</body></html>
