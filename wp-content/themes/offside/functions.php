<?php
/** Presentation only. Site functionality belongs in offside-core. */
defined( 'ABSPATH' ) || exit;

add_action( 'after_setup_theme', function () {
    load_theme_textdomain( 'offside', get_template_directory() . '/languages' );
    add_theme_support( 'title-tag' );
    add_theme_support( 'post-thumbnails' );
    add_theme_support( 'responsive-embeds' );
    add_theme_support( 'html5', array( 'search-form', 'gallery', 'caption', 'style', 'script' ) );
    add_theme_support( 'editor-styles' );
    add_theme_support( 'align-wide' );
    add_theme_support( 'wp-block-styles' );
    add_editor_style( 'assets/editor.css' );
    add_editor_style( 'assets/content-typography.css' );
    register_nav_menus( array( 'primary' => 'Основна навігація / Primary', 'footer' => 'Нижня навігація / Footer' ) );
} );

add_action( 'wp_enqueue_scripts', function () {
    wp_enqueue_style( 'offside', get_stylesheet_uri(), array(), wp_get_theme()->get( 'Version' ) . '.' . filemtime( get_stylesheet_directory() . '/style.css' ) );
    wp_enqueue_style( 'offside-content-typography', get_template_directory_uri() . '/assets/content-typography.css', array( 'offside' ), (string) filemtime( get_template_directory() . '/assets/content-typography.css' ) );
    // Approved articles print saved HTML without rendering blocks to enqueue their styles.
    if ( is_singular( 'investigation' ) && has_block( 'core/embed' ) ) {
        wp_enqueue_style( 'wp-block-embed' );
    }
    wp_enqueue_script( 'offside-interface', get_template_directory_uri() . '/assets/site.js', array(), wp_get_theme()->get( 'Version' ), array( 'strategy' => 'defer', 'in_footer' => true ) );
} );

function offside_text( $uk, $en ) {
    return offside_context_language() === 'en' ? $en : $uk;
}
add_filter( 'document_title_parts', function ( $parts ) {
    if ( is_404() ) { $parts['title'] = offside_text( 'Сторінку не знайдено', 'Page not found' ); }
    return $parts;
} );
function offside_context_language() { return $GLOBALS['offside_preview_language'] ?? ( function_exists( 'pll_current_language' ) ? pll_current_language() : 'uk' ); }
function offside_home_url() { return function_exists( 'pll_home_url' ) ? pll_home_url( offside_context_language() ?: 'uk' ) : home_url( '/' ); }

function offside_archive_url( $lang = '' ) {
    $lang = $lang ?: offside_context_language();
    $home = function_exists( 'pll_home_url' ) ? pll_home_url( $lang ) : home_url( '/' );
    return trailingslashit( $home ) . 'investigations/';
}

function offside_language_navigation() {
    if ( ! empty( $GLOBALS['offside_preview_language'] ) ) { return; }
    if ( ! function_exists( 'pll_current_language' ) ) { return; }
    $links = array();
    if ( is_singular() && function_exists( 'offside_get_translation_links' ) ) {
        $links = offside_get_translation_links( get_queried_object_id() );
    } elseif ( is_tax( 'investigation_topic' ) ) {
        foreach ( pll_get_term_translations( get_queried_object_id() ) as $lang => $id ) {
            if ( ! offside_topic_in_language( get_term( $id ), $lang ) ) { continue; }
            $url = get_term_link( $id );
            if ( ! is_wp_error( $url ) ) { $links[ $lang ] = array( 'url' => $url ); }
        }
    } elseif ( is_post_type_archive( 'investigation' ) || is_home() || is_front_page() ) {
        foreach ( pll_languages_list() as $lang ) {
            $links[ $lang ] = array( 'url' => is_post_type_archive( 'investigation' ) ? offside_archive_url( $lang ) : pll_home_url( $lang ) );
        }
    }
    if ( ! $links ) { return; }
    echo '<nav class="language-switcher" aria-label="' . esc_attr( offside_text( 'Мова матеріалу', 'Content language' ) ) . '">';
    foreach ( $links as $lang => $link ) {
        $label = $lang === 'uk' ? 'UA' : 'EN';
        if ( $lang === pll_current_language() ) {
            echo '<span lang="' . esc_attr( $lang ) . '" aria-current="page">' . esc_html( $label ) . '</span> ';
        } else {
            echo '<a lang="' . esc_attr( $lang ) . '" hreflang="' . esc_attr( $lang ) . '" rel="alternate" href="' . esc_url( $link['url'] ) . '">' . esc_html( $label ) . '</a> ';
        }
    }
    echo '</nav>';
}

