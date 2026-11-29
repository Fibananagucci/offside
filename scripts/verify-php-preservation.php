<?php
/** CLI check before/after an offline runtime switch. All comparisons stay local. */
if ( PHP_SAPI !== 'cli' || ! in_array( $argv[1] ?? '', array( 'capture', 'compare' ), true ) ) { exit( 1 ); }
$component = $argv[2] ?? 'php';
if ( ! in_array( $component, array( 'php', 'mariadb', 'worker' ), true ) ) { exit( 1 ); }
define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
require __DIR__ . '/recovery-db.php';

$local = dirname( __DIR__ ) . '/.local';
$work = $local . '/' . $component . '-update';
$baseline = $work . '/protected-baseline.json';
$mode = $argv[1];
try {
    $port = isset( $offside_restore ) ? $offside_database_port : 3307;
    $db = recovery_db( $local . '/credentials.json', $port );
    if ( realpath( $db->query( 'SELECT @@datadir' )->fetch_row()[0] ) !== realpath( $local . '/data' ) ||
        realpath( OFFSIDE_MEDIA_ROOT ) !== realpath( $local . '/private-media' ) ) {
        throw new RuntimeException( 'Target database or media identity mismatch.' );
    }
    if ( $mode === 'capture' && is_file( $baseline ) ) { throw new RuntimeException( 'Existing baseline preserved.' ); }
    $before = $mode === 'compare' ? json_decode( file_get_contents( $baseline ), true, 512, JSON_THROW_ON_ERROR ) : null;
    $nonce = $before['nonce'] ?? bin2hex( random_bytes( 32 ) );
    if ( empty( get_option( 'offside_mfa_policy' )['all'] ) || ! defined( 'WP2FA_ENCRYPT_KEY' ) ) {
        throw new RuntimeException( 'Expected the native all-user MFA policy and effective key.' );
    }
    $enrolled = 0;
    foreach ( get_users() as $user ) {
        if ( get_user_meta( $user->ID, 'wp_2fa_enabled_methods', true ) !== 'totp' ) { continue; }
        // The enrollment getter can migrate or generate factors. Probe the stored value without saving anything.
        $stored = (string) WP2FA\Methods\TOTP::get_user_totp_key( $user->ID );
        $ciphertext = substr( $stored, 4 );
        $factor = match ( substr( $stored, 0, 4 ) ) {
            WP2FA\Authenticator\Open_SSL::SECRET_KEY_PREFIX => WP2FA\Authenticator\Open_SSL::decrypt( $ciphertext ),
            'ssl_' => WP2FA\Authenticator\Open_SSL::decrypt_legacy( $ciphertext ),
            'wps_' => WP2FA\Authenticator\Open_SSL::decrypt_wps( $ciphertext ),
            default => '',
        };
        if ( ! $factor || ! WP2FA\Authenticator\Authentication::is_valid_key( $factor ) ) {
            throw new RuntimeException( 'A stored MFA factor did not decrypt.' );
        }
        unset( $factor, $stored, $ciphertext );
        ++$enrolled;
    }
    if ( ! $enrolled ) { throw new RuntimeException( 'No stored factors to verify.' ); }

    $tables = recovery_fingerprint( $db );
    unset( $tables[$wpdb->options] );
    $options = $db->query( "SELECT option_name, option_value, autoload FROM `{$wpdb->options}` ORDER BY option_name" )->fetch_all();
    $options = array_filter( $options, fn( $row ) => ! preg_match( '/^_(?:site_)?transient_/', $row[0] ) );
    $media = array();
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( OFFSIDE_MEDIA_ROOT, FilesystemIterator::SKIP_DOTS ) );
    foreach ( $files as $file ) {
        if ( ! $file->isFile() || $file->isLink() ) { throw new RuntimeException( 'Unexpected entry in media file tree.' ); }
        $digest = hash_file( 'sha256', $file->getPathname() );
        if ( $digest === false ) { throw new RuntimeException( 'Cannot fingerprint all media files.' ); }
        $media[$file->getPathname()] = $digest;
    }
    ksort( $media );
    $state = array(
        'tables' => hash( 'sha256', serialize( $tables ) ),
        'options' => hash( 'sha256', serialize( $options ) ),
        'media' => hash( 'sha256', serialize( $media ) ),
        'ini' => hash_file( 'sha256', $local . '/php.ini' ),
        'config' => hash_file( 'sha256', ABSPATH . 'wp-config.php' ),
        'effective_key' => hash_hmac( 'sha256', WP2FA_ENCRYPT_KEY, $nonce ),
        'factors' => $enrolled, 'media_files' => count( $media ),
    );
    wp_mkdir_p( $work );
    if ( $mode === 'capture' ) {
        $report = array( 'nonce' => $nonce, 'state' => $state );
        if ( file_put_contents( $baseline, wp_json_encode( $report ) ) === false ) { throw new RuntimeException( 'Could not save private baseline.' ); }
        echo "PASS: private runtime baseline captured; $enrolled stored MFA factors decrypted.\n";
    } else {
        $same = array();
        foreach ( $state as $field => $value ) { $same[$field] = $value === ( $before['state'][$field] ?? null ); }
        $passed = ! in_array( false, $same, true );
        $report = array( 'status' => $passed ? 'passed' : 'failed', 'php' => PHP_VERSION, 'unchanged' => $same,
            'decrypted_enrollments' => $enrolled, 'media_files' => count( $media ) );
        if ( file_put_contents( $work . '/preservation.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ) === false ) {
            throw new RuntimeException( 'Could not save preservation result.' );
        }
        if ( ! $passed ) { throw new RuntimeException( 'Preservation failed. See private component-level result.' ); }
        echo "PASS: database, config, MFA and media preserved; $enrolled stored factors decrypted.\n";
    }
} catch ( Throwable $error ) {
    fwrite( STDERR, "Runtime preservation check failed; inspect the protected report and local logs.\n" );
    exit( 1 );
}
