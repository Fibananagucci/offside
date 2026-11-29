<?php defined( 'ABSPATH' ) || exit; get_header(); while ( have_posts() ) : the_post(); ?>
<article <?php post_class( 'container simple-page' ); ?>><p class="eyebrow">Offside</p><h1><?php the_title(); ?></h1><div class="page-content"><?php the_content(); ?></div></article>
<?php endwhile; get_footer(); ?>
