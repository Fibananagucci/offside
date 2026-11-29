<?php
/** Read-only final preview regression, no browser acceptance claimed. */
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true ); require __DIR__ . '/verify-editorial.php';
$ui = json_decode( file_get_contents( $local . '/editorial-ui-fixtures.json' ), true );
$crop = json_decode( file_get_contents( $local . '/editorial-crop-fixture.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'checks' => array(), 'status' => 'running', 'browser_acceptance' => false );
try {
    foreach ( array( 'uk' => $ui['posts']['uk'], 'en' => $ui['posts']['en'], 'private' => $crop['post'] ) as $lang => $id ) {
        $state = wf_state_test( 'editor', $id ); $preview = wf_http( 'editor', $state['preview'] );
        wf_check( $preview['status'] === 200 && str_contains( $preview['body'], 'offside-private-preview-notice' ) && str_contains( $preview['body'], 'content-typography.css' ), 'Shared themed saved Preview: ' . $lang );
        wf_check( str_contains( $preview['headers']['cache-control'] ?? '', 'no-store' ), 'Preview no-store: ' . $lang );
        foreach ( array( 'anon', 'journalist_other' ) as $role ) { $deny = wf_http( $role, $state['preview'] ); wf_check( $deny['status'] >= 400 && ! str_contains( $deny['body'], 'investigation-content' ), 'Preview response excludes article for ' . $role . ': ' . $lang ); }
        if ( $lang === 'en' ) {
            wf_check( str_contains( $preview['body'], 'href="' . esc_url( get_permalink( offside_presentation_settings( 'en' )['about_page'] ) ) . '"' ) && str_contains( $preview['body'], 'href="http://127.0.0.1:8080/en/investigations/"' ), 'English Preview navigation retains English context on admin-post route' );
        }
    }
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/editorial-preview-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Preview HTTP: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
