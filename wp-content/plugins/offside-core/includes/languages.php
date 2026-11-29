<?php
defined( 'ABSPATH' ) || exit;

add_filter( 'pll_get_post_types', function ( $types ) { $types['investigation'] = 'investigation'; $types['offside_change'] = 'offside_change'; return $types; } );
add_filter( 'pll_get_taxonomies', function ( $types ) { $types['investigation_topic'] = 'investigation_topic'; return $types; } );

// These editorial values belong to one language version; never copy or sync them.
add_filter( 'pll_copy_post_metas', function ( $keys, $sync, $from ) {
    if ( offside_wf_type( $from ) ) {
        $keys = array_filter( $keys, function ( $key ) { return ! str_starts_with( $key, '_offside_' ); } );
    }
    return $keys;
}, 10, 3 );

/** Exact published translations only, even when the viewer is logged in. */
function offside_get_translation_links( $post_id ) {
    if ( ! function_exists( 'pll_get_post_translations' ) ) { return array(); }
    $links = array();
    foreach ( pll_get_post_translations( $post_id ) as $lang => $id ) {
        $post = get_post( $id );
        if ( ! $post || $post->post_status !== 'publish' || $post->post_password !== '' || ! is_post_publicly_viewable( $post ) ) { continue; }
        $links[ $lang ] = array( 'id' => $id, 'url' => get_permalink( $id ), 'label' => $lang === 'uk' ? 'Українська' : 'English' );
    }
    return $links;
}
