<?php
defined( 'ABSPATH' ) || exit;

function offside_register_content() {
    register_post_type( 'investigation', array(
        'labels' => array( 'name' => 'Розслідування / Investigations', 'singular_name' => 'Розслідування / Investigation', 'add_new_item' => 'Додати розслідування / Add investigation', 'edit_item' => 'Редагувати розслідування / Edit investigation' ),
        'public' => true,
        'show_in_rest' => true,
        'rest_base' => 'investigations',
        'has_archive' => 'investigations',
        'rewrite' => array( 'slug' => 'investigations', 'with_front' => false ),
        'menu_icon' => 'dashicons-media-document',
        'supports' => array( 'title', 'editor', 'excerpt', 'author', 'thumbnail', 'revisions', 'custom-fields' ),
        'map_meta_cap' => true,
        'capability_type' => offside_wf_enabled() ? array( 'investigation', 'investigations' ) : 'post',
        'delete_with_user' => false,
    ) );
    register_taxonomy( 'investigation_topic', array( 'investigation', 'offside_change' ), array(
        'labels' => array( 'name' => 'Теми / Topics', 'singular_name' => 'Тема / Topic' ),
        'public' => true,
        'hierarchical' => true,
        'show_in_rest' => true,
        'show_admin_column' => true,
        'rest_base' => 'investigation-topics',
        'rewrite' => array( 'slug' => 'investigation-topic', 'with_front' => false ),
        'capabilities' => offside_wf_enabled() ? array( 'manage_terms' => 'offside_manage_topics', 'edit_terms' => 'offside_manage_topics', 'delete_terms' => 'offside_delete_topics', 'assign_terms' => 'edit_investigations' ) : array(),
    ) );
    foreach ( array( 'investigation', 'offside_change' ) as $type ) {
    foreach ( array( '_offside_key_findings', '_offside_corrections', '_offside_updated_date', '_offside_image_caption', '_offside_target_slug' ) as $key ) {
        register_post_meta( $type, $key, array(
            'type' => 'string', 'single' => true, 'default' => '', 'revisions_enabled' => true,
            'show_in_rest' => array( 'schema' => array( 'type' => 'string', 'context' => array( 'edit' ) ) ),
            'sanitize_callback' => $key === '_offside_updated_date' ? 'offside_sanitize_date' : ( $key === '_offside_target_slug' ? 'sanitize_title' : 'sanitize_textarea_field' ),
            'auth_callback' => 'offside_can_edit_meta',
        ) );
    }
    register_post_meta( $type, '_offside_related_ids', array(
        'type' => 'array', 'single' => true, 'default' => array(), 'revisions_enabled' => true,
        'show_in_rest' => array( 'schema' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'context' => array( 'edit' ) ) ),
        'sanitize_callback' => 'offside_sanitize_related', 'auth_callback' => 'offside_can_edit_meta',
    ) );
    register_post_meta( $type, '_offside_caption_override', array( 'type' => 'boolean', 'single' => true, 'default' => false, 'revisions_enabled' => true, 'show_in_rest' => true, 'sanitize_callback' => 'rest_sanitize_boolean', 'auth_callback' => 'offside_can_edit_meta' ) );
    }
}
add_action( 'init', 'offside_register_content', 5 );

function offside_can_edit_meta( $allowed, $key, $post_id ) {
    return current_user_can( 'edit_post', $post_id );
}

function offside_sanitize_date( $value ) {
    $date = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $value );
    return $date && $date->format( 'Y-m-d' ) === $value ? $value : '';
}

function offside_sanitize_related( $ids ) {
    return array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ), function ( $id ) {
        return get_post_type( $id ) === 'investigation';
    } ) ) );
}

function offside_get_related_investigations( $post_id ) {
    $ids = array_diff( offside_sanitize_related( get_post_meta( $post_id, '_offside_related_ids', true ) ), array( (int) $post_id, (int) get_post_meta( $post_id, '_offside_wf_origin', true ) ) );
    if ( ! $ids ) { return array(); }
    $lang = function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $post_id ) : '';
    $posts = get_posts( array( 'post_type' => 'investigation', 'post_status' => 'publish', 'has_password' => false, 'post__in' => $ids, 'orderby' => 'post__in', 'numberposts' => count( $ids ), 'suppress_filters' => false, 'lang' => $lang ) );
    return array_values( array_filter( $posts, function ( $post ) use ( $lang ) {
        return is_post_publicly_viewable( $post ) && ( ! function_exists( 'pll_get_post_language' ) || pll_get_post_language( $post->ID ) === $lang );
    } ) );
}

add_action( 'enqueue_block_editor_assets', function () {
    global $post;
    if ( ! $post || ! in_array( $post->post_type, array( 'investigation', 'offside_change' ), true ) ) { return; }
    wp_enqueue_script( 'offside-editor-save-shortcut', plugins_url( 'assets/editor-save-shortcut.js', dirname( __DIR__ ) . '/offside-core.php' ), array(), '0.5.1', true );
    wp_enqueue_script( 'offside-investigation-editor', plugins_url( 'assets/editor.js', dirname( __DIR__ ) . '/offside-core.php' ), array( 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'offside-editor-save-shortcut' ), '0.5.1', true );
    wp_add_inline_script( 'offside-investigation-editor', 'window.offsideEditor = ' . wp_json_encode( array( 'workflow' => offside_wf_enabled(), 'lang' => function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $post->ID ) : '' ) ) . ';', 'before' );
} );

add_action( 'rest_api_init', function () {
    register_rest_route( 'offside/v1', '/related', array(
        'methods' => 'GET',
        'permission_callback' => function ( $request ) { return current_user_can( 'edit_post', absint( $request['post_id'] ) ); },
        'callback' => function ( $request ) {
            $id = absint( $request['post_id'] );
            if ( ! offside_wf_type( $id ) ) { return new WP_Error( 'offside_type', 'Investigation required.', array( 'status' => 400 ) ); }
            $lang = function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $id ) : '';
            $posts = get_posts( array( 'post_type' => 'investigation', 'post_status' => 'publish', 'has_password' => false, 'post__not_in' => array( $id, (int) get_post_meta( $id, '_offside_wf_origin', true ) ), 's' => sanitize_text_field( $request['search'] ?? '' ), 'numberposts' => 20, 'lang' => $lang, 'suppress_filters' => false ) );
            return array_map( function ( $post ) { return array( 'id' => $post->ID, 'title' => get_the_title( $post ) ); }, $posts );
        },
        'args' => array( 'post_id' => array( 'required' => true, 'type' => 'integer', 'minimum' => 1 ), 'search' => array( 'type' => 'string', 'default' => '' ) ),
    ) );
} );
