<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
$previous = json_decode( file_get_contents( $local . '/editorial-verification.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array() );
try {
    $source = $previous['source']; $topic = $fixture['topics']['new_uk'];
    wf_check( get_post_meta( $source, '_offside_fixture', true ) === 'editorial-v1' && has_term( $topic, 'investigation_topic', $source ), 'Only a published synthetic fixture topic is tested' );
    $live = wf_http( 'anon', $previous['public_url'] );
    preg_match( '~<article\b.*?</article>~s', $live['body'], $article );
    foreach ( array( 'editor', 'publisher', 'admin' ) as $who ) {
        $result = wf_http( $who, '/wp-json/wp/v2/investigation-topics/' . $topic, 'DELETE', array( 'force' => true ) );
        wf_check( $result['status'] === 403, $who . ' cannot delete a shared published topic' );
    }
    clean_term_cache( $topic, 'investigation_topic' );
    wf_check( term_exists( $topic, 'investigation_topic' ) && has_term( $topic, 'investigation_topic', $source ), 'Published topic and its article assignment remain intact' );
    wf_live_equal( $previous['public_url'], $article[0], 'Blocked shared topic deletion leaves the complete public article unchanged' );
    $report['status'] = 'passed';
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); echo 'FAIL: ' . $error->getMessage() . "\n"; }
file_put_contents( $local . '/editorial-shared-data-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo 'Shared-data checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
