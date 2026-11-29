<?php
defined( 'ABSPATH' ) || exit;
function offside_seo_keys() { return array( '_offside_seo_title' => 'string', '_offside_seo_description' => 'string', '_offside_seo_image' => 'integer' ); }
add_action( 'init', function () {
    foreach ( array( 'investigation', 'offside_change', 'page' ) as $type ) { foreach ( offside_seo_keys() as $key => $kind ) {
        register_post_meta( $type, $key, array( 'type' => $kind, 'single' => true, 'default' => $kind === 'integer' ? 0 : '', 'revisions_enabled' => true, 'show_in_rest' => array( 'schema' => array( 'type' => $kind, 'context' => array( 'edit' ) ) ), 'sanitize_callback' => $kind === 'integer' ? 'absint' : 'sanitize_text_field', 'auth_callback' => 'offside_can_edit_meta' ) );
    } }
    foreach ( offside_seo_keys() as $key => $kind ) { register_term_meta( 'investigation_topic', $key, array( 'type' => $kind, 'single' => true, 'default' => $kind === 'integer' ? 0 : '', 'show_in_rest' => true, 'sanitize_callback' => $kind === 'integer' ? 'offside_seo_public_image_id' : 'sanitize_text_field', 'auth_callback' => function () { return current_user_can( 'offside_manage_topics' ); } ) ); }
}, 6 );
function offside_seo_public_image_id( $id ) { return $id && offside_media_public( absint( $id ) ) && wp_attachment_is_image( $id ) ? absint( $id ) : 0; }
add_filter( 'pll_copy_post_metas', function ( $keys ) { return array_values( array_diff( $keys, array_keys( offside_seo_keys() ) ) ); }, 100 );
foreach ( array( 'investigation', 'offside_change', 'page' ) as $type ) {
    add_filter( 'rest_pre_insert_' . $type, function ( $prepared, $request ) {
        $id = absint( $request['meta']['_offside_seo_image'] ?? 0 );
        if ( $id && ( ! wp_attachment_is_image( $id ) || ! offside_media_can_read( $id ) ) ) { return new WP_Error( 'offside_social_image', 'Select an accessible image for this material.', array( 'status' => 403 ) ); } return $prepared;
    }, 12, 2 );
}
add_action( 'enqueue_block_editor_assets', function () {
    global $post;
    if ( ! $post || ! in_array( $post->post_type, array( 'page', 'investigation', 'offside_change' ), true ) ) { return; }
    wp_enqueue_script( 'offside-seo-editor', plugins_url( 'assets/seo-editor.js', dirname( __DIR__ ) . '/offside-core.php' ), array( 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-block-editor' ), '0.6.0', true );
} );
function offside_seo_settings_sanitize( $input ) {
    $old = get_option( 'offside_seo_settings', array() ); if ( ! offside_wf_trusted() && ! offside_presentation_can_manage() ) { return $old; }
    foreach ( array( 'uk', 'en' ) as $lang ) { foreach ( array( 'home_title', 'home_description', 'archive_title', 'archive_description', 'image_id' ) as $key ) {
        if ( ! isset( $input[ $lang ][ $key ] ) || ! is_scalar( $input[ $lang ][ $key ] ) ) { continue; }
        $value = $input[ $lang ][ $key ];
        if ( $key === 'image_id' ) {
            if ( $value && ! offside_seo_public_image_id( $value ) ) { add_settings_error( 'offside_seo_settings', 'offside_seo_image', 'Для загальних сторінок виберіть уже публічне зображення. Приватний файл не відкривався.' ); continue; }
            $value = absint( $value );
        } else { $value = sanitize_text_field( $value ); } $old[ $lang ][ $key ] = $value;
    } } return $old;
}
add_action( 'admin_init', function () { register_setting( 'offside_seo', 'offside_seo_settings', array( 'type' => 'array', 'show_in_rest' => false, 'sanitize_callback' => 'offside_seo_settings_sanitize' ) ); } );
add_filter( 'option_page_capability_offside_seo', function () { return offside_presentation_can_manage() ? 'edit_others_investigations' : 'do_not_allow'; } );
add_filter( 'pre_update_option_offside_seo_settings', function ( $value, $old ) { return offside_wf_trusted() || offside_presentation_can_manage() ? $value : $old; }, 10, 2 );
add_action( 'admin_menu', function () { add_submenu_page( 'edit.php?post_type=investigation', 'Offside SEO', 'SEO та індексація', 'edit_others_investigations', 'offside-seo', 'offside_seo_settings_screen' ); } );
function offside_seo_image_input( $name, $value ) {
    echo '<span class="offside-seo-image"><input type="number" min="0" name="' . esc_attr( $name ) . '" value="' . absint( $value ) . '" aria-label="ID соціального зображення"><button type="button" class="button offside-seo-choose">Обрати з Media Library</button></span>';
}
function offside_seo_settings_screen() {
    if ( ! offside_presentation_can_manage() ) { wp_die( 'Not allowed.', '', array( 'response' => 403 ) ); }
    echo '<div class="wrap"><h1>SEO та індексація Offside</h1><p>Окремі значення для кожної мови. Порожні поля використовують CMS-текст головної та стандартні назви. Загальне зображення — лише вже публічне; 0 — текстовий знак Offside.</p>';
    echo '<p><strong>' . ( offside_seo_launch_ready() ? 'Публічна індексація дозволена конфігурацією.' : 'Індексацію заблоковано: потрібні production, HTTPS-домен, OFFSIDE_PUBLIC_LAUNCH=true і blog_public=1.' ) . '</strong> Поточне середовище: ' . esc_html( wp_get_environment_type() ) . '.</p>';
    settings_errors(); echo '<form method="post" action="options.php">'; settings_fields( 'offside_seo' );
    foreach ( array( 'uk', 'en' ) as $lang ) {
        echo '<h2>' . esc_html( strtoupper( $lang ) ) . '</h2><table class="form-table">';
        foreach ( array( 'home_title' => 'Title головної', 'home_description' => 'Meta Description головної', 'archive_title' => 'Title каталогу', 'archive_description' => 'Meta Description каталогу', 'image_id' => 'Загальне соціальне зображення' ) as $key => $label ) {
            $name = 'offside_seo_settings[' . $lang . '][' . $key . ']'; $value = offside_seo_option( $lang, $key ); echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
            if ( $key === 'image_id' ) { offside_seo_image_input( $name, $value ); } else { echo '<input class="large-text" aria-label="' . esc_attr( $label . ' ' . $lang ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">'; }
            echo '</td></tr>';
        } echo '</table>';
    } submit_button(); echo '</form></div>';
}
add_action( 'admin_enqueue_scripts', function () {
    $screen = get_current_screen(); if ( ! $screen || !( $screen->taxonomy === 'investigation_topic' || $screen->id === 'investigation_page_offside-seo' ) ) { return; }
    wp_enqueue_media(); wp_enqueue_script( 'offside-seo-admin', plugins_url( 'assets/seo-admin.js', dirname( __DIR__ ) . '/offside-core.php' ), array( 'media-views' ), '0.6.0', true );
} );
add_action( 'investigation_topic_edit_form_fields', function ( $term ) {
    wp_nonce_field( 'offside_term_seo', 'offside_term_seo_nonce' );
    foreach ( offside_seo_keys() as $key => $kind ) { echo '<tr class="form-field"><th><label>' . esc_html( array( '_offside_seo_title' => 'SEO Title', '_offside_seo_description' => 'Meta Description', '_offside_seo_image' => 'Соціальне зображення (публічне)' )[ $key ] ) . '</label></th><td>';
        if ( $kind === 'integer' ) { offside_seo_image_input( $key, get_term_meta( $term->term_id, $key, true ) ); } else { echo '<input name="' . esc_attr( $key ) . '" value="' . esc_attr( get_term_meta( $term->term_id, $key, true ) ) . '">'; } echo '</td></tr>';
    }
} );
add_action( 'edited_investigation_topic', function ( $id ) {
    if ( ! isset( $_POST['offside_term_seo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['offside_term_seo_nonce'] ) ), 'offside_term_seo' ) || ! current_user_can( 'offside_manage_topics' ) ) { return; }
    foreach ( offside_seo_keys() as $key => $kind ) { if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) { update_term_meta( $id, $key, wp_unslash( $_POST[ $key ] ) ); } }
} );
