<?php
/** CLI helper for the maintenance-gated native WP 2FA key move. */
if ( PHP_SAPI !== 'cli' || ! in_array( $argv[1] ?? '', array( 'stage', 'reactivate', 'ready', 'cutover', 'verify', 'recover', 'legacy-check' ), true ) ) { exit( 1 ); }
require __DIR__ . '/recovery-db.php';
require __DIR__ . '/mfa-key-readonly.php';

function offside_config_state( mysqli $db, string $options ): array {
    $tables = recovery_fingerprint( $db );
    unset( $tables[$options] );
    $rows = $db->query( "SELECT option_id, option_name, option_value, autoload FROM `$options` ORDER BY option_id" )->fetch_all();
    $rows = array_filter( $rows, fn( $row ) => $row[1] !== 'wp_2fa_secret_key' && ! preg_match( '/^_(?:site_)?transient_/', $row[1] ) );
    return array( 'tables' => $tables, 'options' => hash( 'sha256', serialize( array_values( $rows ) ) ) );
}

function offside_config_key_row( mysqli $db, string $options ): ?array {
    return $db->query( "SELECT option_id, option_value, autoload FROM `$options` WHERE option_name='wp_2fa_secret_key'" )->fetch_assoc() ?: null;
}

function offside_config_write_new( string $path, string $value ): void {
    $handle = fopen( $path, 'xb' );
    if ( ! $handle ) { throw new RuntimeException( 'Cannot stage a new private file.' ); }
    try {
        if ( fwrite( $handle, $value ) !== strlen( $value ) || ! fflush( $handle ) ) {
            throw new RuntimeException( 'Private staging write did not complete.' );
        }
    } finally {
        fclose( $handle );
    }
}

