<?php
/**
 * Packing slip (PDF). Copy to {your-theme}/zestcart/documents/packing-slip.php to change it.
 *
 * Variables: as invoice.php.
 *
 * @package ZestCart
 */

defined( 'ABSPATH' ) || exit;

$zestcart_to = $order['shipping'] ? (array) $order['shipping'] : (array) $order['billing'];
?>
<!doctype html>
<html><head><meta charset="utf-8"><?php require \ZestCart\Support\Templates::locate( 'documents/_styles.php' ); ?></head>
<body>
<table class="top">
	<tr>
		<td>
			<h1><?php echo esc_html( $seller['name'] ); ?></h1>
			<?php foreach ( $seller['address'] as $zestcart_line ) : ?>
				<div class="muted"><?php echo esc_html( $zestcart_line ); ?></div>
			<?php endforeach; ?>
		</td>
		<td class="right" style="width: 42%;">
			<h1><?php esc_html_e( 'Packing slip', 'zestcart' ); ?></h1>
			<table class="meta" style="width: auto; margin-left: auto;">
				<tr><td><?php esc_html_e( 'Order no.', 'zestcart' ); ?></td><td class="right"><strong>#<?php echo esc_html( $order['number'] ); ?></strong></td></tr>
				<tr><td><?php esc_html_e( 'Order date', 'zestcart' ); ?></td><td class="right"><?php echo esc_html( $date( $order['created_at'] ) ); ?></td></tr>
				<?php if ( $order['shipping_method'] ) : ?>
					<tr><td><?php esc_html_e( 'Delivery', 'zestcart' ); ?></td><td class="right"><?php echo esc_html( $order['shipping_method'] ); ?></td></tr>
				<?php endif; ?>
			</table>
		</td>
	</tr>
</table>

<table class="parties">
	<tr>
		<td>
			<h2><?php esc_html_e( 'Deliver to', 'zestcart' ); ?></h2>
			<div style="font-size: 12px;">
				<strong><?php echo esc_html( trim( ( $zestcart_to['first_name'] ?? '' ) . ' ' . ( $zestcart_to['last_name'] ?? '' ) ) ); ?></strong><br>
				<?php
				foreach ( array_filter( array( $zestcart_to['company'] ?? '', $zestcart_to['line1'] ?? '', $zestcart_to['line2'] ?? '', trim( ( $zestcart_to['city'] ?? '' ) . ' ' . ( $zestcart_to['postcode'] ?? '' ) ), trim( ( \ZestCart\Support\Address::states()[ $zestcart_to['country'] ?? '' ][ $zestcart_to['state'] ?? '' ] ?? ( $zestcart_to['state'] ?? '' ) ) . ', ' . $country( (string) ( $zestcart_to['country'] ?? '' ) ), ', ' ) ) ) as $zestcart_line ) {
					echo esc_html( $zestcart_line ) . '<br>';
				}
				?>
				<?php if ( ! empty( $order['billing']['phone'] ) ) : ?>
					<?php echo esc_html( $order['billing']['phone'] ); ?>
				<?php endif; ?>
			</div>
		</td>
	</tr>
</table>

<table class="items">
	<thead>
		<tr>
			<th style="width: 6%;">✓</th>
			<th><?php esc_html_e( 'Item', 'zestcart' ); ?></th>
			<th><?php esc_html_e( 'SKU', 'zestcart' ); ?></th>
			<th class="num"><?php esc_html_e( 'Qty', 'zestcart' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $order['items'] as $zestcart_item ) : ?>
			<tr>
				<td>☐</td>
				<td><?php echo esc_html( $zestcart_item['name'] ); ?><?php echo '' !== (string) $zestcart_item['variant_label'] ? '<div class="muted">' . esc_html( $zestcart_item['variant_label'] ) . '</div>' : ''; ?></td>
				<td class="muted"><?php echo esc_html( (string) $zestcart_item['sku'] ); ?></td>
				<td class="num" style="font-size: 12px;"><strong><?php echo (int) $zestcart_item['quantity']; ?></strong></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<?php if ( '' !== trim( (string) $order['customer_note'] ) || ! empty( $order['fields'] ) ) : ?>
	<div class="notes">
		<?php if ( '' !== trim( (string) $order['customer_note'] ) ) : ?>
			<h2><?php esc_html_e( 'Note from the customer', 'zestcart' ); ?></h2>
			<p><?php echo nl2br( esc_html( $order['customer_note'] ) ); ?></p>
		<?php endif; ?>
		<?php foreach ( (array) $order['fields'] as $zestcart_f ) : ?>
			<div><span class="muted"><?php echo esc_html( $zestcart_f['label'] ); ?>:</span> <?php echo esc_html( $zestcart_f['value'] ); ?></div>
		<?php endforeach; ?>
	</div>
<?php endif; ?>
</body></html>
