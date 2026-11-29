<?php
/** Read-only verification of current-format native WP 2FA enrollments. */
function offside_mfa_check_existing_factors(): int {
    if ( ! class_exists( 'WP2FA\Methods\TOTP' ) || ! defined( 'WP2FA_ENCRYPT_KEY' ) ) {
        throw new RuntimeException( 'Native MFA provider or key is unavailable.' );
    }
    $count = 0;
    $prefix = WP2FA\Authenticator\Open_SSL::SECRET_KEY_PREFIX;
    $authenticated_prefix = $prefix . WP2FA\Authenticator\Open_SSL::AUTHENTICATED_PREFIX;
    foreach ( get_users() as $user ) {
        $method = get_user_meta( $user->ID, 'wp_2fa_enabled_methods', true );
        if ( $method === '' ) { continue; }
        if ( $method !== 'totp' ) { throw new RuntimeException( 'An unverified MFA method needs separate review.' ); }
        $stored = WP2FA\Methods\TOTP::get_user_totp_key( $user );
        if ( ! is_string( $stored ) || ! str_starts_with( $stored, $authenticated_prefix ) ) {
            throw new RuntimeException( 'A stored factor requires legacy-format review.' );
        }
        $plain = WP2FA\Authenticator\Open_SSL::decrypt( substr( $stored, strlen( $prefix ) ) );
        if ( ! WP2FA\Authenticator\Authentication::is_valid_key( $plain ) ) {
            throw new RuntimeException( 'The effective key cannot decrypt an existing factor.' );
        }
        unset( $plain, $stored );
        ++$count;
    }
    $policy = get_option( 'offside_mfa_policy', array() );
    $optional_demo = ( $policy['mode'] ?? '' ) === 'optional-demo' && empty( $policy['all'] ) && empty( $policy['users'] );
    if ( ! $count && ! $optional_demo ) { throw new RuntimeException( 'No enrolled TOTP factors to verify.' ); }
    return $count;
}