function offside_home_settings() {
    return function_exists( 'offside_presentation_settings' ) ? offside_presentation_settings( offside_context_language() ?: 'uk' ) : array( 'eyebrow' => '', 'intro_title' => 'Offside', 'intro_text' => '', 'about_title' => 'Offside', 'about_text' => '', 'contact_email' => '' );
}
add_action( 'offside_render_saved_preview', function ( $id, $payload ) {
    global $post;
    $GLOBALS['offside_preview_language'] = $payload['language'] ?: 'uk';
    add_filter( 'language_attributes', function () { return 'lang="' . esc_attr( offside_context_language() ) . '"'; } );
    add_filter( 'pre_get_document_title', function () { return offside_text( 'Непублічний Preview — Offside', 'Private preview — Offside' ); } );
    $post = get_post( $id ); setup_postdata( $post );
    wp_enqueue_style( 'wp-block-library' );
    // admin-post.php does not run the frontend enqueue hook automatically.
    do_action( 'wp_enqueue_scripts' );
    get_header();
    echo '<div class="offside-private-preview-notice container" role="note">' . esc_html( offside_text( 'Непублічний перегляд збереженої редакції. Незбережені зміни не показуються; чинна публікація не змінюється.', 'Private preview of the saved editorial copy. Unsaved edits are not shown; the live publication is unchanged.' ) ) . '</div>';
    get_template_part( 'template-parts/investigation-article', null, array( 'publication' => $payload ) );
    get_footer(); wp_reset_postdata();
}, 10, 2 );
function offside_page_link( $key ) { return function_exists( 'offside_presentation_page_url' ) ? offside_presentation_page_url( $key, offside_context_language() ?: 'uk' ) : ''; }
function offside_demo_notice() { return get_option( 'offside_design_demo_enabled', false ) || get_option( 'offside_design_demo_active', false ); }
function offside_public_card( $id ) {
    $post = get_post( $id );
    if ( ! $post || $post->post_type !== 'investigation' || $post->post_status !== 'publish' || $post->post_password !== '' ) { return array(); }
    $snapshot = function_exists( 'offside_wf_publication' ) ? offside_wf_publication( $id ) : array();
    return array( 'id' => $id, 'url' => get_permalink( $id ), 'title' => $snapshot['core']['post_title'] ?? $post->post_title,
        'excerpt' => $snapshot['core']['post_excerpt'] ?? $post->post_excerpt, 'author' => $snapshot['author_name'] ?? get_the_author_meta( 'display_name', $post->post_author ),
        'image' => $snapshot['featured_html'] ?? get_the_post_thumbnail( $id, 'large' ),
        'topics' => offside_public_topic_labels( $snapshot, $id ),
        'date' => get_the_date( 'd.m.Y', $id ), 'datetime' => get_the_date( DATE_W3C, $id ), 'demo' => (bool) get_post_meta( $id, '_offside_design_demo', true ) );
}
function offside_image_layout( $html, $sizes ) {
    // Layout metadata only; preserve the approved image source, alt and srcset.
    return preg_replace( '/\ssizes="[^"]*"/', ' sizes="' . esc_attr( $sizes ) . '"', $html );
}
function offside_card_topics( $topics ) { foreach ( array_slice( $topics, 0, 2 ) as $topic ) { echo '<a href="' . esc_url( $topic['url'] ) . '">' . esc_html( $topic['name'] ) . '</a>'; } }
function offside_reading_minutes( $html ) { preg_match_all( '/[\p{L}\p{N}]+/u', wp_strip_all_tags( $html ), $words ); return max( 1, (int) ceil( count( $words[0] ) / 200 ) ); }
function offside_primary_fallback() {
    echo '<ul class="menu">';
    echo '<li><a' . ( is_post_type_archive( 'investigation' ) || is_tax( 'investigation_topic' ) || is_singular( 'investigation' ) ? ' aria-current="page"' : '' ) . ' href="' . esc_url( offside_archive_url() ) . '">' . esc_html( offside_text( 'Розслідування', 'Investigations' ) ) . '</a></li>';
    foreach ( array( 'about_page' => offside_text( 'Про проєкт', 'About' ), 'contact_page' => offside_text( 'Контакти', 'Contact' ) ) as $key => $label ) { $url = offside_page_link( $key ); if ( $url ) { echo '<li><a' . ( is_page() && (int) offside_home_settings()[ $key ] === get_queried_object_id() ? ' aria-current="page"' : '' ) . ' href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></li>'; } }
    echo '</ul>';
}
add_filter( 'wp_nav_menu_objects', function ( $items, $args ) {
    if ( ! in_array( $args->theme_location, array( 'primary', 'footer' ), true ) ) { return $items; }
    return array_filter( $items, function ( $item ) {
        if ( $item->type === 'taxonomy' && $item->object === 'investigation_topic' ) {
            return offside_topic_in_language( get_term( $item->object_id ), offside_context_language() );
        }
        if ( $item->type !== 'post_type' ) { return true; }
        $post = get_post( $item->object_id );
        return $post && is_post_publicly_viewable( $post ) && $post->post_password === '' && ( ! function_exists( 'pll_get_post_language' ) || pll_get_post_language( $post->ID ) === pll_current_language() );
    } );
}, 30, 2 );
add_action( 'pre_get_posts', function ( $query ) {
    if ( is_admin() || ! $query->is_main_query() || !( $query->is_post_type_archive( 'investigation' ) || $query->is_tax( 'investigation_topic' ) ) ) { return; }
    $query->set( 'posts_per_page', 6 ); $query->set( 'orderby', 'date' );
    $order = isset( $_GET['order'] ) && is_string( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc'; $query->set( 'order', $order === 'asc' ? 'ASC' : 'DESC' );
} );
