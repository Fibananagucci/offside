<?php defined( 'ABSPATH' ) || exit; get_header(); while ( have_posts() ) : the_post();
if ( post_password_required() ) { echo '<div class="container simple-page">' . get_the_password_form() . '</div>'; continue; }
get_template_part( 'template-parts/investigation-article', null, array( 'publication' => offside_wf_publication( get_the_ID() ) ) );
endwhile; get_footer(); ?>
