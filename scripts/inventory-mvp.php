<?php
/** Read-only deployment facts. No account identifiers or credential values. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_mkdir_p( dirname( __DIR__ ) . '/.local/audit' );
$report = array( 'at' => gmdate( DATE_ATOM ), 'versions' => array( 'wordpress' => get_bloginfo( 'version' ), 'php' => PHP_VERSION, 'php_openssl' => OPENSSL_VERSION_TEXT ), 'plugins' => array(), 'themes' => array(), 'config' => array(), 'roles' => array(), 'users' => array( 'original' => 0, 'original_totp' => 0, 'synthetic' => 0 ), 'external_auth_plugins' => array() );
global $wpdb;
$report['versions']['mariadb'] = $wpdb->db_version();
foreach ( get_plugins() as $file => $p ) {
    $license = get_file_data( WP_PLUGIN_DIR . '/' . $file, array( 'license' => 'License' ) );
    $report['plugins'][$file] = array( 'name' => $p['Name'], 'version' => $p['Version'], 'active' => is_plugin_active( $file ), 'license' => $license['license'], 'requires_php' => $p['RequiresPHP'] );
}
foreach ( wp_get_themes() as $slug => $theme ) { $license = get_file_data( $theme->get_stylesheet_directory() . '/style.css', array( 'license' => 'License' ) ); $report['themes'][$slug] = array( 'version' => $theme->get( 'Version' ), 'active' => $slug === get_stylesheet(), 'license' => $license['license'] ); }
foreach ( array( 'WP_ENVIRONMENT_TYPE', 'WP_DEBUG', 'WP_DEBUG_DISPLAY', 'DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS', 'AUTOMATIC_UPDATER_DISABLED', 'DISABLE_WP_CRON', 'OFFSIDE_PUBLIC_LAUNCH' ) as $key ) { $report['config'][$key] = defined( $key ) ? constant( $key ) : null; }
$report['config']['blog_public'] = get_option( 'blog_public' );
$report['config']['private_media_outside_webroot'] = (bool) offside_media_root();
$report['config']['cleaner_python_exists'] = defined( 'OFFSIDE_MEDIA_PYTHON' ) && is_file( OFFSIDE_MEDIA_PYTHON );
$report['config']['proc_open'] = function_exists( 'proc_open' );
$report['config']['application_passwords'] = wp_is_application_passwords_available();
$report['config']['mfa_all'] = get_option( 'offside_mfa_policy' )['all'] ?? false;
foreach ( array( 'administrator', 'offside_journalist', 'offside_editor', 'offside_publisher' ) as $key ) { $report['roles'][$key] = get_role( $key )->capabilities; }
foreach ( get_users() as $u ) {
    if ( get_user_meta( $u->ID, 'offside_mfa_fixture', true ) ) { ++$report['users']['synthetic']; continue; }
    ++$report['users']['original'];
    if ( get_user_meta( $u->ID, 'wp_2fa_enabled_methods', true ) === 'totp' ) { ++$report['users']['original_totp']; }
}
file_put_contents( dirname( __DIR__ ) . '/.local/audit/inventory.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo wp_json_encode( array_intersect_key( $report, array_flip( array( 'versions', 'plugins', 'themes', 'config', 'users' ) ) ), JSON_PRETTY_PRINT ) . "\n";
