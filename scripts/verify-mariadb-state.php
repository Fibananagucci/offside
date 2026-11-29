<?php
/** Verify a project MariaDB through the actual WordPress and SQL connections. */
if ( PHP_SAPI !== 'cli' || ! in_array( $argv[1] ?? '', array( 'capture', 'compare', 'probe' ), true ) ||
    ! preg_match( '/^11\.4\.\d+$/D', $argv[2] ?? '' ) ) { exit( 1 ); }

define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';
require __DIR__ . '/recovery-db.php';

function offside_maria_schema( mysqli $db, string $schema, bool $system ): array {
    $state = array();
    foreach ( $db->query( "SHOW FULL TABLES FROM `$schema`" )->fetch_all() as [ $name, $type ] ) {
        if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $name ) ) { throw new RuntimeException( 'Unsupported table name.' ); }
        $table = "`$schema`.`$name`";
        $definition = $db->query( "SHOW CREATE TABLE $table" )->fetch_row()[1];
        $structure = preg_replace( '/ AUTO_INCREMENT=\d+/', '', $definition );
        $state[$name] = array( 'structure' => hash( 'sha256', $structure ) );
        if ( $system && $type === 'BASE TABLE' ) {
            $state[$name]['checksum'] = $db->query( "CHECKSUM TABLE $table EXTENDED" )->fetch_row()[1];
        }
    }
    ksort( $state );
    return $state;
}

function offside_maria_version( wpdb $wp ): array {
    $version = $wp->get_row(
        'SELECT VERSION() AS version, @@version_ssl_library AS ssl_library, @@port AS port, @@datadir AS datadir,
                @@basedir AS basedir, @@bind_address AS bind_address, @@character_set_server AS charset,
                @@collation_server AS collation, @@sql_mode AS sql_mode, @@have_ssl AS have_ssl',
        ARRAY_A
    );
    if ( ! $version ) { throw new RuntimeException( 'Cannot identify the WordPress MariaDB connection.' ); }
    $version['wp_tls_protocol'] = $wp->get_row( "SHOW SESSION STATUS LIKE 'Ssl_version'", ARRAY_N )[1] ?? '';
    $version['wp_tls_cipher'] = $wp->get_row( "SHOW SESSION STATUS LIKE 'Ssl_cipher'", ARRAY_N )[1] ?? '';
    $version['wp_client'] = mysqli_get_client_info();
    return $version;
}

function offside_maria_transaction( mysqli $db, string $schema, string $options ): void {
    $table = "`$schema`.`$options`";
    $read = "SELECT option_value FROM $table WHERE option_name='blogdescription'";
    $before = $db->query( $read )->fetch_row()[0];
    $probe = 'synthetic-db-acceptance-' . bin2hex( random_bytes( 8 ) );
    $db->begin_transaction();
    try {
        $db->query( "UPDATE $table SET option_value='$probe' WHERE option_name='blogdescription'" );
        if ( $db->affected_rows !== 1 || $db->query( $read )->fetch_row()[0] !== $probe ) {
            throw new RuntimeException( 'Transactional read/write probe failed.' );
        }
    } finally {
        $db->rollback();
    }
    if ( $db->query( $read )->fetch_row()[0] !== $before ) { throw new RuntimeException( 'Rollback probe failed.' ); }
}

