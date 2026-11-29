<?php
defined( 'ABSPATH' ) || exit;

function offside_vimeo_id( $url ) {
    return is_string( $url ) && preg_match( '~\Ahttps://(?:www\.)?vimeo\.com/([1-9][0-9]{0,19})/?\z~i', $url, $match ) ? $match[1] : null;
}
function offside_vimeo_iframe( $id ) {
    return '<iframe src="' . esc_url( 'https://player.vimeo.com/video/' . $id . '?autoplay=0&dnt=1' )
        . '" title="Vimeo video" width="640" height="360" loading="lazy" allowfullscreen></iframe>';
}
function offside_embed_message() {
    return 'Вставте публічне відео Vimeo або додайте звичайне посилання. RSS, фонове відео та інші вставки не підтримуються. / Use a public Vimeo video or a regular link.';
}
function offside_embed_notice() {
    return '<p class="offside-embed-notice">' . esc_html( offside_embed_message() ) . '</p>';
}
function offside_vimeo_figure( $id, $caption = '' ) {
    return '<figure class="wp-block-embed is-type-video is-provider-vimeo wp-block-embed-vimeo wp-embed-aspect-16-9 wp-has-aspect-ratio">'
        . '<div class="wp-block-embed__wrapper">' . offside_vimeo_iframe( $id ) . '</div>' . $caption . '</figure>'
        . '<p><a href="' . esc_url( 'https://vimeo.com/' . $id ) . '">Vimeo</a></p>';
}
function offside_embed_has_raw_player( $html ) {
    $tags = new WP_HTML_Tag_Processor( $html );
    while ( $tags->next_tag() ) {
        if ( in_array( $tags->get_tag(), array( 'IFRAME', 'EMBED', 'OBJECT' ), true ) ) { return true; }
    }
    return false;
}

/** Inspect saved source, including the block references WordPress can render. */
function offside_embed_source_features( $content, $ancestors = array() ) {
    $features = array();
    if ( offside_embed_has_raw_player( $content ) ) { $features['raw_player'] = true; }
    preg_match_all( '/' . get_shortcode_regex( array( 'embed' ) ) . '/s', $content, $matches, PREG_SET_ORDER );
    foreach ( $matches as $match ) {
        if ( $match[1] !== '[' || $match[6] !== ']' ) {
            $features[ offside_vimeo_id( trim( $match[5] ?? '' ) ) ? 'vimeo' : 'unsupported_embed' ] = true;
        }
    }
    $blocks = parse_blocks( $content );
    while ( $blocks ) {
        $block = array_pop( $blocks );
        $name = $block['blockName'];
        if ( $name === 'core/rss' ) { $features['rss'] = true; }
        if ( $name === 'core/cover' && ( $block['attrs']['backgroundType'] ?? '' ) === 'embed-video' ) { $features['cover_embed'] = true; }
        if ( $name === 'core/embed' ) {
            $features[ offside_vimeo_id( $block['attrs']['url'] ?? null ) ? 'vimeo' : 'unsupported_embed' ] = true;
        }
        foreach ( $block['innerBlocks'] as $inner ) { $blocks[] = $inner; }
        $ref = offside_gallery_referenced_source( $block );
        if ( $ref && ! isset( $ancestors[ $ref[0] ] ) ) {
            $features += offside_embed_source_features( $ref[1], $ancestors + array( $ref[0] => true ) );
        }
    }
    return $features;
}
function offside_embed_validate( $content ) {
    if ( is_string( $content ) && array_diff_key( offside_embed_source_features( $content ), array( 'vimeo' => true ) ) ) {
        return offside_wf_error( offside_embed_message() );
    }
    return null;
}
function offside_embed_snapshot_safe( $snapshot ) {
    $source = $snapshot['core']['post_content'] ?? '';
    if ( offside_embed_validate( $source ) ) { return false; }
    if ( ( $snapshot['embed_policy'] ?? null ) === 1 ) { return true; }
    $html = $snapshot['content_html'] ?? '';
    return ! offside_embed_source_features( $source ) && ! offside_embed_has_raw_player( $html )
        && ! str_contains( $html, 'wp-block-rss' );
}

