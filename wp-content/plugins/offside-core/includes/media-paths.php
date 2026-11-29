<?php
defined( 'ABSPATH' ) || exit;

function offside_media_sibling_path( $file, $name ) {
    $dir = dirname( $file );
    return offside_media_relative( ( $dir === '.' ? '' : $dir . '/' ) . basename( $name ) );
}
/** Only the active full image and active sizes can obtain a fresh public grant. */
function offside_media_current_paths( $file, $metadata ) {
    $file = is_string( $file ) ? offside_media_relative( $file ) : '';
    if ( $file === '' ) { return array(); }
    $paths = array( $file );
    foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
        if ( ! empty( $size['file'] ) ) { $paths[] = offside_media_sibling_path( $file, $size['file'] ); }
    }
    return array_values( array_unique( array_filter( $paths ) ) );
}
function offside_media_current_attachment_paths( $id ) {
    return offside_media_current_paths( get_post_meta( $id, '_wp_attached_file', true ), get_post_meta( $id, '_wp_attachment_metadata', true ) );
}

function offside_media_url_relative( $url ) {
    $base = wp_upload_dir()['baseurl'] . '/';
    return str_starts_with( $url, $base ) ? offside_media_relative( rawurldecode( substr( strtok( $url, '?#' ), strlen( $base ) ) ) ) : '';
}

function offside_media_snapshot_paths( $media ) {
    $paths = offside_media_current_paths( offside_media_url_relative( $media['url'] ?? '' ), $media['metadata'] ?? array() );
    $root = wp_upload_dir()['basedir'] . '/';
    return array_intersect_key( (array) ( $media['files'] ?? array() ), array_flip( array_map( static fn( $path ) => wp_normalize_path( $root . $path ), $paths ) ) );
}
/** Read local image references in authored or rendered HTML, including srcset. */
function offside_media_link_paths( $html ) {
    $paths = array();
    $tags = new WP_HTML_Tag_Processor( $html );
    while ( $tags->next_tag() ) {
        $urls = array( $tags->get_attribute( 'src' ), $tags->get_attribute( 'href' ) );
        foreach ( explode( ',', (string) $tags->get_attribute( 'srcset' ) ) as $source ) {
            $urls[] = strtok( trim( $source ), " \t\r\n" );
        }
        foreach ( $urls as $url ) {
            if ( ! is_string( $url ) || $url === '' ) { continue; }
            if ( str_starts_with( $url, '/wp-content/uploads/' ) ) { $url = home_url( $url ); }
            $relative = offside_media_url_relative( $url );
            if ( $relative ) { $paths[ $relative ] = true; }
        }
    }
    return array_keys( $paths );
}
