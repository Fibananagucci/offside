<?php defined( 'ABSPATH' ) || exit; $card = offside_public_card( get_the_ID() ); if ( ! $card ) { return; } ?>
<article <?php post_class( 'investigation-card' ); ?> data-investigation-id="<?php the_ID(); ?>">
    <a class="card-image" href="<?php echo esc_url( $card['url'] ); ?>" tabindex="-1" aria-hidden="true"><?php echo $card['image'] ? offside_image_layout( $card['image'], '(max-width: 600px) 100vw, (max-width: 1000px) 50vw, 33vw' ) : '<span class="image-placeholder" aria-hidden="true">Offside</span>'; ?></a>
    <div class="card-topics"><?php offside_card_topics( $card['topics'] ); ?></div><h2><a href="<?php echo esc_url( $card['url'] ); ?>"><?php echo esc_html( $card['title'] ); ?></a></h2>
    <?php if ( $card['excerpt'] ) : ?><p class="card-excerpt"><?php echo esc_html( $card['excerpt'] ); ?></p><?php endif; ?>
    <div class="card-meta"><time datetime="<?php echo esc_attr( $card['datetime'] ); ?>"><?php echo esc_html( $card['date'] ); ?></time><?php if ( $card['demo'] ) : ?><span class="demo-label"><?php echo esc_html( offside_text( 'Демо', 'Demo' ) ); ?></span><?php endif; ?><span class="card-arrow" aria-hidden="true">↗</span></div>
</article>
