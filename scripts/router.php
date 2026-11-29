<?php
/** Local PHP server router. Document root must be .local/wordpress. */
$path = rawurldecode( parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) ?: '/' );
$root = realpath( $_SERVER['DOCUMENT_ROOT'] );
// Managed local backup: fail closed for every web request while DB/files are frozen.
if ( is_file( dirname( $root ) . '/run/recovery.pause' ) ) {
    http_response_code( 503 ); header( 'Content-Type: text/plain; charset=utf-8' ); header( 'Cache-Control: no-store' ); header( 'Retry-After: 60' ); echo 'Offside recovery maintenance.'; return;
}
// Never let PHP's static-file shortcut bypass attachment authorization.
if ( preg_match( '~^/wp-content/uploads(?:/|$)~i', str_replace( '\\', '/', $path ) ) ) {
    require $root . '/index.php';
    return;
}
$file = realpath( $root . $path );
if ( $file && str_starts_with( $file, $root . DIRECTORY_SEPARATOR ) && is_file( $file ) ) {
    return false;
}
if ( str_starts_with( $path, '/wp-admin' ) && ( $path === '/wp-admin' || $path === '/wp-admin/' ) ) {
    if ( $path === '/wp-admin' ) {
        header( 'Location: /wp-admin/' );
        return;
    }
    require $root . '/wp-admin/index.php';
    return;
}
require $root . '/index.php';
