<?php
/** Exercise native MFA with an existing, marked synthetic authenticator. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }

require __DIR__ . '/mfa-test-lib.php';

function key_login_check( bool $ok, string $label ): void {
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    echo "PASS: $label\n";
}

function key_login_challenge( $client, array $account ): array {
    $challenge = mf_password( $client, $account );
    key_login_check(
        str_contains( $challenge['body'], 'wp-auth-nonce' ) && ! str_contains( $challenge['body'], 'wpadminbar' ),
        'Password alone requires native MFA'
    );
    return $challenge;
}

function key_login_dashboard( array $response ): bool {
    return $response['status'] === 200 && str_starts_with( $response['url'], admin_url() ) &&
        str_contains( $response['body'], 'wpadminbar' );
}

function key_login_logout( $client, array $page ): void {
    $html = new DOMDocument();
    @$html->loadHTML( $page['body'] );
    $logout = $html->getElementById( 'wp-admin-bar-logout' );
    $href = $logout ? $logout->getElementsByTagName( 'a' )->item( 0 )?->getAttribute( 'href' ) : null;
    if ( ! $href || ! str_contains( $href, 'action=logout' ) || ! str_contains( $href, '_wpnonce=' ) ) {
        throw new RuntimeException( 'Native logout link unavailable' );
    }
    mf_http( $client, $href );
    key_login_check( ! key_login_dashboard( mf_http( $client, '/wp-admin/' ) ), 'Native logout revokes dashboard access' );
}

function key_login_totp( $client, array $account ): array {
    $challenge = key_login_challenge( $client, $account );
    if ( time() % 30 >= 25 ) { sleep( 31 - time() % 30 ); }
    return mf_factor( $client, $challenge, WP2FA\Authenticator\Authentication::calc_totp( $account['seed'] ) );
}

$phase = 'local target and marked test fixture';
try {
    $root = realpath( $argv[1] ?? '' );
    if ( ! $root ) { throw new RuntimeException( 'Expected an existing Offside root' ); }
    $local = $root . '/.local';
    $restore = is_file( $local . '/restore.json' ) ? json_decode( file_get_contents( $local . '/restore.json' ), true ) : null;
    $port = $restore ? (int) $restore['web_port'] : 8080;
    define( 'WP_ADMIN', true );
    $_SERVER['HTTP_HOST'] = '127.0.0.1:' . $port;
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require $local . '/wordpress/wp-load.php';
    $account = json_decode( file_get_contents( $local . '/mfa/fixtures.json' ), true, 512, JSON_THROW_ON_ERROR )['admin'];
    $user = get_userdata( $account['id'] );
    if ( ! defined( 'OFFSIDE_MFA_KEY_MANAGED' ) || get_option( 'wp_2fa_secret_key', null ) !== null ||
        home_url() !== 'http://127.0.0.1:' . $port ||
        realpath( $wpdb->get_var( 'SELECT @@datadir' ) ) !== realpath( $local . '/data' ) ||
        ! $user || $user->user_login !== $account['login'] || ! get_user_meta( $user->ID, 'offside_mfa_fixture', true ) ) {
        throw new RuntimeException( 'Unexpected MFA target or fixture' );
    }
    require __DIR__ . '/mfa-key-readonly.php';
    $stored_count = offside_mfa_check_existing_factors();
    $stored = WP2FA\Methods\TOTP::get_user_totp_key( $user );

    $phase = 'original test authenticator and logout';
    $client = mf_client();
    $dashboard = key_login_totp( $client, $account );
    $first_slot = intdiv( time(), 30 );
    key_login_check( key_login_dashboard( $dashboard ), 'Native TOTP login with the existing test authenticator' );
    key_login_logout( $client, $dashboard );

    $phase = 'native one-time recovery code';
    $backup = mf_client();
    $codes = WP2FA\Methods\Backup_Codes::generate_codes( $user );
    $dashboard = mf_factor( $backup, key_login_challenge( $backup, $account ), $codes[0], true );
    key_login_check( key_login_dashboard( $dashboard ), 'Native recovery code login in marked fixture' );
    key_login_logout( $backup, $dashboard );
    $again = mf_client();
    $replayed = mf_factor( $again, key_login_challenge( $again, $account ), $codes[0], true );
    key_login_check( ! key_login_dashboard( $replayed ) && str_contains( $replayed['body'], 'Invalid backup code' ), 'Used recovery code is rejected' );
    unset( $codes );

    $phase = 'repeat sign-in and factor integrity';
    if ( intdiv( time(), 30 ) === $first_slot ) { sleep( 31 - time() % 30 ); }
    $dashboard = key_login_totp( $client, $account );
    key_login_check( key_login_dashboard( $dashboard ), 'Native TOTP sign-in succeeds again after logout' );
    key_login_logout( $client, $dashboard );
    wp_cache_delete( $user->ID, 'user_meta' );
    key_login_check(
        $stored === WP2FA\Methods\TOTP::get_user_totp_key( $user ) && offside_mfa_check_existing_factors() === $stored_count,
        "All $stored_count enrolled factors still decrypt and the tested factor is unchanged"
    );
} catch ( Throwable $error ) {
    fwrite( STDERR, "MFA key login verification failed during $phase.\n" );
    exit( 1 );
}
