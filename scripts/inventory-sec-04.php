<?php
/** Read-only inventory of gallery sources and stored HTML. Emits record IDs and counts, never content. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/load-local-wordpress.php';

function sec04_source_signals( $body ) {
    $signals = array();
    if ( offside_gallery_shortcodes( $body ) ) { $signals['shortcode'] = true; }
    $blocks = parse_blocks( $body );
    while ( $blocks ) {
        $block = array_pop( $blocks );
        $name = $block['blockName'];
        if ( $name === 'core/gallery' ) {
            $signals[ empty( $block['attrs']['dynamicContent'] ) ? 'static_block' : 'dynamic_block' ] = true;
        }
        if ( in_array( $name, array( 'core/block', 'core/pattern', 'core/template-part' ), true ) ) {
            $signals['references'] = true;
        }
        foreach ( $block['innerBlocks'] as $inner ) { $blocks[] = $inner; }
    }
    return $signals;
}

function sec04_frozen_signals( $snapshot, $public ) {
    $signals = array();
    $html = $snapshot['content_html'];
    $tags = new WP_HTML_Tag_Processor( $html );
    while ( $tags->next_tag() ) {
        $classes = (string) $tags->get_attribute( 'class' );
        if ( preg_match( '/(?:^|\s)(?:gallery|gallery-item|gallery-icon|gallery-caption|galleryid-\d+)(?:\s|$)/', $classes ) ) {
            $signals['classic_html'] = true;
        }
        if ( $tags->has_class( 'wp-block-gallery' ) ) { $signals['block_html'] = true; }
        if ( $tags->get_tag() !== 'IMG' || ! preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $classes, $match ) ) { continue; }
        $id = (int) $match[1];
        if ( ! offside_media_public( $id ) && ( $public || ! isset( $snapshot['media'][ $id ] ) ) ) {
            $signals['image_without_expected_record_access'][] = $id;
        }
    }
    if ( ! empty( $signals['image_without_expected_record_access'] ) ) {
        $signals['image_without_expected_record_access'] = array_values( array_unique( $signals['image_without_expected_record_access'] ) );
    }
    if ( $public ) {
        foreach ( offside_media_link_paths( $html ) as $path ) {
            if ( ! offside_media_file_public( wp_upload_dir()['basedir'] . '/' . $path ) ) {
                $signals['ungranted_upload_urls'] = ( $signals['ungranted_upload_urls'] ?? 0 ) + 1;
            }
        }
    }
    return $signals;
}

$result = array( 'sources' => array(), 'snapshots' => array() );
$source_hash = hash_init( 'sha256' );
$types = "'investigation','offside_change','page','post','wp_block','wp_template','wp_template_part','revision'";
foreach ( $wpdb->get_results( "SELECT ID,post_type,post_status,post_content FROM {$wpdb->posts} WHERE post_type IN ($types) AND post_status <> 'auto-draft' ORDER BY ID" ) as $post ) {
    hash_update( $source_hash, serialize( $post ) );
    $bucket = &$result['sources'][ $post->post_type ];
    $bucket['count'] = ( $bucket['count'] ?? 0 ) + 1;
    $signals = sec04_source_signals( $post->post_content );
    if ( $signals ) { $bucket['matches'][ $post->ID ] = array( 'status' => $post->post_status ) + $signals; }
    unset( $bucket );
}
$result['source_sha256'] = hash_final( $source_hash );
$digests = array();
$rows = $wpdb->get_results( "SELECT post_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_offside_wf_public','_offside_wf_candidate') ORDER BY meta_id" );
foreach ( $rows as $row ) {
    $bucket = &$result['snapshots'][ $row->meta_key ];
    $bucket['count'] = ( $bucket['count'] ?? 0 ) + 1;
    $digests[ $row->meta_key ] ??= hash_init( 'sha256' );
    hash_update( $digests[ $row->meta_key ], serialize( $row ) );
    $snapshot = maybe_unserialize( $row->meta_value );
    if ( ! is_array( $snapshot ) || ! is_string( $snapshot['core']['post_content'] ?? null ) || ! is_string( $snapshot['content_html'] ?? null ) ) {
        $bucket['unreadable'][] = (int) $row->post_id;
    } else {
        $signals = sec04_source_signals( $snapshot['core']['post_content'] )
            + sec04_frozen_signals( $snapshot, $row->meta_key === '_offside_wf_public' );
        if ( $signals ) { $bucket['matches'][ $row->post_id ] = $signals; }
    }
    unset( $bucket );
}
foreach ( $digests as $key => $digest ) { $result['snapshots'][ $key ]['sha256'] = hash_final( $digest ); }
echo wp_json_encode( $result, JSON_THROW_ON_ERROR ) . PHP_EOL;
