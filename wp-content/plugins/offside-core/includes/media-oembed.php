<?php
defined( 'ABSPATH' ) || exit;

function offside_oembed_private_attachment( $id ) {
    return $id > 0 && get_post_type( $id ) === 'attachment' && ! offside_media_public( $id );
}

function offside_oembed_private_url( $url ) {
    // Match the provider and proxy's native resolution, including its extension hook.
    $id = (int) apply_filters( 'oembed_request_post_id', url_to_postid( $url ), $url );
    return offside_oembed_private_attachment( $id );
}

// WordPress invokes this policy before constructing provider data and discovery links.
add_filter( 'is_post_embeddable', function ( $embeddable, $post ) {
    return $embeddable && ! offside_oembed_private_attachment( $post->ID );
}, PHP_INT_MAX, 2 );

// The authenticated proxy may return a transient before calling the provider.
add_filter( 'rest_dispatch_request', function ( $response, $request ) {
    if ( strcasecmp( $request->get_route(), '/oembed/1.0/proxy' ) === 0 && is_string( $request['url'] )
        && offside_oembed_private_url( $request['url'] ) ) {
        return new WP_Error( 'oembed_invalid_url', get_status_header_desc( 404 ), array( 'status' => 404 ) );
    }
    return $response;
}, 10, 2 );

// Gutenberg and classic content may already have cached HTML for a local URL.
add_filter( 'embed_oembed_html', function ( $html, $url ) {
    return offside_oembed_private_url( $url ) ? '' : $html;
}, 5, 2 );
add_filter( 'embed_maybe_make_link', function ( $html, $url ) {
    return offside_oembed_private_url( $url ) ? '' : $html;
}, 5, 2 );
add_filter( 'pre_oembed_result', function ( $html, $url ) {
    return offside_oembed_private_url( $url ) ? false : $html;
}, 5, 2 );
