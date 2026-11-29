<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
if ( ! offside_media_root() ) { throw new RuntimeException( 'Private storage must exist outside webroot.' ); }
offside_wf_lock();
offside_wf_internal( function () {
    foreach ( get_posts( array( 'post_type' => array( 'investigation', 'offside_change' ), 'post_status' => array( 'draft', 'pending', 'offside_approved', 'publish' ), 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) {
        offside_media_bind( $post->ID );
        $snapshot = get_post_meta( $post->ID, '_offside_wf_public', true );
        if ( $snapshot && $post->post_status === 'publish' ) {
            foreach ( $snapshot['media'] as $id => $media ) { $snapshot['media'][ $id ] = offside_wf_media( $id ); }
            offside_wf_store_publication( $post->ID, $snapshot );
        }
        if ( $post->post_status === 'offside_approved' && get_post_meta( $post->ID, '_offside_wf_approval', true ) !== offside_wf_hash( $post->ID ) ) { offside_wf_invalidate( $post->ID ); }
    }
    // Preserve already published non-workflow media, without exposing old drafts.
    $locks = get_option( 'offside_wf_media_locks', array() );
    foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) { foreach ( offside_wf_media_ids( $post->ID ) as $id ) { $locks['ids'][ $id ] = true; } }
    update_option( 'offside_wf_media_locks', $locks, false );
    update_option( 'offside_private_media_enabled', true, false );
} );
echo "Private media enabled; existing public snapshots and URLs preserved.\n";
