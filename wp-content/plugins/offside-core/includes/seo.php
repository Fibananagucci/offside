<?php
/** One metadata owner; WordPress title/robots and native sitemap renderers remain in use. */
defined( 'ABSPATH' ) || exit;
function offside_seo_lang() { return $GLOBALS['offside_preview_language'] ?? ( function_exists( 'pll_current_language' ) ? ( pll_current_language() ?: 'uk' ) : 'uk' ); }
function offside_seo_home( $lang ) { return function_exists( 'pll_home_url' ) ? pll_home_url( $lang ) : home_url( '/' ); }
function offside_seo_archive( $lang ) { return trailingslashit( offside_seo_home( $lang ) ) . 'investigations/'; }
function offside_seo_text( $uk, $en ) { return offside_seo_lang() === 'en' ? $en : $uk; }
function offside_seo_option( $lang, $key ) { return get_option( 'offside_seo_settings', array() )[ $lang ][ $key ] ?? ''; }
function offside_seo_plain( $value, $length = 170 ) {
    $value = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( strip_shortcodes( (string) $value ) ), ENT_QUOTES, 'UTF-8' ) ) );
    return mb_strlen( $value ) > $length ? rtrim( mb_substr( $value, 0, $length - 1 ) ) . '…' : $value;
}
function offside_seo_public( $id ) {
    $p = get_post( $id );
    return $p && in_array( $p->post_type, array( 'page', 'investigation' ), true ) && $p->post_status === 'publish' && $p->post_password === '' && ( $p->post_type !== 'investigation' || ! offside_wf_enabled() || (bool) offside_wf_publication( $id ) );
}
function offside_seo_context() {
    if ( is_404() || get_query_var( 'offside_topic_missing' ) || is_preview() || ! empty( $GLOBALS['offside_preview_language'] ) || is_feed() || is_search() || is_attachment() ) { return array(); }
    $lang = offside_seo_lang(); $page = max( 1, (int) get_query_var( 'paged' ) ); $data = array( 'lang' => $lang, 'type' => 'website', 'image_id' => 0, 'media' => array(), 'alternates' => array(), 'filtered' => false );
    if ( is_singular( array( 'investigation', 'page' ) ) ) {
        $id = get_queried_object_id(); if ( ! offside_seo_public( $id ) ) { return array(); }
        $p = get_post( $id ); $snapshot = $p->post_type === 'investigation' ? offside_wf_publication( $id ) : array();
        $meta = function ( $key ) use ( $id, $snapshot, $p ) { return $p->post_type === 'investigation' && offside_wf_enabled() ? ( $snapshot['meta'][ $key ][0] ?? '' ) : get_post_meta( $id, $key, true ); };
        $data['title'] = $meta( '_offside_seo_title' ) ?: ( $snapshot['core']['post_title'] ?? $p->post_title );
        $data['description'] = $meta( '_offside_seo_description' ) ?: ( $snapshot['core']['post_excerpt'] ?? $p->post_excerpt );
        if ( ! $data['description'] ) { $data['description'] = $snapshot['core']['post_content'] ?? $p->post_content; }
        $data['url'] = wp_get_canonical_url( $id ); $data['image_id'] = (int) ( $meta( '_offside_seo_image' ) ?: $meta( '_thumbnail_id' ) ); $data['media'] = $snapshot['media'] ?? array();
        $data['type'] = $p->post_type === 'investigation' ? 'article' : 'website';
        if ( $p->post_type === 'investigation' ) { $data['seo_image'] = $snapshot['seo_image'] ?? offside_seo_image_data( $data['image_id'], $data['media'] ); }
        foreach ( ( (int) get_query_var( 'page' ) > 1 ? array() : offside_get_translation_links( $id ) ) as $code => $link ) {
            if ( in_array( $code, array( 'uk', 'en' ), true ) && offside_seo_public( $link['id'] ) && (int) pll_get_post( $link['id'], $lang ) === $id ) { $data['alternates'][ $code ] = $link['url']; }
        }
    } elseif ( is_front_page() || is_home() ) {
        $settings = offside_presentation_settings( $lang );
        $data['title'] = offside_seo_option( $lang, 'home_title' ) ?: $settings['intro_title']; $data['description'] = offside_seo_option( $lang, 'home_description' ) ?: $settings['intro_text']; $data['url'] = offside_seo_home( $lang );
        $data['image_id'] = (int) offside_seo_option( $lang, 'image_id' );
        foreach ( array( 'uk', 'en' ) as $code ) { $data['alternates'][ $code ] = offside_seo_home( $code ); }
    } elseif ( is_post_type_archive( 'investigation' ) || is_tax( 'investigation_topic' ) ) {
        $term = is_tax() ? get_queried_object() : null;
        if ( $term && ! offside_seo_term_public( $term->term_id ) ) { return array(); }
        $data['title'] = $term ? ( get_term_meta( $term->term_id, '_offside_seo_title', true ) ?: $term->name ) : ( offside_seo_option( $lang, 'archive_title' ) ?: offside_seo_text( 'Розслідування', 'Investigations' ) );
        $data['description'] = $term ? ( get_term_meta( $term->term_id, '_offside_seo_description', true ) ?: $term->description ) : offside_seo_option( $lang, 'archive_description' );
        if ( ! $data['description'] ) { $data['description'] = offside_presentation_settings( $lang )['intro_text']; }
        $base = $term ? get_term_link( $term ) : offside_seo_archive( $lang );
        $data['image_id'] = (int) ( $term ? get_term_meta( $term->term_id, '_offside_seo_image', true ) : 0 );
        $data['filtered'] = isset( $_GET['topic'] ) || isset( $_GET['order'] );
        if ( ! $term && ! empty( $_GET['topic'] ) ) { $selected = offside_catalog_topic( $_GET['topic'] ); if ( $selected ) { $base = get_term_link( $selected ); } }
        $data['url'] = trailingslashit( $base ) . ( $page > 1 ? 'page/' . $page . '/' : '' );
        if ( isset( $_GET['order'] ) && $_GET['order'] === 'asc' ) { $data['url'] = add_query_arg( 'order', 'asc', $data['url'] ); }
        if ( $page > 1 ) { $data['title'] .= offside_seo_text( ' — сторінка ', ' — page ' ) . $page; }
        if ( $page === 1 && ! $data['filtered'] ) {
            foreach ( array( 'uk', 'en' ) as $code ) {
                if ( ! $term ) { $data['alternates'][ $code ] = offside_seo_archive( $code ); }
                else { $other = pll_get_term( $term->term_id, $code ); if ( $other && (int) pll_get_term( $other, $lang ) === (int) $term->term_id && offside_seo_term_public( $other ) ) { $data['alternates'][ $code ] = get_term_link( $other ); } }
            }
        }
    } else { return array(); }
    $data['description'] = offside_seo_plain( $data['description'] ?: $data['title'] ); $data['title'] = offside_seo_plain( $data['title'], 180 ) . ' — Offside';
    return $data;
}
function offside_seo_image( $data ) {
    if ( isset( $data['seo_image'] ) ) { $image = $data['seo_image']; $image['url'] = offside_seo_image_url( $image['url'] ); return $image; }
    $id = $data['image_id'];
    if ( ! $id ) { $id = (int) offside_seo_option( $data['lang'], 'image_id' ); }
    return offside_seo_image_data( $id, $data['media'] );
}
function offside_seo_image_url( $url ) {
    $path = wp_parse_url( $url, PHP_URL_PATH );
    return is_string( $path ) && ( str_starts_with( $path, '/wp-content/uploads/' ) || str_starts_with( $path, '/wp-content/plugins/offside-core/assets/' ) ) ? site_url( $path ) : $url;
}
function offside_seo_image_data( $id, $media = array(), $public = true ) {
    if ( $id && ( ! $public || offside_media_public( $id ) ) && wp_attachment_is_image( $id ) ) {
        $item = $media[ $id ] ?? offside_wf_media( $id );
        return array( 'url' => offside_seo_image_url( $item['url'] ), 'width' => $item['metadata']['width'] ?? 0, 'height' => $item['metadata']['height'] ?? 0, 'alt' => $item['alt'] ?? 'Offside' );
    }
    return array( 'url' => plugins_url( 'assets/share-default.png', dirname( __DIR__ ) . '/offside-core.php' ), 'width' => 1200, 'height' => 630, 'alt' => 'Offside' );
}
function offside_seo_snapshot_image( $id, $snapshot ) {
    $image = (int) ( $snapshot['meta']['_offside_seo_image'][0] ?? 0 ) ?: (int) ( $snapshot['meta']['_thumbnail_id'][0] ?? 0 );
    if ( ! $image ) { $image = offside_seo_public_image_id( offside_seo_option( $snapshot['language'], 'image_id' ) ); }
    return offside_seo_image_data( $image, $snapshot['media'], false );
}
// Suppress the native singular emitter and Polylang emitter only; canonical redirects stay intact.
remove_action( 'wp_head', 'rel_canonical' );
add_filter( 'pll_rel_hreflang_attributes', '__return_empty_array', 100 );
add_filter( 'pre_get_document_title', function ( $title ) { $data = offside_seo_context(); return $data ? esc_html( $data['title'] ) : $title; }, 99 );
add_action( 'wp_head', function () {
    $d = offside_seo_context(); if ( ! $d ) { return; } $image = offside_seo_image( $d );
    echo '<meta name="description" content="' . esc_attr( $d['description'] ) . '">' . "\n";
    echo '<link rel="canonical" href="' . esc_url( $d['url'] ) . '">' . "\n";
    foreach ( $d['alternates'] as $code => $url ) { echo '<link rel="alternate" hreflang="' . esc_attr( $code ) . '" href="' . esc_url( $url ) . '">' . "\n"; }
    $tags = array( 'og:type' => $d['type'], 'og:site_name' => 'Offside', 'og:title' => $d['title'], 'og:description' => $d['description'], 'og:url' => $d['url'], 'og:locale' => $d['lang'] === 'en' ? 'en_US' : 'uk_UA', 'og:image' => $image['url'], 'og:image:width' => $image['width'], 'og:image:height' => $image['height'], 'og:image:alt' => $image['alt'] );
    foreach ( $tags as $name => $value ) { echo '<meta property="' . esc_attr( $name ) . '" content="' . esc_attr( (string) $value ) . '">' . "\n"; }
    foreach ( $d['alternates'] as $code => $url ) { if ( $code !== $d['lang'] ) { echo '<meta property="og:locale:alternate" content="' . ( $code === 'en' ? 'en_US' : 'uk_UA' ) . '">' . "\n"; } }
    foreach ( array( 'twitter:card' => 'summary_large_image', 'twitter:title' => $d['title'], 'twitter:description' => $d['description'], 'twitter:image' => $image['url'], 'twitter:image:alt' => $image['alt'] ) as $name => $value ) { echo '<meta name="' . esc_attr( $name ) . '" content="' . esc_attr( $value ) . '">' . "\n"; }
}, 3 );
