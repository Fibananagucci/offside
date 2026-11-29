<?php
/** A privileged importer can register a bad source; publication must still fail closed. */
require __DIR__ . '/page-media-test-helpers.php';
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false ); $run = gmdate( 'YmdHis' );
try {
    list( $page, $media ) = offside_wf_internal( function () use ( $run, $accounts, $local ) {
        $page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'SYNTHETIC CLEAN FAILURE ' . $run, 'post_author' => get_user_by( 'login', $accounts['admin']['login'] )->ID, 'meta_input' => array( '_offside_fixture' => 'media-clean-failure' ) ) ); pll_set_post_language( $page, 'uk' );
        $u = wp_upload_dir(); wp_mkdir_p( $u['path'] ); $file = $u['path'] . '/synthetic-clean-failure-' . $run . '.pdf'; copy( $local . '/clean-fixtures/broken.pdf', $file );
        $media = wp_insert_attachment( array( 'post_title' => 'SYNTHETIC BROKEN PDF', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ), $file, $page ); return array( $page, $media );
    } );
    $body = '<!-- wp:file {"id":' . $media . '} --><div class="wp-block-file"><a href="' . esc_url( wp_get_attachment_url( $media ) ) . '">SYNTHETIC BROKEN PDF</a></div><!-- /wp:file -->';
    $write = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'content' => $body, 'status' => 'publish' ) );
    wf_check( $write['status'] === 422 && $write['json']['code'] === 'offside_media_clean', 'Bad imported PDF blocks native Page publication with a meaningful 422' );
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page . '?context=edit' )['json']['status'] === 'draft' && ! offside_media_public( $media ), 'Rejected publication leaves Page Draft and grants closed' );
    foreach ( array( 'admin', 'anon' ) as $who ) { $r = wf_http( $who, wp_get_attachment_url( $media ) ); wf_check( $r['status'] === 404 && $r['body'] === 'Not found.', 'Uncertified imported bytes denied even to ' . $who ); }
    $ok = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'status' => 'publish', 'content' => '<!-- wp:paragraph --><p>SYNTHETIC CLEAN FAILURE OLD</p><!-- /wp:paragraph -->' ) ); wf_check( $ok['status'] === 200, 'Removing invalid selection permits native publication' );
    $url = $ok['json']['link']; $before = wf_http( 'anon', $url )['body'];
    $bad_update = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'content' => $body, 'title' => 'FORBIDDEN NEW FAILED CONTENT' ) );
    wf_check( $bad_update['status'] === 422 && wf_http( 'anon', $url )['body'] === $before, 'Failed Page media Update leaves the complete public Page unchanged' );
    $source = offside_wf_internal( function () use ( $accounts, $body, $run ) { $id = wp_insert_post( array( 'post_type' => 'investigation', 'post_status' => 'draft', 'post_title' => 'SYNTHETIC CLEAN REVIEW FAILURE ' . $run, 'post_author' => $accounts['journalist']['id'], 'post_content' => $body, 'meta_input' => array( '_offside_fixture' => 'media-clean-failure' ) ) ); pll_set_post_language( $id, 'uk' ); return $id; } );
    wf_action_test( 'journalist', $source, 'submit' ); $ready = wf_http( 'editor', '/wp-json/offside/v1/workflow/' . $source, 'POST', array( 'operation' => 'ready' ) );
    wf_check( $ready['status'] === 422 && $ready['json']['code'] === 'offside_media_clean', 'Bad imported PDF blocks Editor handoff before approval/publication' );
    wf_check( wf_state_test( 'editor', $source )['status'] === 'pending' && ! offside_media_public( $media ), 'Failed handoff does not approve/publish or grant the file' );
    $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/media-clean-failures.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Media clean failure checks: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
