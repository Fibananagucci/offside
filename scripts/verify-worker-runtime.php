<?php
/** Local CLI checks through PHP proc_open and the real media preparation entry point. */
if ( PHP_SAPI !== 'cli' || ! in_array( $argv[1] ?? '', array( '3.12.10', '3.14.10' ), true ) ||
    ! in_array( $argv[2] ?? '', array( 'probe', 'fresh', 'missing', 'timeout' ), true ) ) { exit( 1 ); }

define( 'WP_ADMIN', true );
require __DIR__ . '/load-local-wordpress.php';

$mode = $argv[2];
$local = dirname( __DIR__ ) . '/.local';
$work = $local . '/worker-update';
$relative = isset( $offside_restore ) ? '/python-runtime/python.exe' : '/media-tools/Scripts/python.exe';
$phase = 'target identity';
try {
    if ( wp_normalize_path( OFFSIDE_MEDIA_PYTHON ) !== wp_normalize_path( $local . $relative ) ||
        realpath( OFFSIDE_MEDIA_ROOT ) !== realpath( $local . '/private-media' ) ||
        ( in_array( $mode, array( 'missing', 'timeout' ), true ) && ! isset( $offside_restore ) ) ) {
        throw new RuntimeException( 'Unexpected worker, media root or fault-test target.' );
    }
    if ( ! wp_mkdir_p( $work ) ) { throw new RuntimeException( 'Cannot create acceptance evidence directory.' ); }
    $report = array( 'status' => 'passed', 'mode' => $mode, 'checks' => array() );
    if ( $mode === 'probe' ) {
        $phase = 'configured PHP subprocess';
        $args = array( OFFSIDE_MEDIA_PYTHON, '-B', __DIR__ . '/media-runtime.py', 'inspect' );
        if ( $argv[1] === '3.14.10' ) { $args[] = dirname( __DIR__ ) . '/config/media-runtime.json'; }
        $pipes = array();
        $process = proc_open( $args, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ),
            2 => array( 'file', $work . '/probe-errors.log', 'w' ) ), $pipes, null, null, array( 'bypass_shell' => true ) );
        if ( ! is_resource( $process ) ) { throw new RuntimeException( 'PHP failed to launch the configured worker.' ); }
        fclose( $pipes[0] );
        $payload = stream_get_contents( $pipes[1], 65536 );
        fclose( $pipes[1] );
        if ( proc_close( $process ) !== 0 ) { throw new RuntimeException( 'Selected Python runtime probe failed.' ); }
        $runtime = json_decode( $payload, true, 512, JSON_THROW_ON_ERROR );
        if ( $runtime['python'] !== $argv[1] || $runtime['bits'] !== 64 ||
            realpath( $runtime['executable'] ) !== realpath( OFFSIDE_MEDIA_PYTHON ) ) {
            throw new RuntimeException( 'PHP did not launch the expected project runtime.' );
        }
        $report['runtime'] = $runtime;
    } else {
        $phase = 'fresh media preparation';
        $files = $mode === 'fresh' ? array( 'worker.jpg', 'worker.png', 'worker.webp', 'worker.pdf' ) : array( "$mode.png" );
        foreach ( $files as $name ) {
            $file = $work . '/fixtures/' . $name;
            $paths = offside_clean_paths( $file );
            if ( is_wp_error( $paths ) || is_file( $paths['output'] ) || is_file( $paths['receipt'] ) ) {
                throw new RuntimeException( 'Expected a new synthetic input absent from the clean cache.' );
            }
            $start = microtime( true );
            $result = offside_clean_prepare( $file );
            $seconds = microtime( true ) - $start;
            if ( $paths['source_sha256'] !== hash_file( 'sha256', $file ) ) { throw new RuntimeException( 'Source bytes changed.' ); }
            if ( $mode === 'fresh' ) {
                if ( is_wp_error( $result ) || is_wp_error( offside_clean_cached( $file ) ) ||
                    ( $result['version'] ?? '' ) !== '1' || $result['sha256'] !== hash_file( 'sha256', $paths['output'] ) ||
                    str_contains( file_get_contents( $paths['output'] ), 'OFFSIDE_WORKER_TEST_META_' ) ) {
                    throw new RuntimeException( 'Fresh worker output or v1 receipt invalid.' );
                }
                $report['checks'][] = array( 'fixture' => $name, 'receipt' => '1', 'sha256' => $result['sha256'] );
                continue;
            }
            $message = $mode === 'timeout' ? 'Перевищено час обробки.' : 'налаштувати OFFSIDE_MEDIA_PYTHON';
            if ( ! is_wp_error( $result ) || $result->get_error_code() !== 'offside_media_clean' ||
                ! str_contains( $result->get_error_message(), $message ) || is_file( $paths['output'] ) ||
                is_file( $paths['receipt'] ) || glob( $paths['output'] . '.*.tmp*' ) ||
                ( $mode === 'timeout' && ( $seconds < 44 || $seconds > 60 ) ) ) {
                throw new RuntimeException( 'Fault did not fail closed or did not clean its scratch files.' );
            }
            $report['checks'][] = array( 'fixture' => $name, 'fail_closed' => true, 'seconds' => round( $seconds, 2 ) );
        }
    }
    $file = "$work/$mode.json";
    if ( file_put_contents( $file, wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) === false ) {
        throw new RuntimeException( 'Cannot save private worker report.' );
    }
    echo "PASS: PHP media worker $mode.\n";
} catch ( Throwable $error ) {
    fwrite( STDERR, "Worker verification failed during $phase (" . get_class( $error ) . ").\n" );
    exit( 1 );
}
