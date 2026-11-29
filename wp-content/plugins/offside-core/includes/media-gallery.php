<?php
defined( 'ABSPATH' ) || exit;

function offside_gallery_has_dynamic_block( $blocks, $ancestors = array() ) {
    foreach ( $blocks as $block ) {
        if ( $block['blockName'] === 'core/gallery' && ! empty( $block['attrs']['dynamicContent'] ) ) { return true; }
        if ( offside_gallery_has_dynamic_block( $block['innerBlocks'], $ancestors ) ) { return true; }
        $source = offside_gallery_referenced_source( $block );
        if ( $source && ! isset( $ancestors[ $source[0] ] )
            && offside_gallery_has_dynamic_block( parse_blocks( $source[1] ), $ancestors + array( $source[0] => true ) ) ) { return true; }
    }
    return false;
}

function offside_gallery_referenced_source( $block ) {
    switch ( $block['blockName'] ) {
        case 'core/block':
            $ref = $block['attrs']['ref'] ?? 0;
            if ( ! is_int( $ref ) && ! is_float( $ref ) ) { return null; }
            $id = (int) $ref;
            if ( $id < 1 ) { return null; }
            $post = get_post( $id );
            if ( $post && $post->post_type === 'wp_block' && $post->post_status === 'publish' && $post->post_password === '' ) {
                return array( 'block:' . $id, $post->post_content );
            }
            break;
        case 'core/pattern':
            $slug = $block['attrs']['slug'] ?? '';
            if ( ! is_string( $slug ) || $slug === '' ) { return null; }
            $registry = WP_Block_Patterns_Registry::get_instance();
            if ( ! $registry->is_registered( $slug ) ) { return null; }
            $pattern = $registry->get_registered( $slug );
            if ( is_string( $pattern['content'] ?? null ) ) { return array( 'pattern:' . $slug, $pattern['content'] ); }
            break;
        case 'core/template-part':
            $theme = $block['attrs']['theme'] ?? get_stylesheet();
            $slug = $block['attrs']['slug'] ?? '';
            if ( $theme !== get_stylesheet() || ! is_string( $slug ) || $slug === '' ) { return null; }
            $id = $theme . '//' . $slug;
            $template = get_block_template( $id, 'wp_template_part' );
            if ( $template ) { return array( 'template:' . $id, $template->content ); }
            break;
    }
    return null;
}

function offside_gallery_dynamic_message() {
    return __( 'Dynamic galleries are unavailable. Switch to a static Gallery and select its images.', 'offside-core' );
}

function offside_gallery_dynamic_error( $content ) {
    return is_string( $content ) && offside_gallery_has_dynamic_block( parse_blocks( $content ) )
        ? offside_wf_error( offside_gallery_dynamic_message() ) : null;
}

// Render-time attachment queries have no fixed, reviewable selection in Offside.
add_filter( 'register_block_type_args', function ( $args, $name ) {
    if ( $name !== 'core/gallery' || ! is_callable( $args['render_callback'] ?? null ) ) { return $args; }
    $render = $args['render_callback'];
    $args['render_callback'] = static function ( $attributes, $content, $block ) use ( $render ) {
        if ( empty( $attributes['dynamicContent'] ) ) { return $render( $attributes, $content, $block ); }
        return '<p class="offside-gallery-notice">' . esc_html( offside_gallery_dynamic_message() ) . '</p>';
    };
    return $args;
}, PHP_INT_MAX, 2 );

foreach ( array( 'investigation', 'offside_change', 'page' ) as $type ) {
    add_filter( 'rest_pre_insert_' . $type, function ( $prepared ) {
        return offside_gallery_dynamic_error( $prepared->post_content ?? null ) ?: $prepared;
    }, 11 );
}
// The native autosave controller can write a revision and does not propagate
// WP_Error from its parent post controller's preparation step.
add_filter( 'rest_dispatch_request', function ( $result, $request ) {
    if ( $result !== null || $request->get_method() !== 'POST'
        || ! preg_match( '~^/wp/v2/(?:investigations|investigation-changes|pages)/\d+/autosaves$~i', $request->get_route() ) ) { return $result; }
    $content = $request['content'];
    return offside_gallery_dynamic_error( is_array( $content ) ? ( $content['raw'] ?? null ) : $content ) ?: $result;
}, 10, 2 );

/** Match executable classic galleries with WordPress's own shortcode parser. */
function offside_gallery_shortcodes( $content ) {
    preg_match_all( '/' . get_shortcode_regex( array( 'gallery' ) ) . '/s', $content, $matches, PREG_SET_ORDER );
    $galleries = array();
    foreach ( $matches as $match ) {
        if ( $match[1] !== '[' || $match[6] !== ']' ) { $galleries[] = shortcode_parse_atts( $match[3] ); }
    }
    return $galleries;
}

