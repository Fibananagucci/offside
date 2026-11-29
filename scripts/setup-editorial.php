<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
$local = dirname( __DIR__ ) . '/.local';
if ( ! function_exists( 'pll_get_post_language' ) ) { throw new RuntimeException( 'Active Polylang is required.' ); }
offside_wf_lock();
offside_wf_install_roles();
$path = $local . '/editorial-accounts.json';
$accounts = file_exists( $path ) ? json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ) : array();
foreach ( array( 'journalist' => 'Journalist Test', 'journalist_other' => 'Other Journalist Test', 'editor' => 'Editor Test', 'publisher' => 'Publisher Test' ) as $key => $display ) {
    if ( isset( $accounts[ $key ] ) ) { continue; }
    $login = 'offside_test_' . $key;
    if ( username_exists( $login ) ) { throw new RuntimeException( 'Existing login without fixture credentials; refusing to overwrite: ' . $login ); }
    $password = bin2hex( random_bytes( 24 ) );
    $role = $key === 'journalist_other' ? 'journalist' : $key;
    $id = wp_insert_user( array( 'user_login' => $login, 'user_pass' => $password, 'user_email' => $login . '@offside.invalid', 'display_name' => $display, 'role' => 'offside_' . $role ) );
    if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
    $accounts[ $key ] = array( 'id' => $id, 'login' => $login, 'password' => $password, 'role' => 'offside_' . $role );
    file_put_contents( $path, wp_json_encode( $accounts, JSON_PRETTY_PRINT ) );
}
offside_wf_internal( function () {
    foreach ( get_posts( array( 'post_type' => 'investigation', 'post_status' => 'publish', 'numberposts' => -1, 'suppress_filters' => true ) ) as $post ) {
        $snapshot = get_post_meta( $post->ID, '_offside_wf_public', true );
        if ( ! $snapshot ) { offside_wf_freeze( $post->ID ); } else { offside_wf_store_publication( $post->ID, $snapshot ); }
    }
} );
update_option( 'offside_workflow_enabled', true, false );
flush_rewrite_rules( false );
echo "Editorial roles enabled. Existing publications frozen without changing text or statuses. Test access: .local/editorial-accounts.json (not printed).\n";
