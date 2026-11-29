<?php
defined( 'ABSPATH' ) || exit;

function offside_page_media_ids( $id ) {
    return offside_media_select_urls( get_post_field( 'post_content', $id ), offside_wf_media_ids( $id, false ), $id );
}

/** Native Pages publish directly; investigation grants still use approved snapshots. */
function offside_page_media_publish( $id, $post ) {
    if ( $post->post_type !== 'page' || $post->post_status !== 'publish' || $post->post_password !== '' || wp_is_post_revision( $id ) ) { return; }
    // Run after native REST additional fields (including featured_media) are saved.
    // Uploads and autosave revisions never reach this branch for their parent Page.
    $ids = offside_page_media_ids( $id );
    if ( ! $ids ) { return; }
    $clean = offside_clean_material( $id ); if ( is_wp_error( $clean ) ) { offside_wf_deny( $clean->get_error_message() ); }
    offside_wf_lock();
    offside_media_bind( $id );
    $locks = get_option( 'offside_wf_media_locks', array( 'ids' => array(), 'files' => array() ) ); $before = $locks;
    foreach ( $ids as $attachment ) {
        if ( get_post_type( $attachment ) !== 'attachment' ) { continue; }
        $locks['ids'][ $attachment ] = true;
        foreach ( offside_media_current_attachment_paths( $attachment ) as $relative ) { $locks['files'][ wp_normalize_path( wp_upload_dir()['basedir'] . '/' . $relative ) ] = true; }
    }
    // Append-only: reusing an already public file in a Draft never revokes access.
    if ( $locks !== $before ) { offside_wf_internal( function () use ( $locks ) { update_option( 'offside_wf_media_locks', $locks, false ); } ); }
}
add_action( 'wp_after_insert_post', 'offside_page_media_publish', 1000, 2 );
