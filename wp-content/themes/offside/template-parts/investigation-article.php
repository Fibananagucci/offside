<?php
defined( 'ABSPATH' ) || exit;
$publication = $args['publication'] ?? array();
$public_meta = function ( $key ) use ( $publication ) { return $publication['meta'][ $key ][0] ?? ''; };
$body = $publication['content_html'] ?? '';
$topics = ! empty( $GLOBALS['offside_preview_language'] ) ? ( $publication['terms']['investigation_topic'] ?? array() ) : offside_public_topic_labels( $publication, get_the_ID() );
$updated = $public_meta( '_offside_updated_date' );
$updated_time = $updated ? ( new DateTimeImmutable( $updated, wp_timezone() ) )->getTimestamp() : get_post_modified_time( 'U', true );
?>
<article <?php post_class( 'single-investigation' . ( get_post_meta( get_the_ID(), '_offside_design_demo', true ) ? ' design-demo-story' : '' ) ); ?> data-investigation-id="<?php the_ID(); ?>">
    <header class="container article-head">
        <a class="back-link" href="<?php echo esc_url( offside_archive_url() ); ?>"><?php echo esc_html( offside_text( '← Усі розслідування', '← All investigations' ) ); ?></a>
        <div class="card-topics article-topics"><?php offside_card_topics( $topics ); ?><?php if ( get_post_meta( get_the_ID(), '_offside_design_demo', true ) ) : ?><span class="demo-label"><?php echo esc_html( offside_text( 'Демонстраційний матеріал', 'Demonstration story' ) ); ?></span><?php endif; ?></div>
        <h1><?php echo esc_html( $publication['core']['post_title'] ?? get_the_title() ); ?></h1>
        <?php $lead = $publication['core']['post_excerpt'] ?? get_the_excerpt(); if ( $lead ) : ?><div class="lead"><?php echo wpautop( esc_html( $lead ) ); ?></div><?php endif; ?>
        <div class="article-meta"><span class="article-author"><?php echo esc_html( $publication ? $publication['author_name'] : get_the_author() ); ?></span><span><span class="meta-label"><?php echo esc_html( offside_text( 'Опубліковано', 'Published' ) ); ?></span> <time datetime="<?php echo esc_attr( get_the_date( DATE_W3C ) ); ?>"><?php echo esc_html( get_the_date( 'd.m.Y' ) ); ?></time></span><span><span class="meta-label"><?php echo esc_html( offside_text( 'Оновлено', 'Updated' ) ); ?></span> <time class="updated" datetime="<?php echo esc_attr( wp_date( DATE_W3C, $updated_time ) ); ?>"><?php echo esc_html( wp_date( 'd.m.Y', $updated_time ) ); ?></time></span><span class="reading-time"><?php echo esc_html( offside_reading_minutes( $body ) . offside_text( ' хв читання', ' min read' ) ); ?></span></div>
    </header>
    <?php $featured = $publication ? $publication['featured_html'] : get_the_post_thumbnail( get_the_ID(), 'large' ); if ( $featured ) : ?>
        <figure class="featured-image container"><?php echo offside_image_layout( $featured, '(max-width: 1100px) 100vw, 1100px' ); ?><?php $caption = $publication ? $publication['caption'] : ( $public_meta( '_offside_caption_override' ) ? $public_meta( '_offside_image_caption' ) : wp_get_attachment_caption( get_post_thumbnail_id() ) ); if ( $caption ) : ?><figcaption><?php echo wp_kses_post( $caption ); ?></figcaption><?php endif; ?></figure>
    <?php endif; ?>
    <div class="container article-layout">
        <aside class="reading-rail" data-article-toc hidden><details open><summary><?php echo esc_html( offside_text( 'У цьому матеріалі', 'In this investigation' ) ); ?></summary><nav aria-label="<?php echo esc_attr( offside_text( 'Зміст розслідування', 'Investigation contents' ) ); ?>"><ol data-toc-list></ol></nav></details><a class="rail-top" href="#content"><?php echo esc_html( offside_text( 'До початку ↑', 'Back to the top ↑' ) ); ?></a></aside>
        <div class="article-main">
            <?php $findings = trim( $public_meta( '_offside_key_findings' ) ); if ( $findings !== '' ) : ?><section class="key-findings" aria-labelledby="key-findings-title"><h2 id="key-findings-title"><?php echo esc_html( offside_text( 'Ключові висновки', 'Key findings' ) ); ?></h2><ul><?php foreach ( preg_split( '/\R/u', $findings ) as $finding ) { if ( trim( $finding ) !== '' ) { echo '<li>' . esc_html( $finding ) . '</li>'; } } ?></ul></section><?php endif; ?>
            <div class="investigation-content"><?php echo $body; ?></div>
            <?php $corrections = trim( $public_meta( '_offside_corrections' ) ); if ( $corrections !== '' ) : ?><section class="corrections" aria-labelledby="corrections-title"><h2 id="corrections-title"><?php echo esc_html( offside_text( 'Виправлення', 'Corrections' ) ); ?></h2><p><?php echo nl2br( esc_html( $corrections ) ); ?></p></section><?php endif; ?>
        </div>
    </div>
    <?php $related = $publication ? array_filter( $publication['related'], function ( $item ) { return get_post_status( $item['id'] ) === 'publish' && get_post_field( 'post_password', $item['id'] ) === ''; } ) : array_map( function ( $item ) { return array( 'id' => $item->ID, 'title' => get_the_title( $item ), 'url' => get_permalink( $item ) ); }, function_exists( 'offside_get_related_investigations' ) ? offside_get_related_investigations( get_the_ID() ) : array() ); if ( $related ) : ?>
    <section class="container related-investigations" aria-labelledby="related-title"><div class="section-heading"><div><p class="eyebrow"><?php echo esc_html( offside_text( 'Продовжити читання', 'Continue reading' ) ); ?></p><h2 id="related-title"><?php echo esc_html( offside_text( 'Пов’язані розслідування', 'Related investigations' ) ); ?></h2></div></div><ul class="related-grid"><?php foreach ( $related as $index => $item ) : ?><li><span class="related-index"><?php echo esc_html( str_pad( (string) ( $index + 1 ), 2, '0', STR_PAD_LEFT ) ); ?></span><h3><a href="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html( $item['title'] ); ?></a></h3><span aria-hidden="true">↗</span></li><?php endforeach; ?></ul></section>
    <?php endif; ?>
</article>
