<?php
/** Explicit media IDs, URL-only reuse and private alias metadata remain separate. */
require __DIR__ . '/page-media-test-helpers.php'; require_once ABSPATH . 'wp-admin/includes/image.php';
$f = json_decode( file_get_contents( $local . '/page-media-verification.json' ), true );
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false );
try {
    $original = $f['media']['initial'][0]; $page = $f['pages']['en']; $parent = $f['pages']['reuse'];
    wf_check( get_post_meta( $page, '_offside_fixture', true ) === 'page-media-v1' && get_post_meta( $parent, '_offside_fixture', true ) === 'page-media-v1', 'Only fresh synthetic Page pair is used for alias test' );
    $token = 'PAGE_ALIAS_CLOSED_' . gmdate( 'YmdHis' );
    $alias = offside_wf_internal( function () use ( $original, $parent, $token ) { $id = wp_insert_attachment( array( 'post_title' => $token, 'post_excerpt' => $token . ' CAPTION', 'post_status' => 'inherit', 'post_mime_type' => 'image/png' ), get_attached_file( $original ), $parent ); wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $original ) ); update_post_meta( $id, '_offside_fixture', 'page-media-alias-v1' ); return $id; } );
    $report['alias'] = $alias;
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $page, 'POST', array( 'status' => 'publish' ) )['status'] === 200, 'Repeated explicit Page save with selected public image succeeds' );
    wf_check( empty( offside_media_grants( true )['ids'][ $alias ] ), 'Page save does not release metadata of an unselected same-file alias' );
    foreach ( array( 'anon', 'editor', 'journalist' ) as $who ) {
        $r = wf_http( $who, '/wp-json/wp/v2/media/' . $alias ); wf_check( $r['status'] >= 400 && ! str_contains( $r['body'], $token ), 'Private alias REST metadata stays closed: ' . $who );
        $a = wf_http( $who, '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'get-attachment', 'id' => $alias ), true ); wf_check( empty( $a['json']['success'] ) && ! str_contains( $a['body'], $token ), 'Private alias AJAX metadata stays closed: ' . $who );
    }
    $create = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'SYNTHETIC PAGE RAW MEDIA URL ' . $token, 'status' => 'draft' ) ); wf_check( $create['status'] === 201, 'Isolated raw-URL Page created' ); $raw = $create['json']['id']; update_post_meta( $raw, '_offside_fixture', 'page-media-alias-v1' );
    $pdf = pm_upload( pm_inputs( $token )['pdf'], $raw );
    $content = '<!-- wp:paragraph --><p><a href="' . wp_get_attachment_url( $original ) . '">SYNTHETIC PUBLIC IMAGE URL</a> <a href="' . $pdf['source_url'] . '">SYNTHETIC NEW PDF URL</a></p><!-- /wp:paragraph -->';
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $raw, 'POST', array( 'content' => $content, 'status' => 'publish' ) )['status'] === 200, 'Native Page publication supports URL-only links' );
    wf_check( empty( offside_media_grants( true )['ids'][ $alias ] ), 'URL-only public-file reuse also leaves the private alias metadata closed' );
    foreach ( array( $original, $pdf['id'] ) as $id ) { $r = wf_http( 'anon', wp_get_attachment_url( $id ) ); wf_check( $r['status'] === 200 && hash( 'sha256', $r['body'] ) === hash_file( 'sha256', get_attached_file( $id ) ), 'URL-only selected public image/new private PDF serves exact bytes #' . $id ); }
    $report['raw_page'] = $raw; $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
file_put_contents( $local . '/page-media-alias-verification.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Page media aliases: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
