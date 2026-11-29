<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
if ( wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Local setup only.' ); }
$phase = $argv[1] ?? '';
if ( $phase === 'activate' ) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $result = activate_plugin( 'polylang/polylang.php' );
    if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
    echo "Polylang active.\n";
} elseif ( $phase === 'configure' ) {
    if ( get_option( 'offside_content_setup_version' ) === '1' ) { echo "Existing language configuration preserved.\n"; return; }
    foreach ( array( array( 'slug' => 'uk', 'name' => 'Українська', 'locale' => 'uk', 'flag' => 'ua' ), array( 'slug' => 'en', 'name' => 'English', 'locale' => 'en_US', 'flag' => 'us' ) ) as $language ) {
        if ( ! PLL()->model->get_language( $language['slug'] ) ) {
            $result = PLL()->model->add_language( $language );
            if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
        }
    }
    foreach ( array( 'default_lang' => 'uk', 'force_lang' => 1, 'rewrite' => true, 'hide_default' => true, 'redirect_lang' => false, 'browser' => false, 'sync' => array(), 'media_support' => true ) as $key => $value ) {
        $errors = PLL()->options->set( $key, $value );
        if ( $errors->has_errors() ) { throw new RuntimeException( $errors->get_error_message() ); }
    }
    PLL()->options->save();
    // Preserve existing records and their content; assign only missing languages.
    foreach ( get_posts( array( 'post_type' => array( 'post', 'page', 'attachment', 'investigation' ), 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) {
        if ( ! pll_get_post_language( $post->ID ) ) { pll_set_post_language( $post->ID, 'uk' ); }
    }
    update_option( 'offside_content_setup_version', '1', false );
    echo "Languages configured: uk without prefix, en with /en/; synchronization off.\n";
} elseif ( $phase === 'rewrite' ) {
    flush_rewrite_rules( false );
    echo "Language and content rewrite rules refreshed.\n";
} else { throw new RuntimeException( 'Unknown setup phase.' ); }
