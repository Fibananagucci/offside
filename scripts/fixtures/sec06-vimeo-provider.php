<?php
/** Offline oEmbed response for the fixed public Vimeo sample on an isolated restore. */
defined( 'ABSPATH' ) || exit;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
    if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || get_option( 'home' ) !== 'http://127.0.0.1:8170' ) { return $pre; }
    $parts = wp_parse_url( $url );
    parse_str( $parts['query'] ?? '', $query );
    if ( ( $parts['scheme'] ?? '' ) !== 'https' || ( $parts['host'] ?? '' ) !== 'vimeo.com'
        || ( $parts['path'] ?? '' ) !== '/api/oembed.json' || ( $query['url'] ?? '' ) !== 'https://vimeo.com/1084537' ) { return $pre; }
    return array( 'headers' => array( 'content-type' => 'application/json' ), 'response' => array( 'code' => 200, 'message' => 'OK' ),
        'body' => wp_json_encode( array( 'version' => '1.0', 'type' => 'video', 'provider_name' => 'Vimeo', 'title' => 'SEC-06 offline Vimeo fixture',
            'width' => 640, 'height' => 360, 'html' => '<iframe src="https://player.vimeo.com/video/1084537" width="640" height="360" allowfullscreen></iframe>' ) ) );
}, 10, 3 );