$offside_embed_types = array( 'investigation', 'offside_change', 'page', 'post', 'wp_block', 'wp_template', 'wp_template_part' );
foreach ( $offside_embed_types as $type ) {
    add_filter( 'rest_pre_insert_' . $type, function ( $prepared ) {
        return offside_embed_validate( $prepared->post_content ?? null ) ?: $prepared;
    }, 11 );
}
add_filter( 'wp_insert_post_data', function ( $data, $postarr ) use ( $offside_embed_types ) {
    $type = $data['post_type'];
    if ( $type === 'revision' && str_contains( $data['post_name'], '-autosave' ) ) { $type = get_post_type( $data['post_parent'] ); }
    if ( ! offside_wf_trusted() && in_array( $type, $offside_embed_types, true )
        && ( $error = offside_embed_validate( wp_unslash( $data['post_content'] ) ) ) ) {
        offside_wf_deny( $error->get_error_message() );
    }
    return $data;
}, 41, 2 );
unset( $offside_embed_types );
add_filter( 'rest_dispatch_request', function ( $response, $request ) {
    if ( $response !== null || $request->get_method() !== 'POST'
        || ! preg_match( '~^/wp/v2/(?:investigations|investigation-changes|pages|posts)/\d+/autosaves$~i', $request->get_route() ) ) { return $response; }
    $content = $request['content'];
    return offside_embed_validate( is_array( $content ) ? ( $content['raw'] ?? null ) : $content ) ?: $response;
}, 11, 2 );
// The media URL argument validates DNS before the controller can see the request.
add_filter( 'rest_pre_dispatch', function ( $response, $server, $request ) {
    if ( $response === null && $request->get_method() === 'POST' && strcasecmp( $request->get_route(), '/wp/v2/media' ) === 0
        && $request->has_param( 'url' ) ) {
        return offside_wf_error( 'Завантажте локальний файл або додайте звичайне посилання. / Upload a local file or use a regular link.' );
    }
    return $response;
}, 10, 3 );

add_action( 'init', function () {
    global $wp_embed;
    foreach ( array( 'the_content', 'widget_text_content', 'widget_block_content' ) as $hook ) {
        remove_filter( $hook, array( $wp_embed, 'run_shortcode' ), 8 );
        remove_filter( $hook, array( $wp_embed, 'autoembed' ), 8 );
    }
    add_shortcode( 'embed', function ( $attributes, $content = null ) {
        $id = offside_vimeo_id( trim( (string) $content ) );
        return $id ? offside_vimeo_figure( $id ) : offside_embed_notice();
    } );
} );
add_filter( 'embed_cache_oembed_types', '__return_empty_array', PHP_INT_MAX );
add_filter( 'embed_oembed_discover', '__return_false', PHP_INT_MAX );
add_filter( 'pre_oembed_result', '__return_false', PHP_INT_MAX );

add_filter( 'register_block_type_args', function ( $args, $name ) {
    if ( $name === 'core/rss' ) { $args['render_callback'] = 'offside_embed_notice'; }
    if ( $name === 'core/cover' && is_callable( $args['render_callback'] ?? null ) ) {
        $render = $args['render_callback'];
        $args['render_callback'] = static function ( $attributes, $content, $block ) use ( $render ) {
            if ( ( $attributes['backgroundType'] ?? '' ) !== 'embed-video' ) { return $render( $attributes, $content, $block ); }
            return offside_embed_notice() . $content;
        };
    }
    return $args;
}, PHP_INT_MAX, 2 );
add_filter( 'render_block_core/embed', function ( $output, $block ) {
    preg_match( '~<figcaption\b[^>]*>(.*?)</figcaption>~is', $block['innerHTML'], $match );
    $caption = isset( $match[1] ) ? '<figcaption class="wp-element-caption">' . wp_kses_post( $match[1] ) . '</figcaption>' : '';
    $id = offside_vimeo_id( $block['attrs']['url'] ?? null );
    return $id ? offside_vimeo_figure( $id, $caption ) : offside_embed_notice() . ( $caption ? '<figure>' . $caption . '</figure>' : '' );
}, PHP_INT_MAX, 2 );
add_filter( 'the_content', function ( $content ) {
    return offside_embed_has_raw_player( $content ) ? offside_embed_notice() . wp_kses_post( $content ) : $content;
}, 7 );

add_action( 'pre_ping', function ( &$links ) { $links = array(); }, PHP_INT_MAX );
add_filter( 'get_to_ping', '__return_empty_array', PHP_INT_MAX );
