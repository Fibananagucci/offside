<?php
/** WordPress REST routes are case-insensitive; protect both normal URL entry points. */
require __DIR__ . '/page-media-test-helpers.php';
$f = json_decode( file_get_contents( $local . '/page-media-verification.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
try {
    foreach ( array( 'private' => $f['media']['unreferenced'], 'public' => $f['media']['initial'][0] ) as $kind => $id ) {
        foreach ( array( '/wp-json/wp/v2/media/', '/wp-json/wp/v2/MeDiA/', '/?rest_route=/wp/v2/media/', '/?rest_route=/wp/v2/MeDiA/' ) as $base ) {
            foreach ( array( 'anon', 'admin', 'journalist', 'editor', 'publisher' ) as $who ) {
                $r = wf_http( $who, $base . $id ); $allowed = $kind === 'public' || $who === 'admin';
                wf_check( $allowed ? $r['status'] === 200 && (int) ( $r['json']['id'] ?? 0 ) === (int) $id : in_array( $r['status'], array( 403, 404 ), true ) && ! str_contains( $r['body'], 'SYNTHETIC_PRIVATE_' ) && ! str_contains( $r['body'], 'source_url' ), $kind . ' ' . $who . ' correct content/access through ' . $base );
                wf_check( str_contains( $r['headers']['cache-control'] ?? '', 'no-store' ), $kind . ' ' . $who . ' no-store through ' . $base );
            }
        }
    }
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/page-media-routes-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Page media REST variants: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
