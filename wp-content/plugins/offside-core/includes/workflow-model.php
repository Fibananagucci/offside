<?php
defined( 'ABSPATH' ) || exit;

function offside_wf_enabled() { return (bool) get_option( 'offside_workflow_enabled', false ); }
function offside_wf_type( $id ) { return in_array( get_post_type( $id ), array( 'investigation', 'offside_change' ), true ); }
function offside_wf_internal( callable $callback ) {
    $GLOBALS['offside_wf_internal'] = ( $GLOBALS['offside_wf_internal'] ?? 0 ) + 1;
    try { return $callback(); } finally { --$GLOBALS['offside_wf_internal']; }
}
function offside_wf_trusted() { return ! empty( $GLOBALS['offside_wf_internal'] ); }
function offside_wf_lock() {
    global $wpdb;
    if ( ! empty( $GLOBALS['offside_wf_locked'] ) ) { return; }
    if ( (int) $wpdb->get_var( "SELECT GET_LOCK('offside_editorial_write_v1', 10)" ) !== 1 ) { offside_wf_deny( 'Інша редакційна операція ще виконується. Повторіть збереження.' ); }
    $GLOBALS['offside_wf_locked'] = true;
    wp_cache_delete( 'offside_wf_media_locks', 'options' );
    register_shutdown_function( function () use ( $wpdb ) { $wpdb->query( "SELECT RELEASE_LOCK('offside_editorial_write_v1')" ); } );
}
function offside_wf_role( $role, $user_id = 0 ) { return in_array( 'offside_' . $role, get_userdata( $user_id ?: get_current_user_id() )->roles ?? array(), true ); }
function offside_wf_publisher() { return offside_wf_role( 'publisher' ) && current_user_can( 'offside_approve' ); }
function offside_wf_can_work( $id, $user_id = 0 ) {
    $user = get_userdata( $user_id ?: get_current_user_id() );
    $post = get_post( $id );
    if ( ! $user || ! $post || ! offside_wf_type( $id ) || empty( $user->allcaps['edit_investigations'] ) ) { return false; }
    $owner = $post->post_type === 'offside_change' ? (int) get_post_meta( $id, '_offside_wf_owner', true ) : (int) $post->post_author;
    return ! empty( $user->allcaps['edit_others_investigations'] ) || $owner === $user->ID;
}
function offside_wf_can_edit( $id, $user_id = 0 ) {
    if ( ! offside_wf_can_work( $id, $user_id ) ) { return false; }
    $post = get_post( $id );
    if ( $post->post_status === 'publish' || get_post_meta( $id, '_offside_wf_applied', true ) ) { return false; }
    return ! offside_wf_role( 'journalist', $user_id ) || in_array( $post->post_status, array( 'draft', 'auto-draft' ), true );
}
function offside_wf_install_roles() {
    $base = array( 'read' => true, 'upload_files' => true, 'edit_investigations' => true, 'edit_changes' => true );
    foreach ( array( 'journalist' => 'Journalist', 'editor' => 'Editor (Offside)', 'publisher' => 'Publisher' ) as $slug => $name ) {
        $role = get_role( 'offside_' . $slug );
        if ( ! $role ) { add_role( 'offside_' . $slug, $name, $base ); $role = get_role( 'offside_' . $slug ); }
        if ( wp_roles()->role_names[ 'offside_' . $slug ] !== $name ) { wp_roles()->roles[ 'offside_' . $slug ]['name'] = $name; wp_roles()->role_names[ 'offside_' . $slug ] = $name; update_option( wp_roles()->role_key, wp_roles()->roles ); }
        foreach ( $base as $cap => $grant ) { $role->add_cap( $cap, $grant ); }
        $role->add_cap( 'edit_others_investigations', $slug !== 'journalist' );
        $role->add_cap( 'edit_others_changes', $slug !== 'journalist' );
        $role->add_cap( 'offside_manage_topics', $slug !== 'journalist' );
        $role->add_cap( 'offside_approve', $slug === 'publisher' );
        // Publishing is only an explicit workflow operation, never a native bypass.
        $role->add_cap( 'publish_investigations', false );
        $role->add_cap( 'publish_changes', false );
    }
    foreach ( array( 'edit_investigations', 'edit_others_investigations', 'edit_changes', 'edit_others_changes', 'offside_manage_topics' ) as $cap ) { get_role( 'administrator' )->add_cap( $cap ); }
    get_role( 'administrator' )->add_cap( 'publish_investigations', false );
    get_role( 'administrator' )->add_cap( 'publish_changes', false );
}
function offside_wf_register_content() {
    register_post_status( 'offside_approved', array( 'label' => 'Approved', 'public' => false, 'protected' => true, 'internal' => false, 'show_in_admin_all_list' => true, 'show_in_admin_status_list' => true, 'label_count' => _n_noop( 'Approved <span class="count">(%s)</span>', 'Approved <span class="count">(%s)</span>' ) ) );
    register_post_type( 'offside_change', array(
        'labels' => array( 'name' => 'Редакції / Changes', 'singular_name' => 'Непублічна редакція', 'edit_item' => 'Редагувати непублічну редакцію' ),
        'public' => false, 'publicly_queryable' => false, 'exclude_from_search' => true,
        'show_ui' => true, 'show_in_menu' => 'edit.php?post_type=investigation', 'show_in_rest' => true, 'rest_base' => 'investigation-changes',
        'supports' => array( 'title', 'editor', 'excerpt', 'author', 'thumbnail', 'revisions', 'custom-fields' ),
        'capability_type' => array( 'change', 'changes' ), 'map_meta_cap' => true,
        'capabilities' => array( 'create_posts' => 'do_not_allow' ), 'delete_with_user' => false,
    ) );
}
add_action( 'init', 'offside_wf_register_content', 4 );

