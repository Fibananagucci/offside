<?php
/** Explicit container identity; never selected from a request parameter. */
function offside_container_origin(): string {
    if ( getenv( 'OFFSIDE_CONTAINER_DEMO' ) !== '1' || PHP_OS_FAMILY !== 'Linux' ) {
        throw new RuntimeException( 'This entry point is only for the isolated Linux Docker demo.' );
    }
    $origin = getenv( 'OFFSIDE_DEMO_ORIGIN' ) ?: '';
    if ( ! preg_match( '~^http://127\.0\.0\.1:([0-9]{4,5})$~D', $origin, $m ) || (int) $m[1] < 1024 || (int) $m[1] > 65535 ) {
        throw new RuntimeException( 'OFFSIDE_DEMO_ORIGIN must be a loopback HTTP origin with port 1024..65535.' );
    }
    return $origin;
}
function offside_container_database_matches(): bool {
    global $wpdb;
    return defined( 'OFFSIDE_CONTAINER_DEMO' ) && OFFSIDE_CONTAINER_DEMO === true &&
        DB_HOST === 'database:3306' && DB_NAME === 'offside_demo' && DB_USER === 'offside_demo' &&
        $wpdb->get_var( 'SELECT DATABASE()' ) === 'offside_demo' &&
        get_option( 'home' ) === offside_container_origin() &&
        realpath( OFFSIDE_MEDIA_ROOT ) === realpath( dirname( __DIR__ ) . '/.local/private-media' );
}
