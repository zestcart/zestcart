<?php
/**
 * Product page for classic (non-block) themes.
 *
 * @package ZestCart
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>
<main id="primary" class="site-main zc-classic-main">
	<?php echo do_blocks( '<!-- wp:zestcart/product /-->' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- block output is escaped by its renderer. ?>
</main>
<?php
get_footer();