function offside_wf_meta( $id ) {
    $meta = get_post_meta( $id );
    foreach ( array_keys( $meta ) as $key ) {
        if ( str_starts_with( $key, '_offside_wf_' ) || in_array( $key, array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_offside_fixture' ), true ) ) { unset( $meta[ $key ] ); }
    }
    foreach ( $meta as &$values ) { $values = array_map( 'maybe_unserialize', $values ); } unset( $values );
    ksort( $meta );
    return $meta;
}
function offside_wf_core_fields() {
    return array( 'post_title', 'post_content', 'post_excerpt', 'post_author', 'post_name', 'post_date', 'post_date_gmt', 'post_password', 'post_parent', 'menu_order', 'comment_status', 'ping_status' );
}
function offside_wf_media_ids( $id, $resolve_urls = true ) {
    $post = get_post( $id );
    $ids = array( get_post_thumbnail_id( $id ), get_post_meta( $id, '_offside_seo_image', true ) );
    if ( offside_wf_type( $id ) && ! array_filter( $ids ) && function_exists( 'offside_seo_option' ) ) { $default = (int) offside_seo_option( pll_get_post_language( $id ), 'image_id' ); if ( offside_media_public( $default ) ) { $ids[] = $default; } }
    $ids = array_merge( $ids, offside_media_explicit_ids( $post->post_content ), offside_gallery_content_ids( $post->post_content, $id ) );
    if ( $resolve_urls ) { $ids = offside_media_select_urls( $post->post_content, $ids, $id ); }
    return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
}
/** Explicit record identity, independent of the shared file URL. */
function offside_media_explicit_ids( $content ) {
    preg_match_all( '/wp-image-(\d+)/', $content, $matches );
    $ids = $matches[1];
    $walk = function ( $blocks ) use ( &$walk, &$ids ) {
        foreach ( $blocks as $block ) {
            if ( in_array( $block['blockName'], array( 'core/image', 'core/audio', 'core/video', 'core/file', 'core/cover', 'core/media-text' ), true ) ) { $ids[] = $block['attrs']['id'] ?? $block['attrs']['mediaId'] ?? 0; }
            if ( $block['blockName'] === 'core/gallery' ) { $ids = array_merge( $ids, $block['attrs']['ids'] ?? array() ); }
            $walk( $block['innerBlocks'] ?? array() );
        }
    };
    $walk( parse_blocks( $content ) );
    return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
}
function offside_wf_media( $id ) {
    $file = get_attached_file( $id );
    $data = wp_get_attachment_metadata( $id );
    $files = array_filter( array( $file ) );
    foreach ( (array) ( $data['sizes'] ?? array() ) as $size ) { if ( $file && ! empty( $size['file'] ) ) { $files[] = dirname( $file ) . '/' . $size['file']; } }
    if ( function_exists( 'offside_media_paths' ) ) { foreach ( offside_media_paths( $id ) as $relative ) { $files[] = wp_upload_dir()['basedir'] . '/' . $relative; } }
    $hashes = array();
    foreach ( array_unique( $files ) as $path ) { $hashes[ wp_normalize_path( $path ) ] = is_file( $path ) ? hash_file( 'sha256', $path ) : 'missing'; }
    ksort( $hashes );
    $clean_hashes = array(); foreach ( array_keys( $hashes ) as $path ) { $clean = offside_clean_cached( $path ); $clean_hashes[ $path ] = is_wp_error( $clean ) ? 'uncertified' : $clean['sha256']; }
    $post = get_post( $id );
    return array( 'id' => $id, 'title' => $post->post_title ?? '', 'caption' => $post->post_excerpt ?? '', 'alt' => get_post_meta( $id, '_wp_attachment_image_alt', true ), 'url' => wp_get_attachment_url( $id ), 'metadata' => $data, 'files' => $hashes, 'clean_files' => $clean_hashes );
}
function offside_wf_payload( $id ) {
    $post = get_post( $id );
    $core = array_intersect_key( (array) $post, array_flip( offside_wf_core_fields() ) );
    if ( $post->post_type === 'offside_change' ) { $core['post_name'] = get_post_meta( $id, '_offside_target_slug', true ) ?: get_post_field( 'post_name', get_post_meta( $id, '_offside_wf_origin', true ) ); }
    $terms = array();
    foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
        if ( in_array( $tax, array( 'language', 'post_translations' ), true ) ) { continue; }
        $list = wp_get_object_terms( $id, $tax, array( 'orderby' => 'term_id' ) );
        if ( ! is_wp_error( $list ) ) {
            $terms[ $tax ] = array_map( function ( $term ) { return array( 'id' => $term->term_id, 'name' => $term->name, 'slug' => $term->slug, 'url' => get_term_link( $term ) ); }, $list );
        }
    }
    ksort( $terms );
    $media = array();
    foreach ( offside_wf_media_ids( $id ) as $media_id ) { $media[ $media_id ] = offside_wf_media( $media_id ); } ksort( $media );
    $caption = get_post_meta( $id, '_offside_caption_override', true ) ? get_post_meta( $id, '_offside_image_caption', true ) : wp_get_attachment_caption( get_post_thumbnail_id( $id ) );
    return array( 'core' => $core, 'meta' => offside_wf_meta( $id ), 'terms' => $terms, 'language' => function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $id ) : '', 'media' => $media, 'caption' => (string) $caption, 'author_name' => get_the_author_meta( 'display_name', $post->post_author ) );
}
function offside_wf_hash( $id ) { return hash( 'sha256', wp_json_encode( offside_wf_payload( $id ) ) ); }
function offside_wf_snapshot_hash( $snapshot ) {
    return hash( 'sha256', wp_json_encode( array_intersect_key( $snapshot, array_flip( array( 'core', 'meta', 'terms', 'language', 'media', 'caption', 'author_name' ) ) ) ) );
}
function offside_wf_publication( $id ) { return get_post_status( $id ) === 'publish' ? get_post_meta( $id, '_offside_wf_public', true ) : array(); }
function offside_wf_candidate( $id ) {
    $snapshot = offside_wf_payload( $id );
    $snapshot['hash'] = offside_wf_hash( $id );
    $query_language = static function ( $query ) use ( $snapshot ) {
        if ( ! empty( $snapshot['language'] ) && function_exists( 'pll_is_translated_post_type' )
            && pll_is_translated_post_type( $query['post_type'] ) ) {
            $query['lang'] = $snapshot['language'];
        }
        return $query;
    };
    $gallery_selection = static function ( $selection, $material ) use ( $id, $snapshot ) {
        return $material === (int) $id ? $snapshot['media'] : $selection;
    };
    $previous_post = $GLOBALS['post'] ?? null;
    $GLOBALS['post'] = get_post( $id );
    add_filter( 'query_loop_block_query_vars', $query_language, PHP_INT_MAX - 1 );
    add_filter( 'offside_gallery_snapshot_selection', $gallery_selection, 10, 2 );
    add_filter( 'pre_render_block', 'offside_snapshot_topic_block', 10, 2 );
    try {
        $snapshot['content_html'] = apply_filters( 'the_content', get_post_field( 'post_content', $id ) );
    } finally {
        remove_filter( 'query_loop_block_query_vars', $query_language, PHP_INT_MAX - 1 );
        remove_filter( 'offside_gallery_snapshot_selection', $gallery_selection, 10 );
        remove_filter( 'pre_render_block', 'offside_snapshot_topic_block', 10 );
        $GLOBALS['post'] = $previous_post;
    }
    $snapshot['public_query_policy'] = 1;
    $snapshot['gallery_policy'] = 2;
    $snapshot['embed_policy'] = 1;
    $snapshot['topic_policy'] = 1;
    $snapshot['featured_html'] = get_the_post_thumbnail( $id, 'large' );
    if ( function_exists( 'offside_seo_snapshot_image' ) ) { $snapshot['seo_image'] = offside_seo_snapshot_image( $id, $snapshot ); }
    $snapshot['related'] = array_map( function ( $post ) { return array( 'id' => $post->ID, 'title' => get_the_title( $post ), 'url' => get_permalink( $post ) ); }, offside_get_related_investigations( $id ) );
    return $snapshot;
}
function offside_wf_store_publication( $id, $snapshot ) {
    update_post_meta( $id, '_offside_wf_public', $snapshot );
    $locks = get_option( 'offside_wf_media_locks', array( 'ids' => array(), 'files' => array() ) );
    foreach ( $snapshot['media'] as $media ) {
        $locks['ids'][ $media['id'] ] = true;
        foreach ( offside_media_snapshot_paths( $media ) as $path => $hash ) { $locks['files'][ $path ] = true; }
    }
    foreach ( $snapshot['terms']['investigation_topic'] ?? array() as $term ) { $locks['topics'][ $term['id'] ] = true; }
    update_option( 'offside_wf_media_locks', $locks, false );
    return $snapshot;
}
function offside_wf_freeze( $id ) { return offside_wf_store_publication( $id, offside_wf_candidate( $id ) ); }
function offside_wf_media_locked( $id, $locks = null ) {
    $locks = $locks ?? get_option( 'offside_wf_media_locks', array() );
    return ! empty( $locks['ids'][ $id ] ) || ! empty( $locks['files'][ wp_normalize_path( (string) get_attached_file( $id ) ) ] );
}
function offside_wf_log( $id, $action ) {
    $log = get_post_meta( $id, '_offside_wf_log', true ) ?: array();
    $log[] = array( 'action' => $action, 'user' => get_current_user_id(), 'at' => gmdate( DATE_ATOM ) );
    update_post_meta( $id, '_offside_wf_log', $log );
}
function offside_wf_invalidate( $id ) {
    if ( ! offside_wf_type( $id ) || get_post_status( $id ) === 'publish' ) { return; }
    offside_wf_internal( function () use ( $id ) {
        if ( get_post_status( $id ) === 'offside_approved' ) { wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); offside_wf_log( $id, 'approval_invalidated' ); }
        delete_post_meta( $id, '_offside_wf_approval' );
        delete_post_meta( $id, '_offside_wf_candidate' );
        delete_post_meta( $id, '_offside_wf_reviewed' );
    } );
}
function offside_wf_touch( $id ) {
    if ( ! offside_wf_enabled() || offside_wf_trusted() || ! offside_wf_type( $id ) ) { return; }
    $approval = get_post_meta( $id, '_offside_wf_approval', true );
    $reviewed = get_post_meta( $id, '_offside_wf_reviewed', true );
    if ( ( $approval && $approval !== offside_wf_hash( $id ) ) || ( $reviewed && $reviewed !== offside_wf_hash( $id ) ) ) { offside_wf_invalidate( $id ); }
}
