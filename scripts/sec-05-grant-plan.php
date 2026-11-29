<?php
/** Read-only SEC-05 classification shared by repair and restore. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }

function sec05_grant_plan() {
    global $wpdb;
    $before = offside_media_grants( true );
    $after = $before;
    $root = wp_normalize_path( wp_upload_dir()['basedir'] ) . '/';
    $history = array();
    $active = array();
    $links = array();
    $catalog = offside_media_catalog( true );
    $current = array();
    foreach ( $catalog as $path => $ids ) {
        if ( empty( $before['files'][ $root . $path ] ) ) { continue; }
        foreach ( $ids as $id ) {
            $current[ $id ] ??= offside_media_current_attachment_paths( $id );
            if ( ! in_array( $path, $current[ $id ], true ) ) { $history[ $root . $path ] = true; }
        }
    }

    $frozen = $wpdb->get_results( "SELECT p.ID, p.post_type, p.post_status, p.post_password, m.meta_key, m.meta_value
        FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID
        WHERE m.meta_key IN ('_offside_wf_public','_offside_wf_candidate') ORDER BY m.meta_id" );
    foreach ( $frozen as $row ) {
        $snapshot = maybe_unserialize( $row->meta_value );
        $live = $row->post_type === 'investigation' && $row->post_status === 'publish' && $row->post_password === '' && $row->meta_key === '_offside_wf_public';
        foreach ( (array) ( $snapshot['media'] ?? array() ) as $media ) {
            $selected = offside_media_snapshot_paths( $media );
            if ( ! $selected ) { continue; } // An incomplete old record cannot classify its other files.
            if ( $live ) { $active += $selected; }
            foreach ( array_keys( array_diff_key( $media['files'], $selected ) ) as $path ) {
                if ( str_starts_with( $path, $root ) && ! empty( $before['files'][ $path ] ) ) { $history[ $path ] = true; }
            }
        }
        if ( $live ) {
            $html = implode( "\n", array( $snapshot['core']['post_content'] ?? '', $snapshot['content_html'] ?? '', $snapshot['featured_html'] ?? '' ) );
            foreach ( offside_media_link_paths( $html ) as $path ) { $links[ $root . $path ][] = (int) $row->ID; }
        }
    }
    $pages = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish' AND post_password='' ORDER BY ID" );
    foreach ( $pages as $page ) {
        foreach ( offside_page_media_ids( (int) $page ) as $id ) {
            if ( empty( $before['ids'][ $id ] ) ) { continue; }
            $current[ $id ] ??= offside_media_current_attachment_paths( $id );
            foreach ( $current[ $id ] as $path ) { $active[ $root . $path ] = true; }
        }
        foreach ( offside_media_link_paths( get_post_field( 'post_content', $page ) ) as $path ) { $links[ $root . $path ][] = (int) $page; }
    }

    $remove = array_diff_key( $history, $active );
    $conflicts = array_intersect_key( $links, $remove );
    if ( $remove ) { $after['files'] = array_diff_key( $before['files'], $remove ); }
    return array( 'version' => 1, 'site' => home_url(), 'root' => $root, 'before' => $before, 'after' => $after,
        'remove' => array_keys( $remove ), 'conflicts' => $conflicts,
        'summary' => array( 'file_grants' => count( $before['files'] ?? array() ), 'history_grants' => count( $history ),
            'kept_with_active_selection' => count( array_intersect_key( $history, $active ) ), 'to_remove' => count( $remove ),
            'live_link_conflicts' => count( $conflicts ) ) );
}
