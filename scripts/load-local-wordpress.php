<?php
/** Minimal request context for WordPress/Polylang in CLI utilities. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$offside_local_root = dirname( __DIR__ ) . '/.local';
$offside_local_port = 8080;
if ( is_file( $offside_local_root . '/restore.json' ) ) {
    $offside_restore = json_decode( file_get_contents( $offside_local_root . '/restore.json' ), true, 512, JSON_THROW_ON_ERROR );
    $offside_local_port = (int) ( $offside_restore['web_port'] ?? 0 );
    $offside_database_port = (int) ( $offside_restore['db_port'] ?? 0 );
    if ( $offside_local_port < 1024 || $offside_local_port > 65535 || $offside_local_port === 8080
        || $offside_database_port < 1024 || $offside_database_port > 65535 || $offside_database_port === 3307
        || ( $offside_restore['origin'] ?? '' ) !== 'http://127.0.0.1:' . $offside_local_port ) {
        throw new RuntimeException( 'Invalid isolated restore identity.' );
    }
}
if ( getenv( 'OFFSIDE_CONTAINER_DEMO' ) === '1' ) {
    if ( isset( $offside_restore ) ) { throw new RuntimeException( 'Container and Windows restore identities cannot be mixed.' ); }
    require_once dirname( __DIR__ ) . '/container/context.php';
    $offside_local_port = (int) parse_url( offside_container_origin(), PHP_URL_PORT );
}
$_SERVER['HTTP_HOST'] = '127.0.0.1:' . $offside_local_port;
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['SERVER_PORT'] = (string) $offside_local_port;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once $offside_local_root . '/wordpress/wp-load.php';
if ( wp_get_environment_type() !== 'local' ) { throw new RuntimeException( 'Local environment required.' ); }
if ( getenv( 'OFFSIDE_CONTAINER_DEMO' ) === '1' && ! ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) && ! offside_container_database_matches() ) {
    throw new RuntimeException( 'Container WordPress, database and media identity mismatch.' );
}
if ( isset( $offside_restore ) ) {
    global $wpdb;
    if ( get_option( 'home' ) !== $offside_restore['origin']
        || (int) $wpdb->get_var( 'SELECT @@port' ) !== $offside_database_port
        || realpath( $wpdb->get_var( 'SELECT @@datadir' ) ) !== realpath( $offside_local_root . '/data' )
        || realpath( OFFSIDE_MEDIA_ROOT ) !== realpath( $offside_local_root . '/private-media' ) ) {
        throw new RuntimeException( 'Restored WordPress, database and media roots must match the isolated target.' );
    }
}
