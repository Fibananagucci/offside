<?php
/** Managed local wp-config loader. WP 2FA owns all factor cryptography. */
function offside_load_mfa_key( string $path, string $expected_digest ): void {
    $value = is_file( $path ) && ! is_link( $path ) ? @file_get_contents( $path, false, null, 0, 1025 ) : false;
    if ( ! is_string( $value ) || $value === '' || strlen( $value ) > 1024 ||
        ! hash_equals( $expected_digest, hash( 'sha256', $value ) ) || defined( 'WP2FA_ENCRYPT_KEY' ) ) {
        if ( PHP_SAPI === 'cli' ) {
            fwrite( STDERR, "Offside MFA configuration unavailable. Restore the original key.\n" );
        } else {
            http_response_code( 503 );
            header( 'Content-Type: text/plain; charset=utf-8' );
            header( 'Cache-Control: no-store' );
            echo 'Offside MFA configuration unavailable.';
        }
        exit( 1 );
    }
    define( 'WP2FA_ENCRYPT_KEY', $value );
    define( 'OFFSIDE_MFA_KEY_MANAGED', true );
}
