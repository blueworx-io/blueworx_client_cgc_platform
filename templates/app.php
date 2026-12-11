<?php
/**
 * Full-screen page for the player portal and the public site: the block draws the whole screen, so the theme's
 * header, page title and footer are left out. Everything the theme and other plugins hook to the page still runs.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="cgc-skip" href="#cgc-main"><?php esc_html_e( 'Skip to content', 'cgc' ); ?></a>
<?php
while ( have_posts() ) {
	the_post();
	// The block's own headings start at h2, so the page's title stays its one h1 (for screen readers and search engines).
	the_title( '<h1 class="cgc-sr">', '</h1>' );
	the_content();
}
wp_footer();
?>
</body>
</html>
