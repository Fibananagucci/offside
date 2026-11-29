<?php
/** Test transport only. Installed manually outside the production source tree. */
if ( ! defined( 'ABSPATH' ) || wp_get_environment_type() !== 'local' ) { return; }
$offside_n1_local = dirname( rtrim( ABSPATH, '/\\' ) );
$offside_n1_restore = json_decode( (string) @file_get_contents( $offside_n1_local . '/restore.json' ), true );
if ( ( $offside_n1_restore['name'] ?? '' ) !== 'n1-acceptance' || ( $offside_n1_restore['web_port'] ?? 0 ) !== 8213 ) { return; }
define( 'OFFSIDE_N1_TEST_TRANSPORT', true );
add_filter( 'pre_http_request', function ( $result, $args, $url ) use ( $offside_n1_local ) {
    $updates = wp_parse_url( $url, PHP_URL_HOST ) === 'api.wordpress.org';
    file_put_contents( $offside_n1_local . '/n1-transport.log', ( $updates ? 'update' : 'other' ) . PHP_EOL, FILE_APPEND | LOCK_EX );
    if ( $updates ) {
        if ( wp_parse_url( $url, PHP_URL_PATH ) === '/core/version-check/1.7/' ) {
            return array( 'headers' => array(), 'response' => array( 'code' => 200 ), 'body' => '{"offers":[]}' );
        }
        return new WP_Error( 'n1_offline_update', 'Unrelated update endpoint is offline in this fixture.' );
    }
    $mode = trim( (string) @file_get_contents( $offside_n1_local . '/n1-transport-mode' ) );
    if ( $mode === 'redirect' ) {
        return array( 'headers' => array( 'location' => 'https://example.invalid/elsewhere' ), 'response' => array( 'code' => 302 ), 'body' => '' );
    }
    if ( $mode === 'changed' ) {
        return array( 'headers' => array(), 'response' => array( 'code' => 200 ), 'body' => '{"title":"N1 synthetic provider replacement"}' );
    }
    return new WP_Error( 'n1_offline', 'Synthetic provider unavailable.' );
}, PHP_INT_MAX, 3 );
