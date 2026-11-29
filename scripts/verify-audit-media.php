<?php
/** Read-only live bytes: one public sample per format, derivatives and all rejected paths. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
define( 'WP_ADMIN', true ); require __DIR__ . '/load-local-wordpress.php'; require __DIR__ . '/mfa-test-lib.php';
$local = dirname( __DIR__ ) . '/.local'; $inventory = json_decode( file_get_contents( $local . '/media-clean-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
$report = array( 'status' => 'running', 'inventory_at' => $inventory['checked_at'], 'public_formats' => array(), 'derivatives' => 0, 'rejected_paths' => 0, 'served' => array(), 'checks' => array(), 'browser_acceptance' => false );
function am_check( $ok, $label ) { global $report; if ( ! $ok ) { throw new RuntimeException( $label ); } $report['checks'][] = $label; }
try {
    $dir = $local . '/audit/served'; wp_mkdir_p( $dir );
    foreach ( $inventory['records'] as $row ) {
        $ext = strtolower( pathinfo( $row['path'], PATHINFO_EXTENSION ) ); $format = $ext === 'jpeg' ? 'jpg' : $ext;
        $rejected = $row['state'] === 'needs-processing-or-review';
        $derivative = (bool) preg_match( '/-\d+x\d+\./', $row['path'] );
        if ( ! $rejected && ( ! $row['public_record'] || ( isset( $report['public_formats'][$format] ) && ( ! $derivative || $report['derivatives'] >= 2 ) ) ) ) { continue; }
        $url = wp_upload_dir()['baseurl'] . '/' . str_replace( '%2F', '/', rawurlencode( $row['path'] ) );
        $r = mf_http( mf_client(), $url );
        if ( $rejected ) { am_check( $r['status'] === 404 && $r['body'] === 'Not found.', 'Uncertified original/derivative does not serve source bytes' ); ++$report['rejected_paths']; continue; }
        am_check( $r['status'] === 200 && hash( 'sha256', $r['body'] ) === $row['output_sha256'], 'HTTP response equals certified cleaned bytes: ' . $row['path'] );
        am_check( str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ) && ( $r['headers']['x-content-type-options'] ?? '' ) === 'nosniff', 'Media delivery retains no-store and nosniff' );
        $path = $dir . '/' . count( $report['served'] ) . '.' . $ext; file_put_contents( $path, $r['body'] ); $report['served'][] = $path;
        $report['public_formats'][$format] = true; if ( $derivative ) { ++$report['derivatives']; }
    }
    am_check( ! array_diff( array( 'jpg', 'png', 'webp', 'pdf' ), array_keys( $report['public_formats'] ) ), 'All four supported public formats fetched and certified' );
    am_check( $report['derivatives'] >= 2, 'Generated image derivatives fetched through the same controller' );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/audit/media-http.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo wp_json_encode( array_diff_key( $report, array_flip( array( 'served', 'checks' ) ) ), JSON_PRETTY_PRINT ) . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
