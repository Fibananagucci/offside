<?php
/** Compare source and restored editorial state without exporting content or credentials. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$target = realpath( $argv[1] ?? '' );
if ( ! $target ) { throw new RuntimeException( 'Provide a local project root.' ); }
require $target . '/scripts/load-local-wordpress.php';
require __DIR__ . '/recovery-db.php';
require __DIR__ . '/sec-05-grant-plan.php';
require __DIR__ . '/mfa-key-readonly.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$map = array();
foreach ( array( home_url() => '@origin@', offside_media_root() => '@media@', wp_normalize_path( $target ) => '@project@' ) as $path => $value ) {
    foreach ( array_unique( array( $path, str_replace( '/', '\\', $path ) ) ) as $variant ) {
        $map[ $variant ] = $value;
        $map[ substr( wp_json_encode( $variant ), 1, -1 ) ] = $value;
    }
}
function o1_normalize( $value, $map ) {
    if ( is_string( $value ) ) { return strtr( $value, $map ); }
    if ( ! is_array( $value ) ) { return $value; }
    $normalized = array();
    foreach ( $value as $key => $item ) {
        $normalized[ is_string( $key ) ? strtr( $key, $map ) : $key ] = o1_normalize( $item, $map );
    }
    return $normalized;
}
function o1_digest( $value, $map = array() ) {
    return hash( 'sha256', serialize( o1_normalize( $value, $map ) ) );
}
$state = recovery_wp_state();
foreach ( $state['posts'] as &$post ) { unset( $post['current_hash'] ); }
unset( $post );
$content = $wpdb->get_results( "SELECT ID,post_author,post_type,post_status,post_parent,post_name,post_title,post_content,post_excerpt,guid
    FROM {$wpdb->posts} ORDER BY ID", ARRAY_A );
$snapshots = array();
foreach ( array( '_offside_wf_public', '_offside_wf_candidate' ) as $key ) {
    $snapshots[ $key ] = array();
    foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key=%s ORDER BY meta_id", $key ) ) as $row ) {
        $value = maybe_unserialize( $row->meta_value );
        if ( ! is_array( $value ) ) { throw new RuntimeException( 'A snapshot is unreadable.' ); }
        unset( $value['hash'] ); // URL/path migration recomputes this field independently.
        $snapshots[ $key ][] = array( (int) $row->post_id, $value );
    }
}
$grants = offside_media_grants( true );
$factors = array();
foreach ( get_users( array( 'orderby' => 'ID' ) ) as $user ) {
    $stored = WP2FA\Methods\TOTP::get_user_totp_key( $user );
    if ( $stored ) { $factors[ $user->ID ] = $stored; }
}
$result = array(
    'versions' => array( 'wordpress' => get_bloginfo( 'version' ), 'core' => get_plugin_data( WP_PLUGIN_DIR . '/offside-core/offside-core.php', false, false )['Version'],
        'theme' => wp_get_theme()->get( 'Version' ), 'polylang' => POLYLANG_VERSION, 'wp_2fa' => WP_2FA_VERSION, 'php' => PHP_VERSION,
        'mariadb' => $wpdb->get_var( 'SELECT VERSION()' ) ),
    'content' => array( 'rows' => count( $content ), 'sha256' => o1_digest( $content, $map ) ),
    'editorial' => array( 'rows' => count( $state['posts'] ), 'sha256' => o1_digest( $state, $map ) ),
    'snapshots' => array_map( fn( $rows ) => array( 'rows' => count( $rows ), 'sha256' => o1_digest( $rows, $map ) ), $snapshots ),
    'grants' => array( 'records' => count( $grants['ids'] ), 'files' => count( $grants['files'] ), 'sha256' => o1_digest( $grants, $map ),
        'sec05' => sec05_grant_plan()['summary'] ),
    'mfa' => array( 'managed' => defined( 'OFFSIDE_MFA_KEY_MANAGED' ) && get_option( 'wp_2fa_secret_key', null ) === null,
        'count' => offside_mfa_check_existing_factors(), 'encrypted_records_sha256' => o1_digest( $factors ) ),
);
unset( $factors, $stored );
echo wp_json_encode( $result, JSON_THROW_ON_ERROR ) . PHP_EOL;
