<?php
defined( 'ABSPATH' ) || exit;

function offside_wf_state( $id ) {
    $post = get_post( $id ); $actions = array();
    if ( $post->post_status === 'publish' && offside_wf_can_work( $id ) ) { $actions[] = 'start_change'; if ( function_exists( 'pll_get_post' ) && ! pll_get_post( $id, pll_get_post_language( $id ) === 'uk' ? 'en' : 'uk' ) ) { $actions[] = 'create_translation'; } }
    if ( offside_wf_can_edit( $id ) && in_array( $post->post_status, array( 'draft', 'auto-draft' ), true ) ) { $actions[] = 'submit'; }
    if ( $post->post_status === 'pending' && offside_wf_role( 'editor' ) && offside_wf_can_work( $id ) ) { $actions[] = 'ready'; $actions[] = 'return'; }
    if ( $post->post_status === 'offside_approved' && offside_wf_role( 'editor' ) && offside_wf_can_work( $id ) ) { $actions[] = 'return'; }
    if ( offside_wf_publisher() && offside_wf_can_work( $id ) ) {
        if ( $post->post_status === 'pending' && get_post_meta( $id, '_offside_wf_reviewed', true ) ) { $actions[] = 'approve'; }
        if ( $post->post_status === 'offside_approved' ) { $actions[] = 'publish'; }
        if ( in_array( $post->post_status, array( 'pending', 'offside_approved' ), true ) ) { $actions[] = 'return'; }
    }
    return array( 'id' => $id, 'status' => $post->post_status, 'can_edit' => offside_wf_can_edit( $id ), 'list_url' => admin_url( 'edit.php?post_type=' . $post->post_type ), 'reviewed' => (bool) get_post_meta( $id, '_offside_wf_reviewed', true ), 'origin' => (int) get_post_meta( $id, '_offside_wf_origin', true ), 'applied' => get_post_meta( $id, '_offside_wf_applied', true ), 'stage' => offside_ui_stage( $id ), 'actions' => array_values( array_unique( $actions ) ), 'preview' => html_entity_decode( wp_nonce_url( admin_url( 'admin-post.php?action=offside_preview&id=' . $id ), 'offside_preview_' . $id ) ), 'log' => get_post_meta( $id, '_offside_wf_log', true ) ?: array() );
}
function offside_wf_start_change( $source_id ) {
    if ( get_post_type( $source_id ) !== 'investigation' || get_post_status( $source_id ) !== 'publish' || ! offside_wf_can_work( $source_id ) ) { return offside_wf_error( 'Cannot prepare changes for this publication.' ); }
    $existing = get_posts( array( 'post_type' => 'offside_change', 'post_status' => array( 'draft', 'pending', 'offside_approved' ), 'numberposts' => 1, 'suppress_filters' => true, 'meta_query' => array( array( 'key' => '_offside_wf_origin', 'value' => $source_id ), array( 'key' => '_offside_wf_applied', 'compare' => 'NOT EXISTS' ) ) ) );
    if ( $existing ) { return array( 'id' => $existing[0]->ID, 'edit_url' => get_edit_post_link( $existing[0]->ID, 'raw' ) ); }
    return offside_wf_internal( function () use ( $source_id ) {
        $source = get_post( $source_id );
        $core = array_intersect_key( (array) $source, array_flip( offside_wf_core_fields() ) );
        $core['post_type'] = 'offside_change'; $core['post_status'] = 'draft';
        $core['post_name'] = 'change-' . $source_id . '-' . wp_generate_password( 8, false );
        $id = wp_insert_post( wp_slash( $core ), true );
        if ( is_wp_error( $id ) ) { return $id; }
        foreach ( offside_wf_meta( $source_id ) as $key => $values ) { foreach ( $values as $value ) { add_post_meta( $id, $key, wp_slash( $value ) ); } }
        update_post_meta( $id, '_offside_wf_origin', $source_id );
        update_post_meta( $id, '_offside_wf_owner', $source->post_author );
        $public = offside_wf_publication( $source_id );
        update_post_meta( $id, '_offside_wf_base', $public['hash'] ?? '' );
        update_post_meta( $id, '_offside_target_slug', $source->post_name );
        update_post_meta( $id, '_offside_caption_override', true );
        update_post_meta( $id, '_offside_image_caption', $public['caption'] ?? '' );
        if ( function_exists( 'pll_set_post_language' ) ) { pll_set_post_language( $id, pll_get_post_language( $source_id ) ); }
        foreach ( array( 'investigation_topic' ) as $tax ) { wp_set_object_terms( $id, wp_get_object_terms( $source_id, $tax, array( 'fields' => 'ids' ) ), $tax ); }
        offside_wf_log( $id, 'change_created' );
        return array( 'id' => $id, 'edit_url' => get_edit_post_link( $id, 'raw' ) );
    } );
}
function offside_wf_clone_media( $id ) {
    if ( ! offside_wf_can_edit( $id ) ) { return offside_wf_error( 'Save changes in a non-public editorial copy first.' ); }
    $media_id = get_post_thumbnail_id( $id ); $file = get_attached_file( $media_id ); $uploads = wp_upload_dir();
    $real = $file ? realpath( $file ) : false; $base = realpath( $uploads['basedir'] );
    if ( ! $real || ! $base || ! str_starts_with( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $base ) ) ) ) { return offside_wf_error( 'A local featured media file is required.', 400 ); }
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $new_file = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], 'offside-copy-' . basename( $file ) );
    if ( ! copy( $real, $new_file ) ) { return offside_wf_error( 'Could not create independent media file.', 500 ); }
    $new_id = wp_insert_attachment( array( 'post_title' => get_the_title( $media_id ) . ' — copy', 'post_excerpt' => wp_get_attachment_caption( $media_id ), 'post_mime_type' => get_post_mime_type( $media_id ), 'post_status' => 'inherit', 'post_author' => get_current_user_id() ), $new_file, 0, true );
    if ( is_wp_error( $new_id ) ) { return $new_id; }
    wp_update_attachment_metadata( $new_id, wp_generate_attachment_metadata( $new_id, $new_file ) );
    update_post_meta( $new_id, '_wp_attachment_image_alt', get_post_meta( $media_id, '_wp_attachment_image_alt', true ) );
    if ( function_exists( 'pll_set_post_language' ) ) { pll_set_post_language( $new_id, pll_get_post_language( $id ) ); }
    set_post_thumbnail( $id, $new_id );
    return array( 'media_id' => $new_id );
}
function offside_wf_create_translation( $id ) {
    $lang = pll_get_post_language( $id );
    if ( ! in_array( $lang, array( 'uk', 'en' ), true ) ) { return offside_wf_error( 'Assign a supported language first.', 409 ); }
    $target_lang = $lang === 'uk' ? 'en' : 'uk';
    return offside_wf_internal( function () use ( $id, $lang, $target_lang ) {
        $translation = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_author' => get_current_user_id(), 'post_title' => 'Translation draft / Чернетка перекладу: ' . get_the_title( $id ) ), true );
        if ( is_wp_error( $translation ) ) { return $translation; }
        pll_set_post_language( $translation, $target_lang );
        pll_save_post_translations( array( $lang => $id, $target_lang => $translation ) );
        offside_wf_log( $translation, 'translation_draft_created' );
        return array( 'id' => $translation, 'edit_url' => get_edit_post_link( $translation, 'raw' ) );
    } );
}
function offside_wf_publish( $id ) {
    global $wpdb;
    $clean = offside_clean_material( $id ); if ( is_wp_error( $clean ) ) { return $clean; }
    $approved = get_post_meta( $id, '_offside_wf_approval', true );
    if ( ! $approved || $approved !== offside_wf_hash( $id ) ) { offside_wf_invalidate( $id ); return offside_wf_error( 'Content or media changed after approval. Review again.', 409 ); }
    $candidate = get_post_meta( $id, '_offside_wf_candidate', true );
    if ( ! is_array( $candidate ) || ( $candidate['hash'] ?? '' ) !== $approved || offside_wf_snapshot_hash( $candidate ) !== $approved ) {
        offside_wf_invalidate( $id ); return offside_wf_error( 'The approved snapshot differs from the reviewed content. Review again.', 409 );
    }
    if ( ! offside_query_loop_snapshot_safe( $candidate ) ) {
        return offside_wf_error( 'Return this Query Loop to Draft and review it again with the current query policy.', 409 );
    }
    if ( ! offside_gallery_snapshot_safe( $candidate ) ) {
        return offside_wf_error( 'Return this gallery to Draft and review it again with the current media policy.', 409 );
    }
    if ( ! offside_embed_snapshot_safe( $candidate ) ) {
        return offside_wf_error( 'Поверніть матеріал у Draft і повторно погодьте вставки. / Return to Draft and review the embeds again.', 409 );
    }
    if ( ! offside_topic_snapshot_safe( $candidate ) ) {
        return offside_wf_error( 'Поверніть матеріал у Draft і повторно погодьте блоки тем. / Return to Draft and review the topic blocks again.', 409 );
    }
    $links = offside_media_validate_live_links( $candidate['content_html'], array_keys( $candidate['media'] ) );
    if ( $links ) { return $links; }
    $origin = (int) get_post_meta( $id, '_offside_wf_origin', true );
    $target = $origin ?: $id;
    if ( $origin && ( offside_wf_publication( $origin )['hash'] ?? '' ) !== get_post_meta( $id, '_offside_wf_base', true ) ) { return offside_wf_error( 'The live version changed. Start from the current publication.', 409 ); }
    if ( strtotime( $candidate['core']['post_date_gmt'] . ' UTC' ) > time() + 60 ) { return offside_wf_error( 'Scheduled publication is not implemented. Choose a current or past publication date.', 409 ); }
    $wpdb->query( 'START TRANSACTION' );
    try {
        $result = offside_wf_internal( function () use ( $target, $id, $origin, $candidate ) {
            $core = $candidate['core']; $core['ID'] = $target; $core['post_type'] = 'investigation'; $core['post_status'] = 'publish'; $core['edit_date'] = true;
            $result = wp_update_post( wp_slash( $core ), true );
            if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
            if ( get_post_field( 'post_name', $target ) !== $candidate['core']['post_name'] ) { throw new RuntimeException( 'Public slug collision; choose a different slug and review again.' ); }
            foreach ( array_keys( offside_wf_meta( $target ) ) as $key ) { delete_post_meta( $target, $key ); }
            foreach ( $candidate['meta'] as $key => $values ) { foreach ( $values as $value ) { add_post_meta( $target, $key, wp_slash( $value ) ); } }
            foreach ( $candidate['terms'] as $tax => $terms ) { wp_set_object_terms( $target, array_map( 'intval', array_column( $terms, 'id' ) ), $tax, false ); }
            offside_wf_store_publication( $target, $candidate );
            offside_wf_log( $target, $origin ? 'approved_change_applied' : 'first_publication' );
            if ( $origin ) { update_post_meta( $id, '_offside_wf_applied', gmdate( DATE_ATOM ) ); wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); offside_wf_log( $id, 'applied_to_' . $origin ); }
            return array( 'id' => $target, 'public_url' => get_permalink( $target ) );
        } );
        $wpdb->query( 'COMMIT' ); clean_post_cache( $target );
        return $result;
    } catch ( Throwable $error ) { $wpdb->query( 'ROLLBACK' ); clean_post_cache( $target ); return offside_wf_error( $error->getMessage(), 409 ); }
}
function offside_wf_action( $id, $action ) {
    if ( ! function_exists( 'pll_get_post_language' ) ) { return offside_wf_error( 'Polylang must be active before editorial transitions.', 503 ); }
    offside_wf_lock(); clean_post_cache( $id );
    if ( ! offside_wf_enabled() || ! offside_wf_type( $id ) || ! offside_wf_can_work( $id ) ) { return offside_wf_error( 'Editorial access denied.' ); }
    if ( $action === 'clone_media' ) { return offside_wf_clone_media( $id ); }
    if ( ! in_array( $action, offside_wf_state( $id )['actions'], true ) ) { return offside_wf_error( 'This role or current status does not permit that transition.' ); }
    if ( $action === 'start_change' ) { return offside_wf_start_change( $id ); }
    if ( $action === 'create_translation' ) { return offside_wf_create_translation( $id ); }
    if ( in_array( $action, array( 'submit', 'ready', 'approve', 'publish' ), true ) ) {
        $owner = get_post_type( $id ) === 'offside_change' ? (int) get_post_meta( $id, '_offside_wf_owner', true ) : (int) get_post_field( 'post_author', $id );
        $error = offside_gallery_validate( get_post_field( 'post_content', $id ), $id, $owner );
        if ( $error ) { return $error; }
        $error = offside_embed_validate( get_post_field( 'post_content', $id ) );
        if ( $error ) { return $error; }
    }
    if ( in_array( $action, array( 'ready', 'approve' ), true ) ) {
        $links = offside_media_validate_live_links( get_post_field( 'post_content', $id ), offside_wf_media_ids( $id ) );
        if ( $links ) { return $links; }
    }
    if ( $action === 'publish' ) { return offside_wf_publish( $id ); }
    if ( in_array( $action, array( 'ready', 'approve' ), true ) ) { $clean = offside_clean_material( $id ); if ( is_wp_error( $clean ) ) { return $clean; } }
    if ( $action === 'approve' && ! in_array( pll_get_post_language( $id ), array( 'uk', 'en' ), true ) ) { return offside_wf_error( 'Select Ukrainian or English before approval.', 409 ); }
    if ( $action === 'approve' && get_post_meta( $id, '_offside_wf_reviewed', true ) !== offside_wf_hash( $id ) ) { offside_wf_invalidate( $id ); return offside_wf_error( 'The reviewed content changed. Editor must check it again.', 409 ); }
    return offside_wf_internal( function () use ( $id, $action ) {
        if ( $action === 'submit' ) { wp_update_post( array( 'ID' => $id, 'post_status' => 'pending' ) ); delete_post_meta( $id, '_offside_wf_reviewed' ); }
        if ( $action === 'ready' ) { update_post_meta( $id, '_offside_wf_reviewed', offside_wf_hash( $id ) ); }
        if ( $action === 'return' ) { wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); delete_post_meta( $id, '_offside_wf_approval' ); delete_post_meta( $id, '_offside_wf_candidate' ); delete_post_meta( $id, '_offside_wf_reviewed' ); }
        if ( $action === 'approve' ) {
            wp_update_post( array( 'ID' => $id, 'post_status' => 'offside_approved' ) );
            update_post_meta( $id, '_offside_wf_approval', offside_wf_hash( $id ) );
            update_post_meta( $id, '_offside_wf_candidate', offside_wf_candidate( $id ) );
        }
        // A handoff must not leave the previous role's native edit lock behind.
        if ( in_array( $action, array( 'submit', 'ready', 'return' ), true ) ) { delete_post_meta( $id, '_edit_lock' ); }
        offside_wf_log( $id, $action );
        return array_merge( offside_wf_state( $id ), array( 'handoff' => in_array( $action, array( 'submit', 'ready', 'return' ), true ) ) );
    } );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'offside/v1', '/workflow/(?P<id>\d+)', array(
        'methods' => array( 'GET', 'POST' ),
        'permission_callback' => function ( $request ) { return offside_wf_type( $request['id'] ) && offside_wf_can_work( $request['id'] ); },
        'callback' => function ( $request ) { return $request->get_method() === 'GET' ? offside_wf_state( (int) $request['id'] ) : offside_wf_action( (int) $request['id'], sanitize_key( $request['operation'] ?? '' ) ); },
    ) );
    register_rest_route( 'offside/v1', '/authors', array( 'methods' => 'GET', 'permission_callback' => function () { return current_user_can( 'edit_others_investigations' ); }, 'callback' => function () { return array_values( array_map( function ( $user ) { return array( 'id' => $user->ID, 'name' => $user->display_name ); }, array_filter( get_users(), function ( $user ) { return ! empty( $user->allcaps['edit_investigations'] ); } ) ) ); } ) );
} );
add_action( 'admin_post_offside_workflow', function () {
    $id = absint( $_REQUEST['id'] ?? 0 ); check_admin_referer( 'offside_workflow_' . $id );
    $operation = sanitize_key( $_REQUEST['operation'] ?? '' );
    if ( $_SERVER['REQUEST_METHOD'] !== 'POST' && ! in_array( $operation, array( 'start_change', 'create_translation' ), true ) ) { offside_wf_deny( 'Use POST for editorial transitions.' ); }
    $result = offside_wf_action( $id, $operation );
    if ( is_wp_error( $result ) ) { offside_wf_deny( $result->get_error_message() ); }
    wp_safe_redirect( $result['edit_url'] ?? admin_url( 'post.php?post=' . $id . '&action=edit' ) ); exit;
} );
add_filter( 'post_row_actions', function ( $actions, $post ) {
    if ( offside_wf_enabled() && $post->post_type === 'investigation' && $post->post_status === 'publish' && offside_wf_can_work( $post->ID ) ) {
        $url = wp_nonce_url( admin_url( 'admin-post.php?action=offside_workflow&operation=start_change&id=' . $post->ID ), 'offside_workflow_' . $post->ID );
        $actions['offside_change'] = '<a href="' . esc_url( $url ) . '">Підготувати правки / Prepare changes</a>';
        if ( in_array( 'create_translation', offside_wf_state( $post->ID )['actions'], true ) ) { $translation_url = wp_nonce_url( admin_url( 'admin-post.php?action=offside_workflow&operation=create_translation&id=' . $post->ID ), 'offside_workflow_' . $post->ID ); $actions['offside_translation'] = '<a href="' . esc_url( $translation_url ) . '">Додати чернетку перекладу</a>'; }
    }
    return $actions;
}, 20, 2 );
add_filter( 'display_post_states', function ( $states, $post ) {
    if ( offside_wf_type( $post->ID ) ) {
        if ( $post->post_status === 'offside_approved' ) { $states['offside_approved'] = 'Approved'; }
        if ( $post->post_type === 'offside_change' ) { $states['origin'] = 'Редакція #' . get_post_meta( $post->ID, '_offside_wf_origin', true ); }
        if ( get_post_meta( $post->ID, '_offside_wf_applied', true ) ) { $states['applied'] = 'Applied — read only'; }
    }
    return $states;
}, 10, 2 );
add_filter( 'preview_post_link', function ( $url, $post ) {
    return offside_wf_enabled() && offside_wf_type( $post->ID ) ? html_entity_decode( wp_nonce_url( admin_url( 'admin-post.php?action=offside_preview&id=' . $post->ID ), 'offside_preview_' . $post->ID ) ) : $url;
}, 10, 2 );
add_action( 'admin_post_offside_preview', function () {
    $id = absint( $_GET['id'] ?? 0 ); check_admin_referer( 'offside_preview_' . $id );
    if ( ! offside_wf_can_work( $id ) ) { offside_wf_deny( 'Private editorial preview.' ); }
    nocache_headers(); header( 'X-Robots-Tag: noindex, nofollow' );
    if ( ! has_action( 'offside_render_saved_preview' ) ) { wp_die( 'The active theme must support the protected Offside preview.', 'Offside', array( 'response' => 503 ) ); }
    do_action( 'offside_render_saved_preview', $id, offside_wf_candidate( $id ) );
    exit;
} );
