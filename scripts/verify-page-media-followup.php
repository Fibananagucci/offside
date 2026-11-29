<?php
/** Focused shared-caption, existing-Page and native Quick Edit regressions. */
require __DIR__ . '/page-media-test-helpers.php';
$fixture = json_decode( file_get_contents( $local . '/page-media-verification.json' ), true );
if ( $fixture['status'] !== 'passed' ) { throw new RuntimeException( 'Complete Page media verification first.' ); }
$report = array( 'checked_at' => gmdate( DATE_ATOM ), 'status' => 'running', 'checks' => array(), 'browser_acceptance' => false ); $restore = null;
try {
    $reuse = $fixture['pages']['reuse']; $en = $fixture['pages']['en']; $image = $fixture['media']['initial'][0];
    wf_check( get_post_meta( $reuse, '_offside_fixture', true ) === 'page-media-v1' && get_post_meta( $en, '_offside_fixture', true ) === 'page-media-v1', 'Only marked shared-media Page fixtures are used' );
    $uk_data = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $reuse . '?context=edit' )['json']; $en_before = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $en . '?context=edit' )['json']['content']['raw'];
    $caption = wf_http( 'anon', '/wp-json/wp/v2/media/' . $image )['json']['caption']; $restore = array( 'id' => $reuse, 'content' => $uk_data['content']['raw'] );
    wf_check( str_contains( $restore['content'], 'wp-image-' . $image ) && str_contains( $en_before, 'wp-image-' . $image ), 'Two Pages really reference the same attachment ID' );
    $save = wf_http( 'admin', '/wp-json/wp/v2/pages/' . $reuse, 'POST', array( 'content' => str_replace( 'SYNTHETIC_REUSE_CAPTION', 'SYNTHETIC_REUSE_CAPTION_EDITED', $restore['content'] ) ) );
    wf_check( $save['status'] === 200 && str_contains( $save['json']['content']['raw'], 'SYNTHETIC_REUSE_CAPTION_EDITED' ), 'Shared-image block caption edited through native CMS' );
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $en . '?context=edit' )['json']['content']['raw'] === $en_before, 'Other-language Page sharing that image is byte-for-byte unchanged' );
    wf_check( wf_http( 'anon', '/wp-json/wp/v2/media/' . $image )['json']['caption'] === $caption, 'Shared attachment caption unchanged after block caption edit' );
    $base = json_decode( file_get_contents( $local . '/page-media-baseline.json' ), true );
    wf_check( get_post_meta( $base['page'], '_offside_fixture', true ) === 'page-media-baseline-v1', 'Existing pre-fix Page belongs only to this synthetic baseline' );
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $base['page'], 'POST', array( 'status' => 'publish' ) )['status'] === 200, 'Explicit native save repairs grants on the existing published test Page' );
    foreach ( array( $base['image'], $base['pdf'] ) as $id ) { $r = wf_http( 'anon', wp_get_attachment_url( $id ) ); wf_check( $r['status'] === 200 && hash( 'sha256', $r['body'] ) === hash_file( 'sha256', get_attached_file( $id ) ), 'Existing Page file is released only after its explicit save #' . $id ); }
    $create = wf_http( 'admin', '/wp-json/wp/v2/pages', 'POST', array( 'title' => 'SYNTHETIC PAGE MEDIA QUICK EDIT ' . $fixture['run'], 'status' => 'draft' ) );
    wf_check( $create['status'] === 201, 'Isolated native Quick Edit Page created' ); $quick = $create['json']['id']; update_post_meta( $quick, '_offside_fixture', 'page-media-quick-v1' );
    $file = pm_upload( pm_inputs( $fixture['run'] . '-quick' )['image'], $quick );
    wf_check( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $quick, 'POST', array( 'content' => '<!-- wp:image {"id":' . $file['id'] . '} --><figure class="wp-block-image"><img class="wp-image-' . $file['id'] . '" src="' . $file['source_url'] . '" alt="SYNTHETIC QUICK EDIT IMAGE"/></figure><!-- /wp:image -->' ) )['status'] === 200 && wf_http( 'anon', $file['source_url'] )['body'] === 'Not found.', 'Quick Edit fixture media remains private in Draft' );
    $list = wf_http( 'admin', '/wp-admin/edit.php?post_type=page' ); preg_match( '/name="_inline_edit"[^>]*value="([^"]+)"/', $list['body'], $m );
    wf_check( ! empty( $m[1] ), 'Native Pages Quick Edit form nonce obtained' );
    $save = wf_http( 'admin', '/wp-admin/admin-ajax.php', 'POST', array( 'action' => 'inline-save', '_inline_edit' => $m[1], 'post_ID' => $quick, 'post_type' => 'page', '_status' => 'publish', 'post_title' => $create['json']['title']['raw'] ?? 'SYNTHETIC PAGE MEDIA QUICK EDIT', 'post_parent' => 0 ), true );
    $file_response = wf_http( 'anon', $file['source_url'] ); wf_check( $save['status'] === 200 && $file_response['status'] === 200 && hash( 'sha256', $file_response['body'] ) === hash_file( 'sha256', get_attached_file( $file['id'] ) ), 'Native Quick Edit publication releases the referenced file correctly' );
    $report['quick_page'] = $quick; $report['status'] = 'passed';
} catch ( Throwable $e ) { $report['status'] = 'failed'; $report['error'] = $e->getMessage(); echo 'FAIL: ' . $e->getMessage() . "\n"; }
finally { if ( $restore ) { if ( wf_http( 'admin', '/wp-json/wp/v2/pages/' . $restore['id'], 'POST', array( 'content' => $restore['content'] ) )['status'] !== 200 ) { $report['status'] = 'failed'; $report['error'] = 'Shared-caption fixture restore failed'; } } }
file_put_contents( $local . '/page-media-followup.json', wp_json_encode( $report, JSON_PRETTY_PRINT ) ); echo 'Page media follow-up: ' . count( $report['checks'] ) . '; ' . $report['status'] . "\n"; exit( $report['status'] === 'passed' ? 0 : 1 );