$mode = $argv[1];
$local = dirname( __DIR__ ) . '/.local';
$work = $local . '/mariadb-update';
$schema = isset( $offside_restore ) ? 'offside_restore' : 'offside_local';
$port = $offside_database_port ?? 3307;
$phase = 'project identity';
try {
    $actual = offside_maria_version( $wpdb );
    $database_dir = realpath( $actual['basedir'] );
    if ( $actual['version'] !== $argv[2] . '-MariaDB' || (int) $actual['port'] !== $port ||
        $actual['bind_address'] !== '127.0.0.1' || $actual['charset'] !== 'utf8mb4' ||
        realpath( $actual['datadir'] ) !== realpath( $local . '/data' ) ||
        ( ! $database_dir || dirname( $database_dir ) !== realpath( $local ) ) ||
        realpath( OFFSIDE_MEDIA_ROOT ) !== realpath( $local . '/private-media' ) || ! preg_match( '/^[a-zA-Z0-9_]+$/D', $wpdb->options ) ||
        $wpdb->get_var( 'SELECT DATABASE()' ) !== $schema ) {
        throw new RuntimeException( 'MariaDB project identity mismatch.' );
    }
    $credential_file = $local . '/credentials.json';
    $db = recovery_db( $credential_file, $port );
    if ( $db->server_info !== $actual['version'] ) { throw new RuntimeException( 'Project connection version mismatch.' ); }
    $access = $db->query( 'SHOW GRANTS FOR CURRENT_USER' )->fetch_all();
    $report = array( 'status' => 'passed', 'version' => $actual['version'], 'ssl_library' => $actual['ssl_library'],
        'wp_client' => $actual['wp_client'], 'wp_tls_protocol' => $actual['wp_tls_protocol'], 'wp_tls_cipher' => $actual['wp_tls_cipher'],
        'have_ssl' => $actual['have_ssl'], 'charset' => $actual['charset'], 'collation' => $actual['collation'], 'sql_mode' => $actual['sql_mode'] );
    unset( $actual );
    wp_mkdir_p( $work );
    $baseline = $work . '/database-baseline.json';
    if ( $mode !== 'probe' ) {
        $phase = 'SQL and system table fingerprints';
        $credentials = json_decode( file_get_contents( $credential_file ), true, 512, JSON_THROW_ON_ERROR );
        $admin = new mysqli( '127.0.0.1', 'root', $credentials['db_root_password'], '', $port );
        unset( $credentials );
        $state = array( 'rows' => recovery_fingerprint( $db ), 'wordpress_schema' => offside_maria_schema( $db, $schema, false ),
            'grants' => hash( 'sha256', serialize( $access ) ), 'system' => offside_maria_schema( $admin, 'mysql', true ),
            'configuration' => array_intersect_key( $report, array_flip( array( 'charset', 'collation', 'sql_mode' ) ) ) );
        $admin->close();
        if ( $mode === 'capture' ) {
            if ( is_file( $baseline ) || file_put_contents( $baseline, wp_json_encode( $state ) ) === false ) {
                throw new RuntimeException( 'Cannot create a new private baseline.' );
            }
        } else {
            $before = json_decode( file_get_contents( $baseline ), true, 512, JSON_THROW_ON_ERROR );
            $report['wordpress_tables'] = count( $state['rows'] );
            $report['wordpress_rows_exact'] = $before['rows'] === $state['rows'];
            $report['wordpress_schema_exact'] = $before['wordpress_schema'] === $state['wordpress_schema'];
            $report['grants_exact'] = $before['grants'] === $state['grants'];
            $report['configuration_exact'] = $before['configuration'] === $state['configuration'];
            $report['system_tables'] = count( $state['system'] );
            $report['system_changes'] = array_values( array_filter(
                array_unique( array_merge( array_keys( $state['system'] ), array_keys( $before['system'] ) ) ),
                fn( $name ) => ( $state['system'][$name] ?? null ) !== ( $before['system'][$name] ?? null )
            ) );
            $report['system_structure_changes'] = array_values( array_filter( $report['system_changes'],
                fn( $name ) => ( $state['system'][$name]['structure'] ?? null ) !== ( $before['system'][$name]['structure'] ?? null )
            ) );
            if ( ! $report['wordpress_rows_exact'] || ! $report['wordpress_schema_exact'] ||
                ! $report['grants_exact'] || ! $report['configuration_exact'] ) {
                $report['status'] = 'failed';
            }
        }
    }
    if ( $mode !== 'capture' && $report['status'] === 'passed' ) {
        $phase = 'transaction and rollback';
        offside_maria_transaction( $db, $schema, $wpdb->options );
        $report['read_write_rollback'] = true;
    }
    $phase = 'report and comparison';
    $file = $work . '/database-' . $mode . '.json';
    if ( file_put_contents( $file, wp_json_encode( $report, JSON_PRETTY_PRINT ) ) === false || $report['status'] !== 'passed' ) {
        throw new RuntimeException( 'MariaDB comparison failed.' );
    }
    $tls = $report['wp_tls_protocol'] ?: 'plain loopback';
    echo 'PASS: WordPress SQL ' . $report['version'] . '; ' . $report['ssl_library'] . '; ' . $report['wp_client'] . "; $tls.\n";
} catch ( Throwable $error ) {
    fwrite( STDERR, "MariaDB verification failed during $phase (" . get_class( $error ) . ', ' . (int) $error->getCode() . ").\n" );
    exit( 1 );
}