$mode = $argv[1];
$phase = 'maintenance and target identity';
try {
    $root = realpath( $argv[2] ?? '' );
    if ( ! $root ) { throw new RuntimeException( 'Offside target required.' ); }
    $local = $root . '/.local';
    $work = $local . '/mfa-key-update';
    $keyfile = $local . '/mfa-key/encryption.key';
    $marker = json_decode( file_get_contents( $local . '/run/recovery.pause' ), true, 512, JSON_THROW_ON_ERROR );
    if ( ( $marker['purpose'] ?? '' ) !== 'offside-mfa-key-move' ) { throw new RuntimeException( 'Key migration maintenance is required.' ); }
    $restore = is_file( $local . '/restore.json' ) ? json_decode( file_get_contents( $local . '/restore.json' ), true, 512, JSON_THROW_ON_ERROR ) : null;
    $port = $restore ? (int) $restore['db_port'] : 3307;
    $web = $restore ? (int) $restore['web_port'] : 8080;
    if ( $restore && ( $port === 3307 || $web === 8080 || ! is_file( $local . '/RESTORED' ) ) ) {
        throw new RuntimeException( 'Expected an independent restored site.' );
    }
    $db = recovery_db( $local . '/credentials.json', $port );
    if ( realpath( $db->query( 'SELECT @@datadir' )->fetch_row()[0] ) !== realpath( $local . '/data' ) ) {
        throw new RuntimeException( 'Database identity mismatch.' );
    }
    $state = $mode === 'stage' ? null : json_decode( file_get_contents( $work . '/state.json' ), true, 512, JSON_THROW_ON_ERROR );
    $phase = 'protected recovery';
    if ( $mode === 'recover' ) {
        $options = $state['options_table'];
        if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $options ) ) { throw new RuntimeException( 'Invalid options table.' ); }
        $value = file_get_contents( $keyfile );
        if ( ! is_string( $value ) || ! hash_equals( $state['digest'], hash( 'sha256', $value ) ) ) {
            throw new RuntimeException( 'Recover the original key from the verified backup.' );
        }
        $current = offside_config_key_row( $db, $options );
        if ( $current && ( ! hash_equals( $value, $current['option_value'] ) || $current['option_id'] !== $state['key_id'] ) ) {
            throw new RuntimeException( 'Database key changed outside this migration.' );
        }
        $db->begin_transaction();
        try {
            if ( ! $current ) {
                $sql = $db->prepare( "INSERT INTO `$options` (option_id, option_name, option_value, autoload) VALUES (?, 'wp_2fa_secret_key', ?, ?)" );
                $sql->execute( array( $state['key_id'], $value, $state['key_autoload'] ) );
            }
            $sql = $db->prepare( "UPDATE `$options` SET option_value=? WHERE option_name='active_plugins'" );
            $sql->execute( array( serialize( $state['plugins'] ) ) );
            $db->commit();
        } catch ( Throwable $error ) {
            $db->rollback();
            throw $error;
        }
        echo "Protected database fallback and plugin activation restored.\n";
        exit( 0 );
    }

    $phase = 'WordPress bootstrap';
    define( 'WP_ADMIN', true );
    $_SERVER['HTTP_HOST'] = '127.0.0.1:' . $web;
    $_SERVER['SERVER_NAME'] = '127.0.0.1';
    $_SERVER['SERVER_PORT'] = (string) $web;
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require $local . '/wordpress/wp-load.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $native_plugin = 'wp-2fa/wp-2fa.php';
    if ( is_multisite() || wp_get_environment_type() !== 'local' || home_url() !== 'http://127.0.0.1:' . $web ||
        realpath( OFFSIDE_MEDIA_ROOT ) !== realpath( $local . '/private-media' ) ||
        ! preg_match( '/^[a-zA-Z0-9_]+$/D', $wpdb->options ) ) {
        throw new RuntimeException( 'Unsupported WordPress target.' );
    }
    $options = $wpdb->options;
    $active = get_option( 'active_plugins' );
    $row = offside_config_key_row( $db, $options );
    $phase = $mode;

    if ( $mode === 'stage' ) {
        $phase = 'stage / native plugin and database key';
        if ( ! defined( 'WP_2FA_VERSION' ) || WP_2FA_VERSION !== '4.3.0' ||
            defined( 'OFFSIDE_MFA_KEY_MANAGED' ) || ! $row || ! defined( 'WP2FA_ENCRYPT_KEY' ) ||
            ! hash_equals( $row['option_value'], WP2FA_ENCRYPT_KEY ) || ! in_array( $native_plugin, $active, true ) ||
            ! ( get_option( 'offside_mfa_policy' )['all'] ?? false ) ) {
            throw new RuntimeException( 'Expected the original database key and all-user MFA.' );
        }
        $phase = 'stage / read-only factor inventory';
        $factors = offside_mfa_check_existing_factors();
        $phase = 'stage / WordPress configuration layout';
        $old = file_get_contents( ABSPATH . 'wp-config.php' );
        $anchor = "require_once ABSPATH . 'wp-settings.php';";
        if ( ! is_string( $old ) || substr_count( $old, $anchor ) !== 1 || str_contains( $old, 'WP2FA_ENCRYPT_KEY' ) ||
            str_contains( $old, 'mfa-key-bootstrap.php' ) ) {
            throw new RuntimeException( 'Unexpected WordPress configuration layout.' );
        }
        $phase = 'stage / protected files and database state';
        $digest = hash( 'sha256', $row['option_value'] );
        $loader = "require_once dirname( __DIR__, 2 ) . '/scripts/mfa-key-bootstrap.php';\n"
            . "offside_load_mfa_key( dirname( __DIR__ ) . '/mfa-key/encryption.key', '$digest' );\n";
        offside_config_write_new( $keyfile, $row['option_value'] );
        offside_config_write_new( $work . '/candidate.php', str_replace( $anchor, $loader . $anchor, $old ) );
        offside_config_write_new( $work . '/state.json', json_encode( array(
            'options_table' => $options, 'key_id' => $row['option_id'], 'key_autoload' => $row['autoload'],
            'digest' => $digest, 'plugins' => $active, 'factors' => $factors, 'database' => offside_config_state( $db, $options ),
        ), JSON_THROW_ON_ERROR ) );
        $phase = 'stage / native plugin deactivation';
        deactivate_plugins( $native_plugin, true );
        if ( is_plugin_active( $native_plugin ) ) { throw new RuntimeException( 'Native WP 2FA could not be suspended.' ); }
        echo "Protected source staged; native provider suspended behind maintenance.\n";
        exit( 0 );
    }

    if ( $mode === 'legacy-check' ) {
        if ( defined( 'OFFSIDE_MFA_KEY_MANAGED' ) || ! $row || ! is_plugin_active( $native_plugin ) ||
            ! hash_equals( $row['option_value'], WP2FA_ENCRYPT_KEY ) ||
            ! hash_equals( $state['digest'], hash( 'sha256', WP2FA_ENCRYPT_KEY ) ) ||
            offside_mfa_check_existing_factors() !== $state['factors'] ||
            offside_config_state( $db, $options ) !== $state['database'] ) {
            throw new RuntimeException( 'Fallback recovery could not be verified.' );
        }
        echo "PASS: original config and native fallback recovered.\n";
        exit( 0 );
    }

    if ( ! defined( 'OFFSIDE_MFA_KEY_MANAGED' ) || $options !== $state['options_table'] ||
        ! hash_equals( $state['digest'], hash( 'sha256', WP2FA_ENCRYPT_KEY ) ) ) {
        throw new RuntimeException( 'Expected the original key from protected configuration.' );
    }
    if ( $mode === 'reactivate' ) {
        if ( is_plugin_active( $native_plugin ) || is_wp_error( activate_plugin( $native_plugin, '', false, true ) ) ) {
            throw new RuntimeException( 'Native WP 2FA could not be reactivated.' );
        }
        $current = get_option( 'active_plugins' );
        if ( array_diff( $current, $state['plugins'] ) || array_diff( $state['plugins'], $current ) ) {
            throw new RuntimeException( 'Native plugin set changed.' );
        }
        if ( $current !== $state['plugins'] ) { update_option( 'active_plugins', $state['plugins'] ); }
        echo "Native provider reactivated with the protected key.\n";
        exit( 0 );
    }

    $factors = offside_mfa_check_existing_factors();
    if ( ! is_plugin_active( $native_plugin ) || ! hash_equals( WP2FA\WP2FA::get_secret_key(), WP2FA_ENCRYPT_KEY ) ||
        $factors !== $state['factors'] || offside_config_state( $db, $options ) !== $state['database'] ) {
        throw new RuntimeException( 'Factors, provider state or project data changed.' );
    }
    if ( $mode !== 'verify' ) {
        if ( ! $row || $row['option_id'] !== $state['key_id'] || ! hash_equals( WP2FA_ENCRYPT_KEY, $row['option_value'] ) ) {
            throw new RuntimeException( 'Old database key does not match the proven protected copy.' );
        }
        if ( $mode === 'cutover' && ! delete_option( 'wp_2fa_secret_key' ) ) {
            throw new RuntimeException( 'Old database option could not be removed.' );
        }
    }
    if ( $mode === 'verify' && $row ) { throw new RuntimeException( 'Database key still present.' ); }
    echo "PASS: $mode; original key verified, $factors stored factors decrypted, application data preserved.\n";
} catch ( Throwable $error ) {
    fwrite( STDERR, "MFA key migration failed during $phase.\n" );
    exit( 1 );
}
