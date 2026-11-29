<?php
define( 'OFFSIDE_EDITORIAL_HELPERS_ONLY', true );
require __DIR__ . '/verify-editorial.php';
$id = $fixture['posts']['en'];
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array() );
try {
    if ( wf_state_test( 'editor', $id )['status'] !== 'draft' ) { wf_action_test( 'editor', $id, 'return' ); }
    wf_http( 'journalist', '/wp-admin/post.php?post=' . $id . '&action=edit' );
    $submitted = wf_action_test( 'journalist', $id, 'submit' ); clean_post_cache( $id );
    wf_check( ! get_post_meta( $id, '_edit_lock', true ) && $submitted['handoff'], 'Submitting Review releases the former native editor lock' );
    wf_http( 'editor', '/wp-admin/post.php?post=' . $id . '&action=edit' );
    $ready = wf_action_test( 'editor', $id, 'ready' ); clean_post_cache( $id );
    wf_check( ! get_post_meta( $id, '_edit_lock', true ) && $ready['handoff'], 'Editor handoff releases its lock for Publisher' );
    $report['status'] = 'passed';
} catch ( Throwable $error ) { $report['status'] = 'failed'; $report['error'] = $error->getMessage(); }
file_put_contents( $local . '/editorial-handoff-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) );
echo 'Handoff checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n";
exit( $report['status'] === 'passed' ? 0 : 1 );
