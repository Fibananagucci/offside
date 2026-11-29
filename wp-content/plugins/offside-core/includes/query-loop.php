<?php
defined( 'ABSPATH' ) || exit;

// Restrict the context consumed by Query Loop children, including nested blocks.
add_filter( 'render_block_context', function ( $context ) {
    if ( isset( $context['query']['inherit'] ) && ( doing_filter( 'the_content' ) || is_admin() || wp_is_serving_rest_request() ) ) {
        $context['query']['inherit'] = false;
    }
    return $context;
}, PHP_INT_MAX );

add_filter( 'query_loop_block_query_vars', function ( $query, $block ) {
    $query['post_status'] = 'publish';
    $query['has_password'] = false;
    // Core can fetch stickies separately. Keep eligible stickies in the filtered results.
    $query['ignore_sticky_posts'] = true;
    $type = $block->context['query']['postType'] ?? $query['post_type'];
    if ( ! in_array( $type, array( 'post', 'page', 'investigation' ), true )
        || ! in_array( $query['post_type'], array( 'post', 'page', 'investigation' ), true ) ) {
        $query['post__in'] = array( 0 );
    }

    if ( empty( $query['lang'] ) && ! empty( $block->context['postId'] )
        && function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( $query['post_type'] ) ) {
        $language = pll_get_post_language( $block->context['postId'] );
        if ( $language ) { $query['lang'] = $language; }
    }
    return $query;
}, PHP_INT_MAX, 2 );

function offside_query_loop_snapshot_safe( $snapshot ) {
    if ( ( $snapshot['public_query_policy'] ?? null ) === 1 ) { return true; }
    $raw = $snapshot['core']['post_content'] ?? '';
    return ! has_block( 'core/query', $raw ) && ! has_block( 'core/post-template', $raw )
        && ! preg_match( '/\bwp-block-(?:query|post-template)\b/', $snapshot['content_html'] ?? '' );
}
