<?php
/** Read-only editorial embed inventory. Prints post IDs, classes of use and public Vimeo IDs. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/load-local-wordpress.php';
if ( ! function_exists( 'offside_embed_source_features' ) ) {
    require dirname( __DIR__ ) . '/wp-content/plugins/offside-core/includes/editorial-embeds.php';
}
function n1_inventory_features( $source, $html = '' ) {
    $features = offside_embed_source_features( $source );
    $tags = new WP_HTML_Tag_Processor( $html );
    $ids = array();
    while ( $tags->next_tag() ) {
        if ( $tags->has_class( 'wp-block-rss' ) ) { $features['frozen_rss'] = true; }
        $tag = $tags->get_tag();
        if ( ! in_array( $tag, array( 'IFRAME', 'EMBED', 'OBJECT' ), true ) ) { continue; }
        $url = $tags->get_attribute( 'src' );
        if ( $tag === 'IFRAME' && is_string( $url ) && ! $tags->get_attribute( 'srcdoc' )
            && preg_match( '~\Ahttps://player\.vimeo\.com/video/([1-9][0-9]{0,19})(?:\?(?:app_id=[0-9]+|autoplay=0|dnt=1)(?:&(?:app_id=[0-9]+|autoplay=0|dnt=1))*)?\z~D', $url, $match )
            && ! str_contains( (string) $tags->get_attribute( 'allow' ), 'autoplay' ) ) {
            $ids[] = $match[1];
        } else {
            $features['frozen_other_player'] = true;
        }
    }
    if ( ! empty( $features['vimeo'] ) ) {
        preg_match_all( '~https://(?:www\.)?vimeo\.com/([1-9][0-9]{0,19})(?=[/"\s<\]]|$)~i', $source, $urls );
        $ids = array_merge( $ids, $urls[1] );
    }
    $review = array_diff_key( $features, array( 'vimeo' => true ) );
    return $features || $ids ? array( 'signals' => array_keys( $features ), 'vimeo_ids' => array_values( array_unique( $ids ) ), 'incompatible' => (bool) $review ) : null;
}
$out = array( 'sources' => array(), 'snapshots' => array() );
$content_digest = hash_init( 'sha256' );
foreach ( $wpdb->get_results( "SELECT ID,post_type,post_status,post_content FROM {$wpdb->posts}
    WHERE post_type IN ('investigation','offside_change','page','post','wp_block','wp_template','wp_template_part','revision') AND post_status<>'auto-draft' ORDER BY ID" ) as $post ) {
    $out['sources']['count'] = ( $out['sources']['count'] ?? 0 ) + 1;
    hash_update( $content_digest, serialize( $post ) );
    $features = n1_inventory_features( $post->post_content );
    if ( $features ) { $out['sources']['matches'][ $post->ID ] = array( 'type' => $post->post_type, 'status' => $post->post_status ) + $features; }
}
$out['sources']['sha256'] = hash_final( $content_digest );
foreach ( array( '_offside_wf_public', '_offside_wf_candidate' ) as $key ) {
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s ORDER BY meta_id", $key ) );
    $out['snapshots'][ $key ] = array( 'count' => count( $rows ), 'sha256' => hash( 'sha256', serialize( $rows ) ) );
    foreach ( $rows as $row ) {
        $snapshot = maybe_unserialize( $row->meta_value );
        if ( ! is_array( $snapshot ) || ! is_string( $snapshot['content_html'] ?? null ) ) {
            $out['snapshots'][ $key ]['unreadable'][] = (int) $row->post_id;
            continue;
        }
        $features = n1_inventory_features( $snapshot['core']['post_content'] ?? '', $snapshot['content_html'] );
        if ( $features ) {
            $out['snapshots'][ $key ]['matches'][ $row->post_id ] = $features + array( 'status' => get_post_status( $row->post_id ),
                'requires_review_before_publish' => $key === '_offside_wf_candidate' && ! offside_embed_snapshot_safe( $snapshot ) );
        }
    }
}
echo wp_json_encode( $out, JSON_THROW_ON_ERROR ) . PHP_EOL;