function offside_gallery_parent( $atts, $material ) {
    return ! empty( $atts['ids'] ) || ! empty( $atts['include'] ) ? null : (int) ( $atts['id'] ?? $material );
}

function offside_gallery_ids( $atts, $material ) {
    $parent = offside_gallery_parent( $atts, $material );
    if ( $parent === null ) {
        return array_values( array_filter( wp_parse_id_list( ! empty( $atts['ids'] ) ? $atts['ids'] : $atts['include'] ) ) );
    }
    if ( $parent <= 0 ) { return array(); }
    // Resolve record IDs independently of the viewer so the approval hash is stable.
    return array_map( 'intval', get_posts( array(
        'post_parent' => $parent, 'post_type' => 'attachment', 'post_status' => 'inherit',
        'post_mime_type' => 'image', 'exclude' => $atts['exclude'] ?? '', 'fields' => 'ids', 'numberposts' => -1,
    ) ) );
}

function offside_gallery_content_ids( $content, $material ) {
    $ids = array();
    foreach ( offside_gallery_shortcodes( $content ) as $atts ) { $ids = array_merge( $ids, offside_gallery_ids( $atts, $material ) ); }
    return array_values( array_unique( $ids ) );
}

function offside_gallery_parent_readable( $parent, $material, $user_id ) {
    // A bare gallery on a new post has no attachments yet.
    if ( $parent === null || $parent === $material ) { return true; }
    $post = $parent > 0 ? get_post( $parent ) : null;
    return $post && $post->post_password === '' && ( is_post_publicly_viewable( $post ) || user_can( $user_id, 'read_post', $parent ) );
}

function offside_gallery_image( $id ) {
    $post = get_post( $id );
    return $post && $post->post_type === 'attachment' && $post->post_status === 'inherit' && str_starts_with( $post->post_mime_type, 'image/' );
}

function offside_gallery_validate( $content, $material, $user_id ) {
    $error = offside_gallery_dynamic_error( $content );
    if ( $error ) { return $error; }
    foreach ( offside_gallery_shortcodes( $content ) as $atts ) {
        if ( ! offside_gallery_parent_readable( offside_gallery_parent( $atts, $material ), $material, $user_id ) ) {
            return offside_wf_error( 'Gallery contains an unavailable image or source.' );
        }
        foreach ( offside_gallery_ids( $atts, $material ) as $id ) {
            $readable = $user_id ? offside_media_can_read( $id, $user_id ) : offside_media_public( $id );
            if ( ! offside_gallery_image( $id ) || ! $readable ) {
                return offside_wf_error( 'Gallery contains an unavailable image or source.' );
            }
        }
    }
    return null;
}

/** Route all registered gallery shortcode output through the record policy. */
add_filter( 'pre_do_shortcode_tag', function ( $output, $tag, $atts ) {
    if ( $tag !== 'gallery' ) { return $output; }
    $material = (int) get_the_ID();
    $selection = apply_filters( 'offside_gallery_snapshot_selection', null, $material );
    $public = get_post_status( $material ) === 'publish' && $selection === null;
    $user_id = get_current_user_id();
    if ( ! offside_gallery_parent_readable( offside_gallery_parent( $atts, $material ), $material, $user_id ) ) { return ''; }

    $allowed = array();
    foreach ( offside_gallery_ids( $atts, $material ) as $id ) {
        if ( ! offside_gallery_image( $id ) ) { continue; }
        if ( $selection !== null && ! isset( $selection[ $id ] ) ) { continue; }
        if ( $public ? offside_media_public( $id ) : offside_media_can_read( $id, $user_id ) ) { $allowed[] = $id; }
    }
    // An empty include would make the native shortcode query the parent again.
    if ( ! $allowed ) { return ''; }
    if ( ! empty( $atts['ids'] ) && empty( $atts['orderby'] ) ) { $atts['orderby'] = 'post__in'; }
    unset( $atts['ids'], $atts['exclude'] );
    $atts['include'] = implode( ',', $allowed );
    return gallery_shortcode( $atts );
}, PHP_INT_MAX, 3 );

function offside_gallery_snapshot_safe( $snapshot ) {
    $source = $snapshot['core']['post_content'] ?? '';
    if ( offside_gallery_has_dynamic_block( parse_blocks( $source ) ) ) { return false; }
    $policy = $snapshot['gallery_policy'] ?? 0;
    if ( $policy === 2 ) { return true; }
    $html = $snapshot['content_html'] ?? '';
    // WordPress produces the same wrapper for static and dynamic galleries.
    // A prior approval cannot attest to how this HTML was produced.
    $tags = new WP_HTML_Tag_Processor( $html );
    if ( $tags->next_tag( array( 'class_name' => 'wp-block-gallery' ) ) ) { return false; }
    return $policy === 1 || ( ! offside_gallery_shortcodes( $source ) && ! preg_match( '/\b(?:gallery-item|galleryid-\d+)\b/', $html ) );
}
