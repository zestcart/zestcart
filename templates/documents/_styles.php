<?php
/**
 * Shared styles for PDF documents (dompdf supports tables and basic CSS, not flexbox).
 *
 * @package ZestCart
 */

defined( 'ABSPATH' ) || exit;
?>
<style>
	@page { margin: 36px 40px; }
	body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #1c1c19; line-height: 1.45; }
	h1 { margin: 0 0 4px; font-size: 20px; letter-spacing: 0.5px; }
	h2 { margin: 0 0 4px; font-size: 10px; text-transform: uppercase; letter-spacing: 0.6px; color: #6b6b63; }
	table { width: 100%; border-collapse: collapse; }
	.top td { vertical-align: top; }
	.muted { color: #6b6b63; }
	.right { text-align: right; }
	.meta td { padding: 1px 0; }
	.meta td:first-child { color: #6b6b63; padding-right: 10px; }
	.parties { margin: 22px 0 18px; }
	.parties td { width: 50%; vertical-align: top; padding-right: 16px; }
	.items th { padding: 7px 6px; border-bottom: 1.5px solid #1c1c19; font-size: 9px; text-transform: uppercase; letter-spacing: 0.4px; text-align: left; }
	.items td { padding: 7px 6px; border-bottom: 0.75px solid #ddddd5; vertical-align: top; }
	.items .num { text-align: right; white-space: nowrap; }
	.totals { width: 46%; margin-left: 54%; margin-top: 10px; }
	.totals td { padding: 3px 6px; }
	.totals .grand td { padding-top: 7px; border-top: 1.5px solid #1c1c19; font-size: 12px; font-weight: bold; }
	.notes { margin-top: 26px; padding-top: 10px; border-top: 0.75px solid #ddddd5; }
	.badge { display: inline-block; padding: 2px 7px; border: 1px solid #1c1c19; border-radius: 3px; font-size: 9px; font-weight: bold; }
	<?php if ( is_rtl() ) : // Arabic, Hebrew…: read right to left. ?>
	body { direction: rtl; text-align: right; }
	.right, .items .num { text-align: left; }
	.items th { text-align: right; }
	.meta td:first-child { padding-right: 0; padding-left: 10px; }
	.parties td { padding-right: 0; padding-left: 16px; }
	.totals { margin-left: 0; margin-right: 54%; }
	<?php endif; ?>
</style>
