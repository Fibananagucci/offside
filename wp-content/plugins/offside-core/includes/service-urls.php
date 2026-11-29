<?php
/** Ten fixed brief-defined page routes, not a general shared-slug implementation. */
defined( 'ABSPATH' ) || exit;
function offside_service_definitions() {
    return array( 'about_page' => 'about', 'contact_page' => 'contact', 'editorial_page' => 'editorial-policy', 'corrections_page' => 'corrections', 'privacy_page' => 'privacy' );
}
function offside_service_routes() {
    $saved = get_option( 'offside_service_routes', array() ); $rows = array();
    foreach ( (array) ( $saved['pages'] ?? array() ) as $row ) {
        if ( ! in_array( $row['lang'] ?? '', array( 'uk', 'en' ), true ) || ( offside_service_definitions()[ $row['key'] ?? '' ] ?? null ) !== ( $row['slug'] ?? '' ) || empty( $row['id'] ) ) { continue; }
        $rows[] = $row;
    }
    return $rows;
}
function offside_service_path( $row ) { return ( $row['lang'] === 'en' ? 'en/' : '' ) . $row['slug']; }
function offside_service_url( $row ) { return trailingslashit( function_exists( 'pll_home_url' ) ? pll_home_url( $row['lang'] ) : home_url( $row['lang'] === 'en' ? '/en/' : '/' ) ) . $row['slug'] . '/'; }
function offside_service_page_valid( $row ) {
    $p = get_post( $row['id'] );
    return $p && $p->post_type === 'page' && function_exists( 'pll_get_post_language' ) && pll_get_post_language( $p->ID ) === $row['lang'];
}
function offside_service_public( $row ) {
    return offside_service_page_valid( $row ) && get_post_status( $row['id'] ) === 'publish' && get_post_field( 'post_password', $row['id'] ) === '';
}
function offside_service_register_rewrites() {
    foreach ( offside_service_routes() as $row ) {
        add_rewrite_rule( '^' . preg_quote( offside_service_path( $row ), '#' ) . '/?$', 'index.php?page_id=' . absint( $row['id'] ) . '&lang=' . $row['lang'], 'top' );
    }
}
add_action( 'init', 'offside_service_register_rewrites', 20 );
add_filter( 'page_link', function ( $link, $id ) {
    foreach ( offside_service_routes() as $row ) {
        if ( (int) $row['id'] === (int) $id && offside_service_page_valid( $row ) && get_post_status( $id ) === 'publish' ) { return offside_service_url( $row ); }
    }
    return $link; // Preserve native Draft/Preview links and all unrelated pages.
}, 99, 2 );
function offside_service_request_path() {
    $path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
    $base = trailingslashit( wp_parse_url( get_option( 'home' ), PHP_URL_PATH ) ?: '/' );
    return is_string( $path ) && str_starts_with( $path, $base ) ? trim( substr( $path, strlen( $base ) ), '/' ) : '';
}
function offside_service_requested_route() {
    $path = offside_service_request_path();
    foreach ( offside_service_routes() as $row ) { if ( $path === offside_service_path( $row ) || ( ! empty( $row['legacy'] ) && $path === $row['legacy'] ) ) { return $row; } }
    return null;
}
add_action( 'template_redirect', function () {
    if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true ) || is_preview() ) { return; }
    $row = offside_service_requested_route(); if ( ! $row ) { return; }
    if ( ! offside_service_public( $row ) ) {
        global $wp_query;
        $wp_query->set_404(); status_header( 404 ); nocache_headers();
        remove_action( 'template_redirect', 'redirect_canonical' );
        return; // Never guess a different-language/test page for an unavailable service page.
    }
    if ( offside_service_request_path() === ( $row['legacy'] ?? '' ) ) {
        wp_safe_redirect( offside_service_url( $row ), 301, 'Offside Core' ); exit;
    }
}, 0 );
