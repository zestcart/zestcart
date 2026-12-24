<?php
/**
 * Category page for classic (non-block) themes. Copy to yourtheme/zestcart/classic-category.php to change it.
 *
 * @package ZestCart
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>
<main id="primary" class="site-main zc-classic-main">
	<?php echo do_blocks( '<!-- wp:zestcart/category /-->' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- block output is escaped by its renderer. ?>
</main>
<?php
get_footer();
